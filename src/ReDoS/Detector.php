<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\ReDoS;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function array_slice;
use function count;
use function ini_get;
use function strlen;

use const PREG_BACKTRACK_LIMIT_ERROR;

/**
 * Finds repeats that make PCRE backtrack without end, and proves each one with an input.
 *
 * Every repeat that can run long is a suspect. For each, inputs are built the way ReDoS inputs are:
 * text that leads to the repeat, a short piece the repeat matches, many times, and an ending that
 * makes the match fail; then PCRE itself runs them, without its JIT, with the default backtrack limit.
 * A repeat is reported only when PCRE gives up — so PCRE's own optimisations (a required character
 * missing, auto-possessification) never cause a false alarm — and the input that did it is returned. Whether it gives up with the JIT too is tried on longer ones.
 *
 * Not a proof of safety: an input of another shape may still be slow.
 *
 *     (new Detector())->find(RegularExpression::fromPattern('/^(\w+\s?)*$/'))[0]->attack;   // "axaxax…ax!"
 */
final class Detector
{
    /**
     * the backtrack limit PHP sets by default.
     */
    private const LIMIT = 1_000_000;

    /**
     * the longest input tried, in bytes.
     */
    private const LONGEST = 40_000;

    /**
     * repeats up to this count that exhaust the limit are exponential.
     */
    private const EXPONENTIAL_PUMPS = 64;

    /**
     * nanoseconds that are long for one match.
     */
    private const LONG = 100_000_000;

    /**
     * the steps an input is given at first, and the repeats in it: 32 are enough for one that grows without
     * measure, and 512 for one that grows with their square.
     */
    private const SCREEN = 60_000;

    private const FEW = 32;

    private const MANY = 512;

    /**
     * pieces tried for one repeat, at most.
     */
    private const PUMPS = 12;

    /**
     * later repeats it is tried with.
     */
    private const LATER = 3;

    /**
     * characters most classes have one of, those seldom an ending last.
     */
    private const CHARACTERS = ['a', 'A', '0', '-', '_', '.', '/', ':', ',', ';', '=', '"', "'", '<', '>', '(', ')', '[', ']', '{', '}', '#', '?', '&', '%', '@', '*', '+', '$', '\\', '|', "\t", "\n", ' '];

    /**
     * @var list<array{Quantified, list<array{Sequence, int}>}> the suspects, outermost first, with where they are
     */
    private array $suspects = [];

    /**
     * the pattern matched without the JIT.
     */
    private string $plain = '';

    /**
     * the same, tried at the start only.
     */
    private string $anchored = '';

    private bool $hasJit = true;

    /**
     * when the search stops, as hrtime(true) gives it.
     */
    private int $deadline = 0;

    private static function contains(SyntaxNode $outer, SyntaxNode $inner): bool
    {
        if ($outer === $inner) {
            return true;
        }

        $children = match (true) {
            $outer instanceof Alternation => $outer->branches,
            $outer instanceof Sequence => $outer->items,
            $outer instanceof Quantified => [$outer->node],
            $outer instanceof Group => [$outer->body],
            $outer instanceof Conditional => [$outer->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::contains($child, $inner)) {
                return true;
            }
        }

        return false;
    }

    private static function generator(): StringGenerator
    {
        return new StringGenerator(maxRepetition: 2, attempts: 30, randomizer: new Randomizer(new Mt19937(1)));
    }

    private static function reason(Quantified $quantified): string
    {
        $node = $quantified->node;

        while ($node instanceof Group && count($node->body->branches) === 1 && count($node->body->branches[0]->items) === 1) {
            $node = $node->body->branches[0]->items[0];
        }

        if (self::repeatsInside($node)) {
            return 'it repeats a part that repeats itself: a run of text can be split between the two in very many ways';
        }

        if ($node instanceof Group && count($node->body->branches) > 1) {
            return 'its alternatives can match the same text, so every repeat can take one or the other';
        }

        return 'what it matches can also be matched by a repeat next to it, so the text can be shared between them in many ways';
    }

