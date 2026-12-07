<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Analysis;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_slice;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function preg_match_all;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function str_replace;
use function strlen;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Writes a pattern shorter without changing what it matches: the rewrites are those the linter
 * calls simplifications, and each set of them is kept only when PCRE matches the same on strings
 * made from both patterns, groups included. RegularExpression::optimize() is the way to use it.
 */
final class Optimizer
{
    /**
     * the characters that cannot be seen: spaces, controls and format characters, and the Hangul fillers.
     */
    public const INVISIBLE = '\\p{Z}\\p{Cc}\\p{Cf}\\x{115F}\\x{1160}\\x{3164}\\x{FFA0}';

    public const CLASSES = 'classes';

    public const DIGITS = 'digits';

    public const CHARACTERS = 'characters';

    public const GROUPS = 'groups';

    public const QUANTIFIERS = 'quantifiers';

    public const LAZY_END = 'lazy end';

    public const BRANCHES = 'branches';

    public const MODIFIERS = 'modifiers';

    private const KINDS = [
        self::CLASSES,
        self::DIGITS,
        self::CHARACTERS,
        self::GROUPS,
        self::QUANTIFIERS,
        self::LAZY_END,
        self::BRANCHES,
        self::MODIFIERS,
    ];

    /**
     * @var list<string>
     */
    private array $kinds = [];

    /**
     * @var list<string>
     */
    private array $changes = [];

    private bool $utf = false;

    private bool $caseless = false;

    private bool $ungreedy = false;

    private bool $calls = false;

    /**
     * The pattern with (*NO_JIT) in front: PHP keeps a compiled pattern with the JIT setting of its
     * first use, and a pattern the JIT compiled may run out of JIT stack where the interpreter does
     * not, so two patterns are compared the same way only when neither can come from that cache.
     */
    public static function withoutJit(RegularExpression $regex): string
    {
        return $regex->openDelimiter . '(*NO_JIT)' . substr((string) $regex, strlen($regex->openDelimiter));
    }

    /**
     * Whether PCRE matches the same with both patterns: on strings made from each, near misses
     * of each, and a few plain ones; every match with its groups and offsets.
     */
    public static function equivalent(RegularExpression $original, RegularExpression $optimized): bool
    {
        $generator = new StringGenerator(attempts: 20, randomizer: new Randomizer(new Mt19937(1)), maxLength: 2000);
        $subjects = ['', 'a', 'ab', "a\nb\n", '0123456789', 'The quick brown fox', 'aaaaaaaaaa'];

        // strings for half a second at most: a pattern of many calls and conditions is slow to make strings for
        $deadline = hrtime(true) + 500_000_000;

        foreach ([$original, $optimized] as $regex) {
            for ($i = 0; $i < 25 && hrtime(true) < $deadline; ++$i) {
                foreach ([$regex->generate(...), $regex->generateNonMatching(...), $regex->generateContaining(...)] as $make) {
                    try {
                        $subjects[] = $make(generator: $generator);
                    } catch (Throwable) {
                    }
                }
            }
        }

        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            foreach ($subjects as $subject) {
                $a = @preg_match_all(self::withoutJit($original), $subject, $first, PREG_OFFSET_CAPTURE);
                $b = @preg_match_all(self::withoutJit($optimized), $subject, $second, PREG_OFFSET_CAPTURE);

                if ($a !== $b || $first !== $second) {
                    return false;
                }
            }
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
        }

