<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\RegularExpressionInformation;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Callout;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use Random\Randomizer;

use function count;
use function in_array;
use function is_int;
use function strlen;

use const PCRE_VERSION;

/**
 * Random strings a pattern matches as a whole.
 *
 *     $generator = new StringGenerator();
 *     $generator->generate(RegularExpressionInformation::fromPattern('/[A-Z]\d{2,4}/'));   // "K738"
 *
 * The tree is walked and every part produces text: a branch at random, a repeat count at random
 * (unlimited repeats up to $maxRepetition more than the minimum), a character from those its class
 * allows. What a walk cannot see (lookarounds, word boundaries, verbs) is checked at the end: every
 * string is matched against the whole pattern, and a string that fails is made again, up to
 * $attempts times.
 *
 * Characters are taken first from printable ASCII and the white space characters, then, when a
 * class allows none of them, from all of Latin-1 (and in UTF mode from the Basic Multilingual Plane).
 */
final class StringGenerator
{
    private const DEPTH = 16;

    /**
     * how many times a sequence is made again when an assertion in it does not hold.
     */
    private const RETRIES = 20;

    /**
     * the most parts one attempt makes.
     */
    private const STEPS = 200_000;

    /**
     * the most characters kept for one class.
     */
    private const SAMPLE = 256;

    /**
     * the most classes kept.
     */
    private const CACHE = 2000;

    /**
     * @var array<string, list<string>> characters a single-character part allows, by its regex
     */
    private static array $characters = [];

    private Randomizer $randomizer;

    // the state of one walk
    private bool $utf = false;

    private bool $caseless = false;

    private bool $dotAll = false;

    private bool $multiline = false;

    /**
     * the text made before the part being made.
     */
    private string $before = '';

    /**
     * how deep in sequences the walk is.
     */
    private int $depth = 0;

    /**
     * parts made in this attempt: a walk that goes round in circles is stopped.
     */
    private int $steps = 0;

    /**
     * @var array<int|string, string> captured text by group number and name
     */
    private array $captures = [];

    /**
     * @var array<int|string, Group> groups by number and name, for subroutine calls
     */
    private array $groups = [];

    /**
     * @var list<int|string> the groups being called, innermost last; 0 is the whole pattern
     */
    private array $calls = [];

    private Alternation|null $pattern = null;

    /**
     * @var array<string, list<int>> the numbers of the groups of each name
     */
    private array $names = [];

