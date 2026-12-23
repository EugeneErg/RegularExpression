<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\ReDoS;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function count;
use function ini_get;
use function strlen;

use const ARRAY_FILTER_USE_KEY;
use const PREG_BACKTRACK_LIMIT_ERROR;

/**
 * Finds repeats that make PCRE backtrack without end, and proves each one with an input.
 *
 * Every repeat that can run long is a suspect. For each, inputs are built the way ReDoS inputs are:
 * text that leads to the repeat, a short piece the repeat matches, many times, and an ending that
 * makes the match fail; then PCRE itself runs them, without its JIT, with the default backtrack limit.
 * A repeat is reported only when PCRE gives up — so PCRE's own optimisations (a required character
 * missing, auto-possessification) never cause a false alarm — and the input that did it is returned. Whether it gives up with
 * the JIT too is tried on longer ones.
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
     * bytes after which PCRE does not search the text for a character a match must have: REQ_CU_MAX, 5000.
     */
    private const FAR = 5100;

    /**
     * the pieces and the endings tried on every repeat first: nine of ten found are found with them.
     */
    private const LIKELY_PUMPS = 7;

    private const LIKELY_ENDINGS = 4;

    /**
     * endings with which a piece is slow and yet not too slow, before the others are left out.
     */
    private const ENDURED = 2;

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
        $inputs = new Inputs($regex, $options);
        $found = [];
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        // PHP keeps a pattern compiled before as it was, with the JIT: this is another one, and has none
        $this->plain = '' . new RegularExpression('(*NO_JIT)' . $regex->pattern, $regex->modifiers, $regex->openDelimiter);
        // the limit is for each place a match is tried at: the first is enough to find what exhausts it
        $this->anchored = '' . new RegularExpression('(*NO_JIT)' . $regex->pattern, $regex->modifiers . (str_contains($regex->modifiers, 'A') ? '' : 'A'), $regex->openDelimiter);
        $this->hasJit = $jit !== false && $jit !== '0' && $jit !== '';
        ini_set('pcre.backtrack_limit', (string) self::LIMIT);

        try {
            $shapes = [];

            // few repeats first, with all the inputs: what grows without measure is the worst
            foreach ([[self::FEW, true], [self::FEW, false], [self::MANY, true], [self::MANY, false]] as [$repeats, $likely]) {
                foreach ($this->suspects as $number => [$quantified, $path]) {
                    if (hrtime(true) > $this->deadline) {
                        break 2;
                    }

                    if (!$this->isInside($quantified, array_keys($found))) {
                        $shape = $shapes[$number] ??= $inputs->of($quantified, $path);
                        $vulnerability = $this->attack($regex, $quantified, $shape, $repeats, $likely);

                        if ($vulnerability !== null) {
                            $found[$number] = $vulnerability;
                        }
                    }
                }
            }
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
            ini_set('pcre.backtrack_limit', $limit === false ? (string) self::LIMIT : $limit);
        }

        // a repeat inside one found adds nothing
        $outermost = array_filter(
            $found,
            fn (int $number): bool => !$this->isInside($this->suspects[$number][0], array_diff(array_keys($found), [$number])),
            ARRAY_FILTER_USE_KEY,
        );
        ksort($outermost);

        return array_values($outermost);
    }

    /**
     * @param array<int> $numbers of suspects
     */
    private function isInside(Quantified $quantified, array $numbers): bool
    {
        foreach ($numbers as $number) {
            if (Walker::any($this->suspects[$number][0], static fn (SyntaxNode|ClassItem $node): bool => $node === $quantified)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{Sequence, int}> $path the sequences on the way to the node and the place in each
     */
    private function visit(SyntaxNode $node, array $path): void
    {
        if ($node instanceof Quantified && ($node->max === null || $node->max >= 16) && $node->mode !== Quantified::POSSESSIVE) {
            $this->suspects[] = [$node, $path];
        }

        foreach (Walker::children($node) as $index => $child) {
            $this->visit($child, $node instanceof Sequence ? [...$path, [$node, $index]] : $path);
        }
    }

    /**
     * @param int $repeats FEW or MANY
     * @param bool $likely only the likeliest pieces and endings; else all the others
     */
    private function attack(RegularExpression $regex, Quantified $quantified, Shape $shape, int $repeats, bool $likely): Vulnerability|null
    {
        $best = null;
        $failed = [];

        foreach ($this->trials($shape, $repeats, $likely) as [$prefix, $pump, $ending, $times]) {
            if (hrtime(true) > $this->deadline) {
                break;
            }

            // slow, but not enough so with other endings: this one will not be either
            if (($failed[$prefix . "\x00" . $pump] ?? 0) >= self::ENDURED) {
                continue;
            }

            // one that needs a long text was found: only a shorter one is of interest
            $times = $best === null ? $times : min($times, intdiv(Vulnerability::TEXT, strlen($pump)));
            $subject = $prefix . str_repeat($pump, $times) . $ending;

            // few steps show which inputs are worth all of them; the whole search too, as PCRE can see at once
            // that a match is not there
            if (!$this->givesUp($this->anchored, $subject, self::SCREEN) || !$this->givesUp($this->plain, $subject, self::SCREEN)
                || $best !== null && !$this->givesUp($this->anchored, $subject, self::LIMIT)) {
                continue;
            }

            $least = $repeats === self::FEW ? 8 : min($times, self::MANY);
            $enough = $this->shortest($prefix, $pump, $ending, $least, $repeats === self::FEW ? self::EXPONENTIAL_PUMPS : self::LONGEST);

            if ($enough === null) {
                $failed[$prefix . "\x00" . $pump] = ($failed[$prefix . "\x00" . $pump] ?? 0) + 1;

                continue;
            }

            $length = strlen($prefix) + strlen($pump) * $enough + strlen($ending);

            if ($best === null || $length < $best[4]) {
                $best = [$prefix, $pump, $ending, $enough, $length];
            }

            // a much longer one will not become short with another piece
            if ($best[4] <= Vulnerability::TEXT || $best[4] > 4 * Vulnerability::TEXT) {
                break;
            }
        }

        return $best === null ? null : $this->vulnerability($regex, $quantified, $best[0], $best[1], $best[2], $best[3]);
    }

    /**
     * What leads to the repeat, the piece, the ending and how many times the piece is repeated at first.
     *
     * @return iterable<array{string, string, string, int}>
     */
    private function trials(Shape $shape, int $repeats, bool $likely): iterable
    {
        $rounds = $repeats === self::FEW ? [[$shape->lead, $shape->endings]] : [
            [$shape->lead, $shape->endings],
            [$shape->away, $shape->endings],
            [$shape->met, ['', '!']],
        ];

        foreach ($rounds as [$prefix, $endings]) {
            if ($prefix === null) {
                continue;
            }

            foreach ($shape->pumps as $rank => $pump) {
                $times = $repeats === self::FEW ? $repeats : min($repeats, max(self::FEW, intdiv(self::LONGEST, 4 * strlen($pump))));

                foreach ($endings as $place => $ending) {
                    if ($likely === ($rank < self::LIKELY_PUMPS && $place < self::LIKELY_ENDINGS)) {
                        yield [$prefix, $pump, $ending, $times];
                    }
                }
            }
        }

        // in a long text PCRE does not look first for the character a match must end with
        foreach ($repeats === self::MANY && !$likely ? $shape->pumps : [] as $pump) {
            yield [$shape->lead, $pump, '', intdiv(self::FAR, strlen($pump)) + 1];
        }
    }

    private function vulnerability(RegularExpression $regex, Quantified $quantified, string $prefix, string $pump, string $ending, int $times): Vulnerability
    {
        $input = $prefix . str_repeat($pump, $times) . $ending;
        $longer = $this->withJit($regex, $prefix, $pump, $ending);
        // half the repeats take a small part of the steps: more than any power that is met
        $exponential = strlen($input) < self::FAR
            && !$this->givesUp($this->anchored, $prefix . str_repeat($pump, intdiv($times, 2)) . $ending, intdiv(self::LIMIT, 64));
        $position = $regex->syntaxTree()->positions->of($quantified);
        // as it is in the pattern: [ \t]+, where the tree writes [\ \t]+, unless it cannot be read
        $written = $position === null || preg_match('{^(?: |[^\\p{C}\\p{Z}])++$}Du', $position->text) !== 1 ? null : $position->text;

        return new Vulnerability(
            $exponential ? Vulnerability::EXPONENTIAL : Vulnerability::POLYNOMIAL,
            $written ?? (string) $quantified,
            self::reason($quantified),
            $longer === null || $longer === '' ? $input : $longer,
            $written === null
                ? (string) new Quantified($quantified->node, $quantified->min, $quantified->max, Quantified::POSSESSIVE)
                : ($quantified->mode === Quantified::LAZY ? substr($written, 0, -1) : $written) . Quantified::POSSESSIVE,
            $position === null ? 0 : $position->offset,
            $position === null ? 0 : $position->length,
            $longer !== null,
            strlen($input),
        );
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
        // few repeats are tried up to a few more: the most says at once whether it is worth it
        if ($most === self::EXPONENTIAL_PUMPS && !$this->givesUp($this->anchored, $prefix . str_repeat($pump, $most) . $ending, self::LIMIT)) {
            return null;
        }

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
}