    private static function repeatsInside(SyntaxNode $node): bool
    {
        return match (true) {
            $node instanceof Quantified => $node->max === null || $node->max > 1,
            $node instanceof Alternation => array_filter($node->branches, self::repeatsInside(...)) !== [],
            $node instanceof Sequence => array_filter($node->items, self::repeatsInside(...)) !== [],
            $node instanceof Group => self::repeatsInside($node->body),
            default => false,
        };
    }

    private static function edge(SyntaxNode $item): Quantified|null
    {
        return $item instanceof Quantified && ($item->max === null || $item->max >= 16) ? $item : null;
    }

    /**
     * @param float $seconds the search stops after this time; what was not tried is not reported
     *
     * @return list<Vulnerability>
     */
    public function find(RegularExpression $regex, float $seconds = 5.0): array
    {
        $this->deadline = hrtime(true) + (int) ($seconds * 1e9);
        $tree = $regex->syntaxTree();
        $this->suspects = [];
        $this->visit($tree->body, []);
        $options = implode('', array_map(strval(...), $tree->options));
        $found = [];
        $vulnerable = [];
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        // PHP keeps a pattern compiled before as it was, with the JIT: this is another one, and has none
        $this->plain = '' . new RegularExpression('(*NO_JIT)' . $regex->pattern, $regex->modifiers, $regex->openDelimiter);
        // the limit is for each place a match is tried at: the first is enough to find what exhausts it
        $this->anchored = '' . new RegularExpression('(*NO_JIT)' . $regex->pattern, $regex->modifiers . (str_contains($regex->modifiers, 'A') ? '' : 'A'), $regex->openDelimiter);
        $this->hasJit = $jit !== false && $jit !== '0' && $jit !== '';
        ini_set('pcre.backtrack_limit', (string) self::LIMIT);

        try {
            foreach ($this->suspects as [$quantified, $path]) {
                if (hrtime(true) > $this->deadline) {
                    break;
                }

                // a repeat inside one already found adds nothing
                foreach ($vulnerable as $outer) {
                    if (self::contains($outer, $quantified)) {
                        continue 2;
                    }
                }

                $vulnerability = $this->attack($regex, $options, $quantified, $path);

                if ($vulnerability !== null) {
                    $found[] = $vulnerability;
                    $vulnerable[] = $quantified;
                }
            }
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
            ini_set('pcre.backtrack_limit', $limit === false ? (string) self::LIMIT : $limit);
        }

        return $found;
    }

    /**
     * @param list<array{Sequence, int}> $path the sequences on the way to the node and the place in each
     */
    private function visit(SyntaxNode $node, array $path): void
    {
        if ($node instanceof Quantified && ($node->max === null || $node->max >= 16) && $node->mode !== Quantified::POSSESSIVE) {
            $this->suspects[] = [$node, $path];
        }

        match (true) {
            $node instanceof Alternation => array_map(fn (Sequence $branch) => $this->visit($branch, $path), $node->branches),
            $node instanceof Sequence => array_map(fn (SyntaxNode $item, int $index) => $this->visit($item, [...$path, [$node, $index]]), $node->items, array_keys($node->items)),
            $node instanceof Quantified => $this->visit($node->node, $path),
            $node instanceof Group => $this->visit($node->body, $path),
            $node instanceof Conditional => $this->visit($node->body, $path),
            default => null,
        };
    }

