<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\ReDoS;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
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
 * makes the match fail; then PCRE itself runs them with JIT off and the default backtrack limit.
 * A repeat is reported only when PCRE gives up — so PCRE's own optimisations (a required character
 * missing, auto-possessification) never cause a false alarm — and the input that did it is returned.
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
     * @var list<array{Quantified, list<array{Sequence, int}>}> the suspects, outermost first, with where they are
     */
    private array $suspects = [];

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
        ini_set('pcre.jit', '0');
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

        $prefix = $this->sample($options . $before, $regex);
        $rest = $this->sample($options . $after, $regex);
        $pumps = $this->pumps($options . $quantified->node, $regex);
        // an ending that breaks the match; with the rest of the pattern after it, so a character PCRE
        // requires is there and it cannot fail at once
        $endings = array_values(array_unique(['!', "!{$rest}", "\x00{$rest}"]));
        $pattern = (string) $regex;

        for ($times = 8; $times <= 4096; $times *= 2) {
            if (hrtime(true) > $this->deadline) {
                return null;
            }

            foreach ($pumps as $pump) {
                if (strlen($prefix) + strlen($pump) * $times > self::LONGEST) {
                    continue;
                }

                foreach ($endings as $ending) {
                    if (hrtime(true) > $this->deadline) {
                        return null;
                    }

                    $subject = $prefix . str_repeat($pump, $times) . $ending;

                    if (@preg_match($pattern, $subject) === false && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) {
                        $position = $regex->syntaxTree()->positions->of($quantified);

                        return new Vulnerability(
                            $times <= self::EXPONENTIAL_PUMPS ? Vulnerability::EXPONENTIAL : Vulnerability::POLYNOMIAL,
                            (string) $quantified,
                            self::reason($quantified),
                            $subject,
                            (string) new Quantified($quantified->node, $quantified->min, $quantified->max, Quantified::POSSESSIVE),
                            $position === null ? 0 : $position->offset,
                            $position === null ? 0 : $position->length,
                        );
                    }
                }
            }
        }

        return null;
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
            return self::generator()->generate(new RegularExpression($part, $regex->modifiers, $regex->openDelimiter), maxLength: 40);
        } catch (RegularExpressionException) {
            // a backreference to a group elsewhere, a lookbehind that needs more text …
            return '';
        }
    }

    /**
     * Short strings the repeated part matches: the piece repeated in the input.
     *
     * @return list<string>
     */
    private function pumps(string $part, RegularExpression $regex): array
    {
        try {
            $repeated = new RegularExpression($part, $regex->modifiers, $regex->openDelimiter);
        } catch (RegularExpressionException) {
            return [];
        }

        // a few different strings, as many as there are: (a|aa) has two
        $strings = [];
        $generator = self::generator();

        for ($try = 0; $try < 8 && count($strings) < 4; ++$try) {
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

        return array_slice(array_values(array_unique([...$characters, ...$strings])), 0, 4);
    }
}