    /**
     * @param int<0, max> $maxRepetition how many repeats past the minimum an unlimited quantifier may add
     * @param int<1, max> $attempts how many strings to make before giving up
     * @param int<0, max> $maxLength the longest string to make, in bytes: (a{1000}){1000} is given up
     * @param Randomizer|null $randomizer the source of randomness; give one with a seeded engine for
     *                                    repeatable strings
     */
    public function __construct(
        private readonly int $maxRepetition = 8,
        private readonly int $attempts = 100,
        Randomizer|null $randomizer = null,
        private readonly int $maxLength = 100_000,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    private static function version(string $condition): bool
    {
        preg_match('{^VERSION(>?=)(.+)$}', $condition, $match);
        $installed = explode(' ', PCRE_VERSION)[0];
        $wanted = $match[2] ?? '0';

        return ($match[1] ?? '=') === '=' ? version_compare($installed, $wanted, '==') : version_compare($installed, $wanted, '>=');
    }

    /**
     * The characters the regex matches; when there are many, an even sample of them.
     *
     * @param list<string> $characters
     *
     * @return list<string>
     */
    private static function filter(string $regex, array $characters): array
    {
        $result = array_values(array_filter($characters, static fn (string $char): bool => @preg_match($regex, $char) === 1));
        $count = count($result);

        if ($count <= self::SAMPLE) {
            return $result;
        }

        $sample = [];

        for ($i = 0; $i < self::SAMPLE; ++$i) {
            $sample[] = $result[intdiv($i * $count, self::SAMPLE)];
        }

        return $sample;
    }

    /**
     * Printable ASCII and the white space characters.
     *
     * @return list<string>
     */
    private static function basicCharacters(): array
    {
        static $characters = null;

        return $characters ??= array_map(chr(...), [...range(0x09, 0x0D), ...range(0x20, 0x7E)]);
    }

    /**
     * Where to look next: all the bytes; in UTF mode the two-byte characters (Latin, Greek,
     * Cyrillic, Hebrew, Arabic …), then the rest of the Basic Multilingual Plane, then the
     * supplementary planes.
     *
     * @return list<list<string>>
     */
    private static function moreCharacters(bool $utf): array
    {
        static $bytes = null, $unicode = null;

        if (!$utf) {
            return $bytes ??= [array_map(chr(...), range(0x00, 0xFF))];
        }

        return $unicode ??= [
            self::characters([...range(0x00, 0x08), ...range(0x0E, 0x1F), ...range(0x7F, 0x7FF)]),
            self::characters([...range(0x800, 0xD7FF), ...range(0xE000, 0xFFFD)]),
            // the supplementary planes in use: historic scripts, emoji, CJK extensions, tags
            self::characters([...range(0x10000, 0x3134F), ...range(0xE0000, 0xE01EF)]),
        ];
    }

    /**
     * The pattern anchored at both ends: the generated string must be matched as a whole. Built from
     * the tree, which has no comments that could swallow the closing parenthesis in x mode.
     */
    private static function wholeMatch(RegularExpressionInformation $information): string
    {
        $tree = $information->tree;
        $modifiers = (string) preg_replace(
            '{^.*\\x01}s',
            '',
            (string) new RegularExpression("\x01", 'a', "\x01", $information->regularExpression->modifiers),
        );

        return "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $modifiers;
    }

    private static function checkable(SyntaxNode $item, bool $top): bool
    {
        if ($item instanceof Group) {
            return $item->isAssertion() && $item->kind !== Group::SCAN_SUBSTRING
                && ($top || in_array($item->kind, [Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND], true));
        }

        return $item instanceof Assertion
            && $item->text !== '\\K' && $item->text !== '\\G'
            && ($top || $item->text === '^' || $item->text === '\\A');
    }

    /**
     * @param list<int> $codes
     *
     * @return list<string>
     */
    private static function characters(array $codes): array
    {
        return array_map(static fn (int $code): string => mb_chr($code, 'UTF-8'), $codes);
    }

    /**
     * A string the whole pattern matches.
     *
     * @throws RegularExpressionException no string was found in $attempts tries
     */
    public function generate(RegularExpressionInformation $information): string
    {
        $regularExpression = $information->regularExpression;
        $whole = self::wholeMatch($information);

        if ($information->getMinLength() > $this->maxLength) {
            throw new RegularExpressionException(
                'Every string matching ' . $regularExpression . ' is longer than ' . $this->maxLength . '.',
                0,
            );
        }

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            $this->start($information);

            try {
                $result = $this->node($information->tree->body);
            } catch (Unsatisfiable) {
                continue;
            }

            if (preg_match($whole, $result) === 1) {
                return $result;
            }
        }

        throw new RegularExpressionException(
            'No string matching ' . $regularExpression . ' was found in ' . $this->attempts . ' attempts.',
            0,
        );
    }

    private function start(RegularExpressionInformation $information): void
    {
        $modifiers = $information->regularExpression->modifiers;
        $this->utf = ($modifiers&RegularExpression::PCRE_UTF8) !== 0
            || preg_match('{^(?:\\(\\*[A-Z_0-9=]++\\))*?\\(\\*UTF8?\\)}', $information->regularExpression->pattern) === 1;
        $this->caseless = ($modifiers&RegularExpression::PCRE_CASELESS) !== 0;
        $this->dotAll = ($modifiers&RegularExpression::PCRE_DOTALL) !== 0;
        $this->multiline = ($modifiers&RegularExpression::PCRE_MULTILINE) !== 0;
        $this->before = '';
        $this->depth = 0;
        $this->steps = 0;
        $this->captures = [];
        $this->calls = [];
        $this->pattern = $information->tree->body;
        $this->groups = [];
        $this->names = [];
        $this->collectGroups($information->tree->body);
    }