    /**
     * @param list<array{Sequence, int}> $path
     */
    private function attack(RegularExpression $regex, string $options, Quantified $quantified, array $path): Vulnerability|null
    {
        $before = '';
        $after = '';

        foreach ($path as [$sequence, $index]) {
            $before .= implode('', array_map(strval(...), array_slice($sequence->items, 0, $index)));
        }

        foreach (array_reverse($path) as [$sequence, $index]) {
            $after .= implode('', array_map(strval(...), array_slice($sequence->items, $index + 1)));
        }

        $lead = $this->sample($options . $before, $regex);
        $rest = $this->sample($options . $after, $regex);
        $pumps = array_slice(array_values(array_unique([
            ...$this->shared($options, $quantified, $path, $regex),
            ...$this->pumps($options, $quantified->node, $regex),
        ])), 0, self::PUMPS);
        $endings = $this->endings($options, $quantified, $rest, $path, $regex);

        // ^\s*(.*?)\s*$: a repeat before this one would take the pieces, but for a character it does not
        $own = array_values(array_filter($this->characters($options . $quantified->node, $regex), static fn (string $character): bool => trim($character) !== ''))[0] ?? null;
        $away = $own === null || $lead . $own === $lead ? null : $lead . $own;

        // few steps show which inputs are worth all of them: first those that need few repeats
        foreach ([[self::FEW, $lead], [self::MANY, $lead], [self::MANY, $away]] as [$times, $prefix]) {
            if ($prefix === null) {
                continue;
            }

            $most = $times === self::FEW ? self::EXPONENTIAL_PUMPS : self::LONGEST;

            foreach ($pumps as $pump) {
                foreach ($endings as $ending) {
                    if (hrtime(true) > $this->deadline) {
                        return null;
                    }

                    $subject = $prefix . str_repeat($pump, $times) . $ending;

                    // the whole search too: PCRE can see at once that a match is not there
                    if (!$this->givesUp($this->anchored, $subject, self::SCREEN) || !$this->givesUp($this->plain, $subject, self::SCREEN)) {
                        continue;
                    }

                    $attack = $this->shortest($prefix, $pump, $ending, $times === self::FEW ? 8 : $times, $most);

                    if ($attack !== null) {
                        $input = $prefix . str_repeat($pump, $attack) . $ending;
                        $longer = $this->withJit($regex, $prefix, $pump, $ending);
                        // half the repeats take a small part of the steps: more than any power that is met
                        $kind = $this->givesUp($this->anchored, $prefix . str_repeat($pump, intdiv($attack, 2)) . $ending, intdiv(self::LIMIT, 64)) ? Vulnerability::POLYNOMIAL : Vulnerability::EXPONENTIAL;
                        $position = $regex->syntaxTree()->positions->of($quantified);

                        return new Vulnerability(
                            $kind,
                            (string) $quantified,
                            self::reason($quantified),
                            $longer === null || $longer === '' ? $input : $longer,
                            (string) new Quantified($quantified->node, $quantified->min, $quantified->max, Quantified::POSSESSIVE),
                            $position === null ? 0 : $position->offset,
                            $position === null ? 0 : $position->length,
                            $longer !== null,
                            strlen($input),
                        );
                    }
                }
            }
        }

        return null;
    }

    private function givesUp(string $pattern, string $subject, int $limit): bool
    {
        ini_set('pcre.backtrack_limit', (string) $limit);

        return @preg_match($pattern, $subject) === false && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR;
    }

    /**
     * The fewest repeats that exhaust the limit; null when no input so long does.
     */
    private function shortest(string $prefix, string $pump, string $ending, int $least, int $most): int|null
    {
        for ($times = $least; $times <= $most; $times *= 2) {
            $subject = $prefix . str_repeat($pump, $times) . $ending;

            if (strlen($subject) > self::LONGEST || hrtime(true) > $this->deadline) {
                return null;
            }

            if (!$this->givesUp($this->anchored, $subject, self::LIMIT)) {
                continue;
            }

            // between the last that passed and this one
            for ($step = intdiv($times, 4); $step > 0 && $step >= intdiv($times, 16); $step = intdiv($step, 2)) {
                $shorter = $prefix . str_repeat($pump, $times - $step) . $ending;

                if ($this->givesUp($this->anchored, $shorter, self::LIMIT)) {
                    $times -= $step;
                }
            }

            return $this->givesUp($this->plain, $prefix . str_repeat($pump, $times) . $ending, self::LIMIT) ? $times : null;
        }

        return null;
    }