        return true;
    }

    /**
     * The tree writes a pattern that means the same in every mode: spaces and # escaped, - and ^
     * escaped wherever they stand in a class, \g{1} for \1. Out of x mode, and where it is safe,
     * the escapes go.
     */
    private static function tidy(string $pattern, string $modifiers, string $delimiter): string
    {
        $even = '(?<!\\\\)((?:\\\\\\\\)*+)';

        if (!str_contains($modifiers, 'x') && preg_match('{\\(\\?[\\w^-]*x}', $pattern) !== 1) {
            $pattern = (string) preg_replace('{' . $even . '\\\\( |' . ($delimiter === '#' ? '(?!)' : '\\#') . ')}', '$1$2', $pattern);
        }

        $pattern = (string) preg_replace(
            ['{' . $even . '\\[(\\^?)\\\\-}', '{' . $even . '\\\\-\\]}', '{' . $even . '\\\\g\\{([1-9])\\}(?![0-9])}'],
            ['$1[$2-', '$1-]', '$1\\\\$2'],
            $pattern,
        );

        // characters that cannot be seen are written as \x{…}, never as they are
        return str_contains($modifiers, 'u') ? (string) preg_replace_callback(
            '{(?![ ])[' . self::INVISIBLE . ']}u',
            static fn (array $match): string => sprintf('\\x{%x}', Utf8::ord($match[0])),
            $pattern,
        ) : $pattern;
    }

    /**
     * @param list<Sequence> $branches
     */
    private static function characterClass(array $branches): CharacterClass|null
    {
        $items = [];

        foreach ($branches as $branch) {
            $item = count($branch->items) === 1 ? $branch->items[0] : null;

            if ($item instanceof CharacterClass && !$item->negative) {
                $items = [...$items, ...$item->items];
            } elseif ($item instanceof Literal || $item instanceof UnicodeProperty
                || ($item instanceof CharacterType && Linter::isCharacter($item) && $item->type !== CharacterType::DOT && $item->type !== 'N')) {
                $items[] = $item;
            } else {
                return null;
            }
        }

        return new CharacterClass(false, ...$items);
    }

    /**
     * @phpstan-assert-if-true Group $node
     */
    private static function plain(SyntaxNode $node): bool
    {
        if (!$node instanceof Group || $node->kind !== Group::NON_CAPTURING || $node->on !== '' || $node->off !== '' || $node->reset) {
            return false;
        }

        foreach ($node->body->branches as $branch) {
            foreach ($branch->items as $item) {
                // (?:(?i)a)b: the option ends with the group
                if ($item instanceof OptionSetting) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @throws RegularExpressionException
     */
    public function optimize(RegularExpression $regex): Optimization
    {
        $all = $this->rewrite($regex, self::KINDS);

        if ((string) $all[0] === (string) $regex || self::equivalent($regex, $all[0])) {
            return new Optimization($regex, $all[0], $all[1]);
        }

        // some rewrite changes what the pattern matches: keep the kinds that do not
        $kept = [];
        $result = [$regex, []];

        foreach (self::KINDS as $kind) {
            $try = $this->rewrite($regex, [...$kept, $kind]);

            if ((string) $try[0] !== (string) $result[0] && self::equivalent($regex, $try[0])) {
                $kept[] = $kind;
                $result = $try;
            }
        }

        return new Optimization($regex, $result[0], $result[1]);
    }

    /**
     * @param list<string> $kinds
     *
     * @return array{RegularExpression, list<string>}
     *
     * @throws RegularExpressionException
     */
    private function rewrite(RegularExpression $regex, array $kinds): array
    {
        $tree = $regex->syntaxTree();
        $this->kinds = $kinds;
        $this->changes = [];
        $this->utf = $regex->isUtf();
        $this->caseless = str_contains($regex->modifiers, 'i');
        $this->ungreedy = str_contains($regex->modifiers, 'U');
        $this->calls = Linter::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Subroutine
            || ($node instanceof Conditional && $node->condition === 'DEFINE'));

        $body = $this->alternation($tree->body, true, false);
        $options = implode('', array_map(strval(...), $tree->options));
        $modifiers = $regex->modifiers;

        if ($this->on(self::MODIFIERS)) {
            foreach ((new Linter())->lint($regex, 0) as $finding) {
                if ($finding->rule === 'modifier.unused') {
                    $modifiers = str_replace($finding->part, '', $modifiers);
                    $this->changes[] = sprintf('the %s modifier, which changes nothing, is left out', $finding->part);
                }
            }
        }

        $pattern = $options . $body;

        if ($pattern === (string) $tree && $modifiers === $regex->modifiers) {
            return [$regex, []];
        }

        $pattern = self::tidy($pattern, $modifiers, $regex->openDelimiter);

        try {
            $result = new RegularExpression($pattern, $modifiers, $regex->openDelimiter);
        } catch (RegularExpressionException) {
            // {…} needs its braces balanced: [^{] is not
            $result = new RegularExpression($pattern, $modifiers);
        }

        return [$result, array_values(array_unique($this->changes))];
    }

    private function on(string $kind): bool
    {
        return in_array($kind, $this->kinds, true);
    }

    private function alternation(Alternation $alternation, bool $atEnd, bool $inGroup): Alternation
    {
        $branches = [];
        $seen = [];

        foreach ($alternation->branches as $branch) {
            $branch = $this->sequence($branch, $atEnd);
            $text = (string) $branch;

            if ($this->on(self::BRANCHES) && isset($seen[$text]) && !Linter::captures($branch)) {
                $this->changes[] = sprintf('the branch %s, written twice, is left once', $text === '' ? '(empty)' : $text);

                continue;
            }

            $seen[$text] = true;
            $branches[] = $branch;
        }

        if ($inGroup && $this->on(self::CHARACTERS) && count($branches) > 1) {
            $class = self::characterClass($branches);

            if ($class !== null) {
                $this->changes[] = sprintf('%s becomes %s', new Alternation(...$branches), $class);
                $branches = [new Sequence($class)];
            }
        }

        return new Alternation(...$branches);
    }

    private function sequence(Sequence $sequence, bool $atEnd): Sequence
    {
        $items = [];
        $last = count($sequence->items) - 1;

        foreach ($sequence->items as $index => $item) {
            if ($item instanceof OptionSetting) {
                $this->switch($item->on, $item->off, $item->reset);
                $items[] = $item;

                continue;
            }

            $new = $this->node($item, $atEnd && $index === $last);

            if ($new === null) {
                continue;
            }

            // (?:ab) in a sequence: ab
            if ($this->on(self::GROUPS) && self::plain($new) && count($new->body->branches) === 1) {
                $inner = $new->body->branches[0]->items;
                $this->changes[] = $inner === [] ? 'the empty group is left out' : sprintf('%s becomes %s', $new, new Sequence(...$inner));

                foreach ($inner as $part) {
                    $items[] = $part;
                }

                continue;
            }

            $items[] = $new;
        }

        return $this->on(self::QUANTIFIERS) ? $this->mergeRuns($items) : new Sequence(...$items);
    }

    /**
     * @param list<SyntaxNode> $items
     */
    private function mergeRuns(array $items): Sequence
    {
        $result = [];
        $count = count($items);

        for ($start = 0; $start < $count; $start = $end) {
            $key = Linter::runKey($items[$start]);
            $end = $start + 1;

            while ($key !== null && $end < $count && Linter::runKey($items[$end]) === $key) {
                ++$end;
            }

            $run = array_slice($items, $start, $end - $start);
            $quantified = false;

            foreach ($run as $item) {
                $quantified = $quantified || $item instanceof Quantified;
            }

            [$atom, $min, $max] = Linter::merge($run);
            $merged = $min === 1 && $max === 1 ? $atom : new Quantified($atom, $min, $max);
            $text = implode('', array_map(strval(...), $run));

            // \s\s+ is no longer than \s{2,}
            if (count($run) < 2 || (!$quantified && count($run) < 4) || strlen((string) $merged) >= strlen($text)) {
                foreach ($run as $item) {
                    $result[] = $item;
                }

                continue;
            }

            $this->changes[] = sprintf('%s becomes %s', $text, $merged);
            $result[] = $merged;
        }

        return new Sequence(...$result);
    }

    private function node(SyntaxNode $node, bool $atEnd): SyntaxNode|null
    {
        return match (true) {
            $node instanceof Group => $this->group($node, $atEnd),
            $node instanceof Quantified => $this->quantified($node, $atEnd),
            $node instanceof Conditional => new Conditional(
                $node->condition instanceof Group ? $this->group($node->condition, false) : $node->condition,
                $this->alternation($node->body, false, false),
                $node->callout,
            ),
            $node instanceof CharacterClass => $this->characterClassNode($node),
            default => $node,
        };
    }

    private function group(Group $group, bool $atEnd): Group
    {
        $modes = [$this->caseless, $this->ungreedy];
        $this->switch($group->on, $group->off, $group->reset);
        $plain = in_array($group->kind, [Group::CAPTURING, Group::NON_CAPTURING], true);
        $body = $this->alternation($group->body, $atEnd && $plain, in_array($group->kind, [Group::CAPTURING, Group::NON_CAPTURING, Group::ATOMIC], true));
        [$this->caseless, $this->ungreedy] = $modes;

        return new Group($group->kind, $body, $group->number, $group->name, $group->on, $group->off, $group->reset, $group->groups);
    }

    private function quantified(Quantified $quantified, bool $atEnd): SyntaxNode|null
    {
        $node = $this->node($quantified->node, false) ?? $quantified->node;

        // (?:a)+: a+
        if ($this->on(self::GROUPS) && self::plain($node) && count($node->body->branches) === 1
            && count($node->body->branches[0]->items) === 1 && Linter::isAtom($node->body->branches[0]->items[0])) {
            $this->changes[] = sprintf('%s becomes %s', $node, $node->body->branches[0]->items[0]);
            $node = $node->body->branches[0]->items[0];
        }

        $quantified = new Quantified($node, $quantified->min, $quantified->max, $quantified->mode);

        if ($this->on(self::QUANTIFIERS) && !Linter::captures($node)) {
            if ($quantified->max === 0) {
                $this->changes[] = sprintf('%s, repeated no times, is left out', $quantified);

                return null;
            }

            if ($quantified->min === 1 && $quantified->max === 1 && ($quantified->mode !== Quantified::POSSESSIVE || Linter::isCharacter($node))) {
                $this->changes[] = sprintf('%s becomes %s', $quantified, $node);

                return $node;
            }
        }

        $lazy = $quantified->mode === Quantified::LAZY && !$this->ungreedy
            || $quantified->mode === Quantified::GREEDY && $this->ungreedy && $quantified->min !== $quantified->max;

        if ($this->on(self::LAZY_END) && $atEnd && $lazy && !$this->calls && !Linter::captures($node)) {
            $short = match ($quantified->min) {
                0 => null,
                1 => $node,
                default => new Quantified($node, $quantified->min, $quantified->min),
            };
            $this->changes[] = sprintf('%s at the end takes as little as it can: %s', $quantified, $short === null ? 'nothing, so it is left out' : $short);

            return $short;
        }

        return $quantified;
    }

    private function characterClassNode(CharacterClass $class): SyntaxNode
    {
        if ($this->on(self::CLASSES)) {
            $items = [];

            foreach ($class->items as $item) {
                $single = $item instanceof Range && $item->from->codePoint === $item->to->codePoint;
                $items[] = $single ? $item->from : $item;

                if ($single) {
                    $this->changes[] = sprintf('the range %s becomes %s', $item->toClassString(), $item->from->toClassString());
                }
            }

            $class = new CharacterClass($class->negative, ...$items);
            [$class, $removed] = Linter::withoutDuplicates($class, $this->caseless);

            if ($removed !== []) {
                $this->changes[] = sprintf('%s, matched by other members, is left out of the class', implode(', ', $removed));
            }
        }

        $item = count($class->items) === 1 ? $class->items[0] : null;

        if ($this->on(self::CLASSES) && !$class->negative && ($item instanceof Literal || $item instanceof UnicodeProperty
            || ($item instanceof CharacterType && Linter::isCharacter($item)))) {
            $this->changes[] = sprintf('%s becomes %s', $class, $item);

            return $item;
        }

        if ($this->on(self::DIGITS) && !$this->utf && $item instanceof Range && $item->from->codePoint === 0x30 && $item->to->codePoint === 0x39) {
            $digits = new CharacterType($class->negative ? 'D' : 'd');
            $this->changes[] = sprintf('%s becomes %s', $class, $digits);

            return $digits;
        }

        return $class;
    }

    private function switch(string $on, string $off, bool $reset): void
    {
        if ($reset) {
            $this->caseless = $this->ungreedy = false;
        }

        $this->caseless = ($this->caseless || str_contains($on, 'i')) && !str_contains($off, 'i');
        $this->ungreedy = ($this->ungreedy || str_contains($on, 'U')) && !str_contains($off, 'U');
    }
}