    /**
     * @throws Unsatisfiable
     */
    private function node(SyntaxNode $node): string
    {
        if (++$this->steps > self::STEPS) {
            throw new Unsatisfiable();
        }

        return match (true) {
            $node instanceof Alternation => $this->alternation($node),
            $node instanceof Sequence => $this->sequence($node),
            $node instanceof Literal => $this->literal($node),
            $node instanceof Quantified => $this->quantified($node),
            $node instanceof Group => $this->group($node),
            $node instanceof Backreference => $this->captures[$this->captured($node->group)] ?? throw new Unsatisfiable(),
            $node instanceof Subroutine => $this->call($node->group),
            $node instanceof Conditional => $this->conditional($node),
            $node instanceof Verb => $node->name === 'FAIL' || $node->name === 'F' ? throw new Unsatisfiable() : '',
            $node instanceof OptionSetting => $this->setOptions($node->on, $node->off, $node->reset),
            $node instanceof Assertion, $node instanceof Callout => '',
            // classes, types, properties, the dot: one character
            default => $this->character($node),
        };
    }

    /**
     * @throws Unsatisfiable
     */
    private function alternation(Alternation $alternation): string
    {
        $branches = $alternation->branches;

        return $this->node($branches[$this->randomizer->getInt(0, count($branches) - 1)]);
    }

    /**
     * @throws Unsatisfiable
     */
    /**
     * The items one after another. Assertions are checked here, where the text around them is
     * known, and a sequence that breaks one is made again: in the whole pattern every assertion,
     * inside a group only those that look back (lookbehinds, ^, \A), since what follows the group
     * is not made yet.
     *
     * @throws Unsatisfiable
     */
    private function sequence(Sequence $sequence): string
    {
        $outer = $this->before;
        $top = $this->depth === 0 && $this->calls === [];
        $captures = $this->captures;
        $options = [$this->caseless, $this->dotAll, $this->multiline];
        ++$this->depth;

        try {
            for ($try = 0;; ++$try) {
                $result = '';
                $checks = [];

                foreach ($sequence->items as $item) {
                    if (self::checkable($item, $top)) {
                        $checks[] = [strlen($outer . $result), $item, $this->flags()];
                    }

                    $this->before = $outer . $result;
                    $result .= $this->node($item);
                }

                if ($this->holds($outer . $result, $checks)) {
                    return $result;
                }

                if ($try >= self::RETRIES) {
                    throw new Unsatisfiable();
                }

                $this->captures = $captures;
                [$this->caseless, $this->dotAll, $this->multiline] = $options;
            }
        } finally {
            --$this->depth;
            $this->before = $outer;
        }
    }

    /**
     * @param list<array{int, SyntaxNode, string}> $checks offset, assertion, flags
     */
    private function holds(string $text, array $checks): bool
    {
        foreach ($checks as [$offset, $assertion, $flags]) {
            // an assertion that refers to a group (\1, (?1)) does not compile alone: the end decides
            if (@preg_match("\x01\\G(?:" . $assertion . ")\x01" . $flags, $text, $match, 0, $offset) === 0) {
                return false;
            }
        }

        return true;
    }

    private function flags(): string
    {
        return ($this->utf ? 'u' : '') . ($this->caseless ? 'i' : '') . ($this->dotAll ? 's' : '') . ($this->multiline ? 'm' : '');
    }

    private function literal(Literal $literal): string
    {
        $value = $literal->value();

        if (!$this->caseless || $this->randomizer->getInt(0, 1) === 0) {
            return $value;
        }

        $other = $this->utf ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);