    /**
     * The input of this shape PCRE gives up on with its JIT as well, which most of PHP runs with; "" when it
     * only takes long, null when it does neither.
     */
    private function withJit(RegularExpression $regex, string $prefix, string $pump, string $ending): string|null
    {
        if (!$this->hasJit) {
            return '';
        }

        ini_set('pcre.backtrack_limit', (string) self::LIMIT);

        for ($times = 32; strlen($prefix) + strlen($pump) * $times <= self::LONGEST; $times *= 2) {
            $start = hrtime(true);
            $subject = $prefix . str_repeat($pump, $times) . $ending;

            if (@preg_match((string) $regex, $subject) === false) {
                return $subject;
            }

            if (hrtime(true) - $start > self::LONG) {
                return '';
            }
        }

        return null;
    }

    /**
     * What makes the match fail after the repeats: a character none of them takes, and what the pattern ends
     * with, or PCRE sees at once that it is not there.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<string>
     */
    private function endings(string $options, Quantified $quantified, string $rest, array $path, RegularExpression $regex): array
    {
        $breaks = ['!', "\n"];
        $each = [];

        foreach ([$quantified, ...$this->repeats($path)] as $repeat) {
            // [^?]* takes a line break and goes on: a ? ends it
            $other = array_values(array_diff(self::CHARACTERS, $this->characters($options . $repeat->node, $regex)))[0] ?? null;

            if ($other !== null) {
                $breaks[] = $other;
                $each[] = $other;
            }
        }

        $breaks[] = implode('', array_unique($each));
        $breaks[] = implode('', array_unique($each)) . "\n";
        $breaks[] = "\x00";
        $last = $rest === '' ? '' : Utf8::substring($rest, -1);
        $endings = [];

        foreach (array_unique([$last, '!', $rest, '']) as $end) {
            foreach (array_unique($breaks) as $break) {
                $endings[] = $break . $end;
            }
        }

        // what the pattern ends with, and not at the end
        return array_values(array_unique([...$endings, '', $last . '!', $rest . '!', $rest . "\n\n!"]));
    }

    /**
     * The long repeats after this one, a few.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<Quantified>
     */
    private function repeats(array $path): array
    {
        $found = [];

        foreach ($this->following($path) as $item) {
            $repeat = self::edge($item);

            if ($repeat !== null) {
                $found[] = $repeat;
            }

            if (count($found) === self::LATER) {
                break;
            }
        }

        return $found;
    }

    /**
     * Strings that this repeat matches and a later one too, with what is between them: they can be shared out
     * between the two at every place. For (.+)\[(.+) it is "[", for \w+\d+ a digit.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<string>
     */
    private function shared(string $options, Quantified $quantified, array $path, RegularExpression $regex): array
    {
        $own = $this->characters($options . $quantified->node, $regex);
        $found = [];
        $between = '';
        $later = 0;

        foreach ($this->following($path) as $item) {
            $repeat = self::edge($item);

            if ($repeat !== null) {
                $middle = $this->sample($options . $between, $regex);
                $common = array_values(array_intersect($own, $this->characters($options . $repeat->node, $regex)));

                if ($middle !== '') {
                    $found[] = $middle;
                    $found[] = $middle . ($common[0] ?? $own[0] ?? '');
                } else {
                    $found = [...$found, ...array_slice($common, 0, 1), ...array_slice($common, -1)];
                }

                if (++$later === self::LATER) {
                    break;
                }
            }

            $between .= $item;
        }

        return $found;
    }

    /**
     * What comes after the repeat in a match, in order.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return iterable<SyntaxNode>
     */
    private function following(array $path): iterable
    {
        foreach (array_reverse($path) as [$sequence, $index]) {
            foreach (array_slice($sequence->items, $index + 1) as $item) {
                yield from $this->opened($item);
            }
        }
    }