        return $other === $value ? ($this->utf ? mb_strtolower($value, 'UTF-8') : strtolower($value)) : $other;
    }

    /**
     * @throws Unsatisfiable
     */
    private function quantified(Quantified $quantified): string
    {
        $max = $quantified->max ?? $quantified->min + $this->maxRepetition;
        $times = $this->randomizer->getInt($quantified->min, max($quantified->min, $max));
        $result = '';

        for ($i = 0; $i < $times; ++$i) {
            $result .= $this->node($quantified->node);

            if (strlen($result) > $this->maxLength) {
                throw new Unsatisfiable();
            }
        }

        return $result;
    }

    /**
     * @throws Unsatisfiable
     */
    private function group(Group $group): string
    {
        if ($group->isAssertion()) {
            // a lookaround consumes nothing; whether it holds is checked by the sequence and at the end.
            // A positive one is made all the same, without its text, so that its groups are set:
            // (?=(\w+))\1 then repeats what the lookahead captured.
            if (in_array($group->kind, [Group::LOOKAHEAD, Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKAHEAD, Group::NON_ATOMIC_LOOKBEHIND], true)) {
                $this->node($group->body);
            }

            return '';
        }

        $options = [$this->caseless, $this->dotAll, $this->multiline];

        if ($group->kind === Group::NON_CAPTURING) {
            $this->setOptions($group->on, $group->off, $group->reset);
        }

        $result = $this->node($group->body);
        [$this->caseless, $this->dotAll, $this->multiline] = $options;

        if ($group->number !== null) {
            $this->captures[$group->number] = $result;
        }

        if ($group->name !== null) {
            $this->captures[$group->name] = $result;
        }

        return $result;
    }

    /**
     * @throws Unsatisfiable
     */
    private function call(int|string $target): string
    {
        if (count($this->calls) >= self::DEPTH) {
            throw new Unsatisfiable();
        }

        $node = $target === 0 ? $this->pattern : ($this->groups[$target] ?? null);

        if ($node === null) {
            throw new Unsatisfiable();
        }

        $this->calls[] = $target;
        // a called group is matched again, its captures stay as they were
        $captures = $this->captures;
        $options = [$this->caseless, $this->dotAll, $this->multiline];

        try {
            return $this->node($node instanceof Group ? $node->body : $node);
        } finally {
            array_pop($this->calls);
            $this->captures = $captures;
            [$this->caseless, $this->dotAll, $this->multiline] = $options;
        }
    }

    /**
     * @throws Unsatisfiable
     */
    private function conditional(Conditional $conditional): string
    {
        $condition = $conditional->condition;
        $branches = $conditional->body->branches;

        if ($condition === 'DEFINE') {
            return '';
        }

        $holds = match (true) {
            // an assertion: either branch, the final check decides
            $condition instanceof Group => $this->randomizer->getInt(0, 1) === 0,
            is_int($condition) => isset($this->captures[$condition]),
            $condition === 'R' => $this->calls !== [],
            str_starts_with($condition, 'R&') => end($this->calls) === substr($condition, 2),
            preg_match('{^R(\\d++)$}', $condition, $match) === 1 => end($this->calls) === (int) $match[1],
            str_starts_with($condition, 'VERSION') => self::version($condition),
            default => isset($this->captures[$condition]),
        };

        if ($holds) {
            return $this->node($branches[0]);
        }

        return isset($branches[1]) ? $this->node($branches[1]) : '';
    }

    /**
     * One character the part allows: classes, types, properties, the dot.
     *
     * @throws Unsatisfiable
     */
    private function character(SyntaxNode $node): string
    {
        $regex = "\x01\\A(?:" . $node . ")\\z\x01" . $this->flags();

        if (!isset(self::$characters[$regex])) {
            if (count(self::$characters) >= self::CACHE) {
                self::$characters = [];
            }

            self::$characters[$regex] = self::filter($regex, self::basicCharacters());

            foreach (self::moreCharacters($this->utf) as $range) {
                if (self::$characters[$regex] !== []) {
                    break;
                }

                self::$characters[$regex] = self::filter($regex, $range);
            }
        }

        $characters = self::$characters[$regex];

        if ($characters === []) {
            throw new Unsatisfiable();
        }

        return $characters[$this->randomizer->getInt(0, count($characters) - 1)];
    }

    private function setOptions(string $on, string $off, bool $reset): string
    {
        if ($reset) {
            $this->caseless = false;
            $this->dotAll = false;
            $this->multiline = false;
        }

        $this->caseless = (str_contains($on, 'i') || $this->caseless) && !str_contains($off, 'i');
        $this->dotAll = (str_contains($on, 's') || $this->dotAll) && !str_contains($off, 's');
        $this->multiline = (str_contains($on, 'm') || $this->multiline) && !str_contains($off, 'm');

        return '';
    }

    /**
     * The capture a backreference repeats: with duplicate names, the first group of the name that
     * is set, as in PCRE.
     */
    private function captured(int|string $group): int|string
    {
        if (is_int($group)) {
            return $group;
        }

        foreach ($this->names[$group] ?? [] as $number) {
            if (isset($this->captures[$number])) {
                return $number;
            }
        }

        return $group;
    }

    private function collectGroups(SyntaxNode $node): void
    {
        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => [$node->body],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };

        if ($node instanceof Group && $node->number !== null) {
            $this->groups[$node->number] ??= $node;

            if ($node->name !== null) {
                // with duplicate names (J), a call goes to the first group of the name
                $this->groups[$node->name] ??= $node;
                $this->names[$node->name][] = $node->number;
            }
        }

        foreach ($children as $child) {
            $this->collectGroups($child);
        }
    }
}