    /**
     * An item, or what is in it when there is a long repeat inside: (\.(.*))? is a dot and a repeat.
     *
     * @return iterable<SyntaxNode>
     */
    private function opened(SyntaxNode $item): iterable
    {
        $group = $item instanceof Quantified && self::edge($item) === null ? $item->node : $item;

        if ($group instanceof Group && !$group->isAssertion()) {
            foreach ($group->body->branches as $branch) {
                if (Walker::any($branch, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof SyntaxNode && self::edge($node) !== null)) {
                    foreach ($branch->items as $inner) {
                        yield from $this->opened($inner);
                    }

                    return;
                }
            }
        }

        yield $item;
    }

    /**
     * The characters of a few that a part matches alone.
     *
     * @return list<string>
     */
    private function characters(string $part, RegularExpression $regex): array
    {
        try {
            $part = new RegularExpression('(?:' . $part . ')', str_replace('A', '', $regex->modifiers), $regex->openDelimiter);
        } catch (RegularExpressionException) {
            return [];
        }

        $found = [];

        // each on its own: together they would be read as words
        foreach (self::CHARACTERS as $character) {
            if (@preg_match((string) $part, $character, $match) === 1 && $match[0] === $character) {
                $found[] = $character;
            }
        }

        return $found;
    }

    /**
     * A string that a part of the pattern matches, '' if none is found.
     */
    private function sample(string $part, RegularExpression $regex): string
    {
        if ($part === '') {
            return '';
        }

        try {
            $regex = new RegularExpression($part, $regex->modifiers, $regex->openDelimiter);
            $least = $regex->syntaxTree()->getMinLength();
        } catch (RegularExpressionException) {
            // a backreference to a group elsewhere …
            return '';
        }

        // the shortest: the piece repeated is to be short, and nothing in it to stop at
        foreach ([$least, $least + 2, max(40, 2 * $least)] as $most) {
            try {
                $sample = self::generator()->generate($regex, maxLength: $most);
                $plain = (string) preg_replace('{\\s}', ' ', $sample);

                return @preg_match((string) $regex, $plain, $match) === 1 && $match[0] === $plain ? $plain : $sample;
            } catch (RegularExpressionException) {
                // a lookbehind that needs more text …
            }
        }

        return '';
    }

    /**
     * Short strings the repeated part matches: the piece repeated in the input.
     *
     * @return list<string>
     */
    private function pumps(string $options, SyntaxNode $node, RegularExpression $regex): array
    {
        $part = $options . $node;

        try {
            $repeated = new RegularExpression($part, $regex->modifiers, $regex->openDelimiter);
        } catch (RegularExpressionException) {
            return [];
        }

        // one of each alternative, however long, then a few different strings, as many as there are: (a|aa) has two
        $strings = $this->alternatives($options, $node, $regex);
        $generator = self::generator();

        for ($try = 0; $try < 8 && count($strings) < self::PUMPS / 2; ++$try) {
            try {
                $strings[] = $generator->generate($repeated, 1, 4);
            } catch (RegularExpressionException) {
                break;
            }
        }

        // single characters first: the shortest pieces need the fewest repeats
        $characters = [];

        foreach ($strings as $string) {
            $characters[] = Utf8::substring($string, 0, 1);
        }

        return array_values(array_unique([...$characters, ...$strings]));
    }

    /**
     * @return list<string>
     */
    private function alternatives(string $options, SyntaxNode $node, RegularExpression $regex): array
    {
        while ($node instanceof Group && count($node->body->branches) === 1 && count($node->body->branches[0]->items) === 1) {
            $node = $node->body->branches[0]->items[0];
        }

        $strings = [];

        foreach ($node instanceof Group ? array_slice($node->body->branches, 0, 4) : [] as $branch) {
            $strings[] = $this->sample($options . $branch, $regex);
        }

        return array_values(array_filter(array_unique($strings), static fn (string $string): bool => $string !== ''));
    }
}
