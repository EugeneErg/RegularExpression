<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Analysis;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\PosixClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;

use function array_map;
use function array_slice;
use function array_unique;
use function chr;
use function count;
use function end;
use function implode;
use function in_array;
use function is_int;
use function max;
use function mb_ord;
use function min;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;

/**
 * Finds the parts of a pattern that are most likely mistakes, and those that can be written
 * plainer. A rule reports only what it is sure of: when it cannot tell, it says nothing.
 *
 * @internal use RegularExpression::lint()
 */
final class Linter
{
    /**
     * the ASCII characters a character type always matches, whatever the mode and the locale.
     */
    private const TYPE_ASCII = [
        'd' => [[0x30, 0x39]],
        'w' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        's' => [[0x09, 0x0D], [0x20, 0x20]],
        'h' => [[0x09, 0x09], [0x20, 0x20]],
        'v' => [[0x0A, 0x0D]],
    ];

    /**
     * character types that are one character and can stand in a class.
     */
    private const CLASS_TYPES = ['d', 'D', 's', 'S', 'w', 'W', 'h', 'H', 'v', 'V'];

    /**
     * @var list<Finding>
     */
    private array $findings = [];

    private bool $caseless = false;

    private bool $multiline = false;

    /**
     * the U modifier: greedy and lazy swap.
     */
    private bool $ungreedy = false;

    private bool $utf = false;

    private bool $dollarEndOnly = false;

    private bool $dotAll = false;

    /**
     * a start option chose the line breaks: (*CRLF), (*ANY) ….
     */
    private bool $newlines = false;

    /**
     * the pattern has conditions: an empty group may be a flag for them.
     */
    private bool $conditions = false;

    /**
     * the pattern calls groups, or resets group numbers: where a part runs is not where it stands.
     */
    private bool $calls = false;

    /**
     * @var array<int, true> groups closed so far, in the order of the pattern
     */
    private array $opened = [];

    /**
     * @var array<string, list<int>> group numbers by name
     */
    private array $names = [];

    /**
     * What a part of a run is made of, or null if it cannot be in a run.
     */
    public static function runKey(SyntaxNode $node): string|null
    {
        if ($node instanceof Quantified) {
            $exact = $node->min === $node->max;

            return ($node->mode === Quantified::GREEDY || $exact) && self::isCharacter($node->node) ? (string) $node->node : null;
        }

        return self::isCharacter($node) ? (string) $node : null;
    }

    /**
     * @param list<SyntaxNode> $run
     *
     * @return array{SyntaxNode, int<0, max>, int<0, max>|null}
     */
    public static function merge(array $run): array
    {
        $min = 0;
        $max = 0;
        $atom = $run[0] instanceof Quantified ? $run[0]->node : $run[0];

        foreach ($run as $item) {
            [$low, $high] = $item instanceof Quantified ? [$item->min, $item->max] : [1, 1];
            $min += $low;
            $max = $max === null || $high === null ? null : $max + $high;
        }

        return [$atom, $min, $max];
    }

    /**
     * Whether some part of the tree, class members included, is as asked.
     *
     * @param callable(ClassItem|SyntaxNode): bool $test
     */
    public static function has(SyntaxNode|ClassItem $node, callable $test): bool
    {
        if ($test($node)) {
            return true;
        }

        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Group => [$node->body],
            $node instanceof Quantified => [$node->node],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            $node instanceof CharacterClass => $node->items,
            $node instanceof Range => [$node->from, $node->to],
            $node instanceof Pattern => [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::has($child, $test)) {
                return true;
            }
        }

        return false;
    }

    public static function captures(SyntaxNode $node): bool
    {
        return self::has($node, static fn (SyntaxNode|ClassItem $item): bool => $item instanceof Group && $item->kind === Group::CAPTURING);
    }

    /**
     * One character, whatever matches it: a, \d, [a-z], \p{L}, the dot.
     */
    public static function isCharacter(SyntaxNode $node): bool
    {
        return $node instanceof Literal || $node instanceof CharacterClass || $node instanceof UnicodeProperty
            || ($node instanceof CharacterType && (in_array($node->type, self::CLASS_TYPES, true) || $node->type === CharacterType::DOT || $node->type === 'N'));
    }

    /**
     * A part that a quantifier can follow without a group.
     */
    public static function isAtom(SyntaxNode $node): bool
    {
        return self::isCharacter($node) || $node instanceof Group || $node instanceof Backreference || $node instanceof Subroutine
            || ($node instanceof CharacterType && $node->type !== 'C');
    }

    /**
     * The class without the members its other members already match, and those members.
     *
     * @return array{CharacterClass, list<string>}
     */
    public static function withoutDuplicates(CharacterClass $class, bool $caseless): array
    {
        $kept = $class->items;
        $removed = [];

        // from the last: of two equal members, the first one stays
        foreach (array_reverse($class->items, true) as $index => $item) {
            $others = $kept;
            unset($others[$index]);

            if (self::covered($item, $others, $caseless)) {
                unset($kept[$index]);
                array_unshift($removed, $item->toClassString());
            }
        }

        return [$removed === [] ? $class : new CharacterClass($class->negative, ...$kept), $removed];
    }

    private static function hasMultibyte(string $bytes, bool $atEnd = false): bool
    {
        return preg_match(
            '{(?:[\\xC2-\\xDF][\\x80-\\xBF]|[\\xE0-\\xEF][\\x80-\\xBF]{2}|[\\xF0-\\xF4][\\x80-\\xBF]{3})' . ($atEnd ? '\\z' : '') . '}',
            $bytes,
        ) === 1;
    }

    /**
     * @param list<array{int, int}> $intervals
     */
    private static function contains(array $intervals, int $from, int $to): bool
    {
        // grow the covered part from $from while some interval goes on from it
        $next = $from;

        do {
            $grown = false;

            foreach ($intervals as [$low, $high]) {
                if ($low <= $next && $high >= $next) {
                    $next = $high + 1;
                    $grown = true;
                }
            }
        } while ($grown && $next <= $to);

        return $next > $to;
    }

    private static function hasCase(Alternation $body, bool $utf): bool
    {
        return self::has($body, static function (SyntaxNode|ClassItem $node) use ($utf): bool {
            return match (true) {
                $node instanceof Literal => self::isCased($node->codePoint, $utf),
                $node instanceof Range => $node->from->codePoint <= 0x7A && $node->to->codePoint >= 0x41
                    || ($utf && $node->to->codePoint >= 0xAA),
                $node instanceof Backreference, $node instanceof UnicodeProperty, $node instanceof PosixClass => true,
                default => false,
            };
        });
    }

    private static function isCased(int $codePoint, bool $utf): bool
    {
        if ($codePoint < 0x80 || !$utf) {
            return $codePoint >= 0x41 && $codePoint <= 0x5A || $codePoint >= 0x61 && $codePoint <= 0x7A;
        }

        $char = mb_chr($codePoint, 'UTF-8');

        return mb_strtolower($char, 'UTF-8') !== mb_strtoupper($char, 'UTF-8');
    }

    private static function calls(Alternation $body): bool
    {
        return self::has($body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Subroutine
            || ($node instanceof Group && $node->kind === Group::BRANCH_RESET)
            || ($node instanceof Conditional && $node->condition === 'DEFINE')
            || ($node instanceof OptionSetting && str_contains($node->on, 'J'))
            || ($node instanceof Group && str_contains($node->on, 'J')));
    }

    /**
     * Whether the part can match without taking a character, as its own structure says.
     */
    private static function canBeEmpty(SyntaxNode $node): bool
    {
        if (self::has($node, static fn (SyntaxNode|ClassItem $item): bool => $item instanceof Backreference || $item instanceof Subroutine
            || $item instanceof Assertion || ($item instanceof Group && $item->isAssertion()) || $item instanceof Conditional)) {
            return false;
        }

        return $node->getMinLength() === 0;
    }

    /**
     * @param list<array{Sequence, int}> $path
     */
    private static function consumesBefore(array $path): bool
    {
        foreach ($path as [$sequence, $index]) {
            foreach (array_slice($sequence->items, 0, $index) as $item) {
                if ($item->getMinLength() > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{Sequence, int}> $path
     */
    private static function consumesAfter(array $path): bool
    {
        foreach ($path as [$sequence, $index]) {
            foreach (array_slice($sequence->items, $index + 1) as $item) {
                if ($item->getMinLength() > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether nothing at all comes after the part: no character, no assertion, no repetition.
     *
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private static function endsThePattern(array $path, array $ancestors): bool
    {
        foreach ($path as [$sequence, $index]) {
            if ($index !== count($sequence->items) - 1) {
                return false;
            }
        }

        foreach ($ancestors as $ancestor) {
            if ($ancestor instanceof Quantified && $ancestor->max !== 1
                || $ancestor instanceof Group && $ancestor->kind !== Group::CAPTURING && $ancestor->kind !== Group::NON_CAPTURING
                || $ancestor instanceof Conditional) {
                return false;
            }
        }

        return true;
    }

    private static function isAlphanumeric(int $codePoint): bool
    {
        return $codePoint >= 0x30 && $codePoint <= 0x39 || $codePoint >= 0x41 && $codePoint <= 0x5A || $codePoint >= 0x61 && $codePoint <= 0x7A;
    }

    private static function range(int $from, int $to): string
    {
        return $from === $to ? chr($from) : chr($from) . '-' . chr($to);
    }

    /**
     * @param array<int, ClassItem> $others
     */
    private static function covered(ClassItem $item, array $others, bool $caseless): bool
    {
        if (!$item instanceof Literal && !$item instanceof Range) {
            foreach ($others as $other) {
                if ($other === $item) {
                    return true;
                }
            }

            return false;
        }

        $intervals = [];

        foreach ($others as $other) {
            foreach (self::intervals($other, $caseless) as $interval) {
                $intervals[] = $interval;
            }
        }

        [$from, $to] = $item instanceof Literal ? [$item->codePoint, $item->codePoint] : [$item->from->codePoint, $item->to->codePoint];

        return self::contains($intervals, $from, $to);
    }

    /**
     * The characters a member surely matches, as ranges of code points; letters in both cases
     * in a caseless class.
     *
     * @return list<array{int, int}>
     */
    private static function intervals(ClassItem $item, bool $caseless): array
    {
        $intervals = match (true) {
            $item instanceof Literal => [[$item->codePoint, $item->codePoint]],
            $item instanceof Range => [[$item->from->codePoint, $item->to->codePoint]],
            $item instanceof CharacterType => self::TYPE_ASCII[$item->type] ?? [],
            default => [],
        };

        if (!$caseless) {
            return $intervals;
        }

        foreach ($intervals as [$from, $to]) {
            foreach ([[0x41, 0x5A, 0x20], [0x61, 0x7A, -0x20]] as [$low, $high, $shift]) {
                if ($from <= $high && $to >= $low) {
                    $intervals[] = [max($from, $low) + $shift, min($to, $high) + $shift];
                }
            }
        }

        return $intervals;
    }

    /**
     * The one character a part surely starts with, when it is a plain character: a, a+, a{2}.
     */
    private static function firstCharacter(SyntaxNode|null $node): SyntaxNode|null
    {
        if ($node instanceof Quantified && $node->min > 0) {
            $node = $node->node;
        }

        return $node instanceof Literal ? $node : null;
    }

    private static function lastCharacter(SyntaxNode|null $node): SyntaxNode|null
    {
        return self::firstCharacter($node);
    }

    /**
     * @return list<Finding>
     *
     * @throws RegularExpressionException
     */
    public function lint(RegularExpression $regex, float $reDoSSeconds = 1.0): array
    {
        $tree = $regex->syntaxTree();
        $this->findings = [];
        $this->utf = $regex->isUtf();
        $this->caseless = str_contains($regex->modifiers, 'i');
        $this->multiline = str_contains($regex->modifiers, 'm');
        $this->dollarEndOnly = str_contains($regex->modifiers, 'D');
        $this->ungreedy = str_contains($regex->modifiers, 'U');
        $this->dotAll = str_contains($regex->modifiers, 's');
        $this->newlines = false;

        foreach ($tree->options as $option) {
            $this->newlines = $this->newlines || in_array($option->name, ['CR', 'LF', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'], true);
        }

        $this->conditions = self::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Conditional);
        $this->calls = self::calls($tree->body);
        $this->opened = [];
        $this->names = [];

        foreach ($tree->groups as $number => $name) {
            if ($name !== null) {
                $this->names[$name][] = $number;
            }
        }

        $this->alternation($tree->body, [], [], false, false);
        $this->unusedModifiers($regex, $tree);
        $this->sourceRules($regex, $tree);
        $this->dollarNewline($regex, $tree);

        if ($reDoSSeconds > 0) {
            foreach ($regex->findReDoS($reDoSSeconds) as $vulnerability) {
                $this->report(
                    'redos',
                    Finding::WARNING,
                    sprintf(
                        'can backtrack without end (%s ReDoS): %s; PCRE gives up on "%s"',
                        $vulnerability->kind,
                        $vulnerability->reason,
                        $vulnerability->attack,
                    ),
                    $vulnerability->part,
                    $vulnerability->fix,
                );
            }
        }

        return $this->findings;
    }

    /**
     * @param list<array{Sequence, int}> $path the sequences around the node and where it stands in each
     * @param list<SyntaxNode> $ancestors the nodes around it, the nearest last
     */
    private function alternation(Alternation $alternation, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        $this->anchoredBranches($alternation);
        $this->duplicateBranches($alternation);
        $this->characterBranches($alternation, $ancestors);
        $this->dotOrNewline($alternation);
        $this->emptyBranch($alternation, $ancestors);

        if (!$lookaround && !$this->calls && self::endsThePattern($path, $ancestors)) {
            $this->unreachableBranches($alternation);
        }

        foreach ($alternation->branches as $branch) {
            $this->sequence($branch, $path, [...$ancestors, $alternation], $lookaround, $repeated);
        }
    }

    /**
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private function sequence(Sequence $sequence, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        $this->repeatedRuns($sequence);
        $this->multibyteRepeats($sequence);

        foreach ($sequence->items as $index => $item) {
            if ($item instanceof OptionSetting) {
                $this->redundantOptions($item->on, $item->off, $item->reset, (string) $item);
                $this->switch($item->on, $item->off, $item->reset);

                continue;
            }

            if (!$this->calls) {
                $this->neighbours($sequence->items, $index);
            }

            $this->node($item, [...$path, [$sequence, $index]], [...$ancestors, $sequence], $lookaround, $repeated);
        }
    }

    /**
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private function node(SyntaxNode $node, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        match (true) {
            $node instanceof Group => $this->group($node, $path, $ancestors, $lookaround, $repeated),
            $node instanceof Quantified => $this->quantified($node, $path, $ancestors, $lookaround, $repeated),
            $node instanceof Conditional => $this->conditional($node, $path, $ancestors, $lookaround, $repeated),
            $node instanceof CharacterClass => $this->characterClass($node),
            $node instanceof Assertion => $this->assertion($node, $path, $lookaround),
            $node instanceof Backreference => $this->backreference($node, $repeated),
            default => null,
        };
    }

    /**
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private function group(Group $group, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        $parent = $ancestors[count($ancestors) - 1] ?? null;

        if ($group->kind === Group::NON_CAPTURING && $group->on === '' && $group->off === '' && !$group->reset) {
            $this->plainGroup($group, $parent);
        }

        $modes = [$this->caseless, $this->multiline, $this->ungreedy, $this->dotAll];
        $this->redundantOptions($group->on, $group->off, $group->reset, (string) $group);
        $this->switch($group->on, $group->off, $group->reset);
        $this->alternation($group->body, $path, [...$ancestors, $group], $lookaround || $group->isAssertion(), $repeated);
        [$this->caseless, $this->multiline, $this->ungreedy, $this->dotAll] = $modes;

        if ($group->kind === Group::CAPTURING && !$this->conditions && $group->body->getMaxLength() === 0) {
            $this->report(
                'group.emptyCapture',
                Finding::INFO,
                sprintf('group %s can only capture an empty string', $group->name ?? (string) $group->number),
                (string) $group,
            );
        }

        // set when it closes: inside itself, the group has not matched yet
        if ($group->kind === Group::CAPTURING && $group->number !== null) {
            $this->opened[$group->number] = true;
        }
    }

    /**
     * (?:a), (?:a)+ and (?:): a group that groups nothing.
     */
    private function plainGroup(Group $group, SyntaxNode|null $parent): void
    {
        $branches = $group->body->branches;

        if (count($branches) !== 1) {
            return;
        }

        $items = $branches[0]->items;

        foreach ($items as $item) {
            // (?:(?i)a)b: the option ends with the group
            if ($item instanceof OptionSetting) {
                return;
            }
        }

        if ($items === [] && $parent instanceof Sequence) {
            $this->report('group.empty', Finding::INFO, 'an empty group matches nothing and can be left out', (string) $group, '');

            return;
        }

        if ($parent instanceof Sequence) {
            $this->report('group.redundant', Finding::INFO, 'the group groups nothing: its parts can stand on their own', (string) $group, (string) $branches[0]);
        } elseif ($parent instanceof Quantified && $parent->max !== 0 && count($items) === 1 && self::isAtom($items[0])) {
            $this->report(
                'group.redundant',
                Finding::INFO,
                'the group holds one part, which can be repeated on its own',
                (string) $parent,
                (string) new Quantified($items[0], $parent->min, $parent->max, $parent->mode),
            );
        }
    }

    /**
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private function quantified(Quantified $quantified, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        $node = $quantified->node;
        $many = $quantified->max === null || $quantified->max > 1;

        if ($node instanceof Assertion || ($node instanceof Group && $node->isAssertion())) {
            $this->report(
                'quantifier.assertion',
                Finding::WARNING,
                $quantified->min === 0
                    ? 'an assertion that may be skipped checks nothing'
                    : 'an assertion matches no characters: repeating it checks the same thing again',
                (string) $quantified,
                self::captures($node) ? null : ($quantified->min === 0 ? '' : (string) $node),
            );
        }

        if ($quantified->min === 1 && $quantified->max === 1 && ($quantified->mode !== Quantified::POSSESSIVE || self::isAtom($node))) {
            $this->report('quantifier.redundant', Finding::INFO, '{1} repeats once: it can be left out', (string) $quantified, (string) $node);
        } elseif ($quantified->max === 0 && !self::captures($node)) {
            $this->report('quantifier.zero', Finding::WARNING, '{0} repeats no times: the part is skipped, as if it were not there', (string) $quantified, '');
        }

        if ($many && $node instanceof Group && $node->kind === Group::CAPTURING) {
            $items = $node->body->branches[0]->items;
            $atom = count($node->body->branches) === 1 && count($items) === 1 && self::isAtom($items[0])
                ? $items[0]
                : new Group(Group::NON_CAPTURING, $node->body);
            $inner = new Quantified($atom, $quantified->min, $quantified->max, $quantified->mode);
            $fix = $node->name === null ? '(' . $inner . ')' : '(?<' . $node->name . '>' . $inner . ')';
            $this->report(
                'group.quantifiedCapture',
                Finding::INFO,
                sprintf('group %s is repeated: it keeps only what the last repetition matched', $node->name ?? (string) $node->number),
                (string) $quantified,
                $fix,
            );
        }

        if ($many && self::canBeEmpty($node)) {
            $this->report(
                'quantifier.emptyRepeat',
                Finding::WARNING,
                'repeats a part that can match nothing: the repeat adds nothing, and can make matching slow',
                (string) $quantified,
            );
        }

        $lazy = $quantified->mode === Quantified::LAZY && !$this->ungreedy
            || $quantified->mode === Quantified::GREEDY && $this->ungreedy && $quantified->min !== $quantified->max;

        if ($lazy && !$lookaround && !$this->calls && self::endsThePattern($path, $ancestors)) {
            $this->report(
                'quantifier.lazyAtEnd',
                Finding::WARNING,
                'a lazy repeat at the end of the pattern always takes as little as it can: '
                    . match ($quantified->min) {
                        0 => 'nothing',
                        1 => 'one repetition',
                        default => $quantified->min . ' repetitions',
                    },
                (string) $quantified,
                self::captures($node) ? null : match ($quantified->min) {
                    0 => '',
                    1 => (string) $node,
                    default => (string) new Quantified($node, $quantified->min, $quantified->min),
                },
            );
        }

        $this->node($node, $path, [...$ancestors, $quantified], $lookaround, $repeated || $many);
    }

    /**
     * @param list<array{Sequence, int}> $path
     * @param list<SyntaxNode> $ancestors
     */
    private function conditional(Conditional $conditional, array $path, array $ancestors, bool $lookaround, bool $repeated): void
    {
        if ($conditional->condition instanceof Group) {
            $this->group($conditional->condition, $path, [...$ancestors, $conditional], true, $repeated);
        }

        foreach ($conditional->body->branches as $branch) {
            $this->sequence($branch, $path, [...$ancestors, $conditional], $lookaround, $repeated);
        }
    }

    /**
     * ^ after a character, or \z before one: never true.
     *
     * @param list<array{Sequence, int}> $path
     */
    private function assertion(Assertion $assertion, array $path, bool $lookaround): void
    {
        if ($lookaround || $this->calls) {
            return;
        }

        $start = in_array($assertion->text, ['\\A', '\\G'], true) || ($assertion->text === '^' && !$this->multiline);
        $end = $assertion->text === '\\z' || ($assertion->text === '$' && $this->dollarEndOnly && !$this->multiline);

        if ($start && self::consumesBefore($path)) {
            $this->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the start of the subject, but characters must come before it here: this never matches', $assertion->text),
                (string) $assertion,
            );
        } elseif ($end && self::consumesAfter($path)) {
            $this->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the end of the subject, but characters must come after it here: this never matches', $assertion->text),
                (string) $assertion,
            );
        }
    }

    /**
     * \1 before group 1: an unset group matches nothing.
     */
    private function backreference(Backreference $reference, bool $repeated): void
    {
        if ($repeated || $this->calls) {
            return;
        }

        $numbers = is_int($reference->group) ? [$reference->group] : ($this->names[$reference->group] ?? []);

        if ($numbers === []) {
            return;
        }

        foreach ($numbers as $number) {
            if (isset($this->opened[$number])) {
                return;
            }
        }

        $this->report(
            'backreference.unset',
            Finding::WARNING,
            sprintf('refers to group %s, which has not matched yet here: this never matches', is_int($reference->group) ? $reference->group : '"' . $reference->group . '"'),
            (string) $reference,
        );
    }

    private function characterClass(CharacterClass $class): void
    {
        $this->multibyteClass($class);
        $this->suspiciousRanges($class);

        foreach ($class->items as $item) {
            if ($item instanceof Range && $item->from->codePoint === $item->to->codePoint) {
                $this->report('class.singleRange', Finding::INFO, 'a range of one character is the character', $item->toClassString(), $item->from->toClassString());
            }
        }

        if (!$this->barInClass($class)) {
            $this->duplicateMembers($class);
        }

        if ($class->negative || count($class->items) !== 1) {
            return;
        }

        $item = $class->items[0];

        if ($item instanceof Literal || $item instanceof UnicodeProperty
            || ($item instanceof CharacterType && in_array($item->type, self::CLASS_TYPES, true))) {
            $this->report('class.single', Finding::INFO, 'a class of one member is the member itself', (string) $class, (string) $item);
        } elseif (!$this->utf && $item instanceof Range && $item->from->codePoint === 0x30 && $item->to->codePoint === 0x39) {
            $this->report('class.digits', Finding::INFO, '[0-9] is \\d without the u modifier', (string) $class, '\\d');
        }
    }

    /**
     * [é] without u: two bytes, each a member.
     */
    private function multibyteClass(CharacterClass $class): void
    {
        if ($this->utf) {
            return;
        }

        $bytes = '';

        foreach ($class->items as $item) {
            if ($item instanceof Literal) {
                $bytes .= chr($item->codePoint&0xFF);
            } elseif ($item instanceof Range) {
                $bytes .= chr($item->from->codePoint&0xFF) . '-' . chr($item->to->codePoint&0xFF);
            } else {
                $bytes .= ' ';
            }
        }

        if (self::hasMultibyte($bytes)) {
            $this->report(
                'unicode.multibyteWithoutU',
                Finding::ERROR,
                'a character of several bytes in a class without the u modifier: each byte is a member of its own',
                (string) $class,
            );
        }
    }

    /**
     * é+ without u: the + repeats the last byte.
     */
    private function multibyteRepeats(Sequence $sequence): void
    {
        if ($this->utf) {
            return;
        }

        $bytes = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof Literal) {
                $bytes .= chr($item->codePoint&0xFF);

                continue;
            }

            if ($item instanceof Quantified && $item->node instanceof Literal && $item->node->codePoint >= 0x80
                && self::hasMultibyte($bytes . chr($item->node->codePoint&0xFF), true)) {
                $this->report(
                    'unicode.multibyteWithoutU',
                    Finding::ERROR,
                    'a character of several bytes repeated without the u modifier: only its last byte is repeated',
                    (string) $item,
                );
            }

            $bytes = '';
        }
    }

    /**
     * [A-z]: the range takes [ \ ] ^ _ ` as well.
     */
    private function suspiciousRanges(CharacterClass $class): void
    {
        foreach ($class->items as $item) {
            if (!$item instanceof Range) {
                continue;
            }

            [$from, $to] = [$item->from->codePoint, $item->to->codePoint];

            if (!self::isAlphanumeric($from) || !self::isAlphanumeric($to)
                || ($to < 0x3A || $from > 0x40) && ($to < 0x5B || $from > 0x60)) {
                continue;
            }

            $pieces = [];

            foreach ([[0x30, 0x39], [0x41, 0x5A], [0x61, 0x7A]] as [$low, $high]) {
                if ($from <= $high && $to >= $low) {
                    $pieces[] = self::range(max($from, $low), min($to, $high));
                }
            }

            $this->report(
                'class.suspiciousRange',
                Finding::WARNING,
                sprintf('the range %s takes the punctuation between letters and digits too', $item->toClassString()),
                $item->toClassString(),
                implode('', $pieces),
            );
        }
    }

    /**
     * [jpg|png]: one character, | among them.
     */
    private function barInClass(CharacterClass $class): bool
    {
        if ($class->negative) {
            return false;
        }

        $items = $class->items;
        $words = [''];

        foreach ($items as $index => $item) {
            if (!$item instanceof Literal) {
                return false;
            }

            if ($item->codePoint !== 0x7C) {
                $words[count($words) - 1] .= $item->value();

                continue;
            }

            $before = $items[$index - 1] ?? null;
            $after = $items[$index + 1] ?? null;

            if (!$before instanceof Literal || !$after instanceof Literal
                || !self::isAlphanumeric($before->codePoint) || !self::isAlphanumeric($after->codePoint)) {
                return false;
            }

            $words[] = '';
        }

        if (count($words) < 2) {
            return false;
        }

        $this->report(
            'class.alternation',
            Finding::WARNING,
            '| in a class is a character like any other: the class matches one character, not one of the words',
            (string) $class,
            '(?:' . implode('|', array_map(RegularExpression::quote(...), $words)) . ')',
        );

        return true;
    }

    /**
     * [a-za], [\d0-9]: a member the others already match.
     */
    private function duplicateMembers(CharacterClass $class): void
    {
        [$kept, $removed] = self::withoutDuplicates($class, $this->caseless);

        if ($removed === []) {
            return;
        }

        $this->report(
            'class.duplicate',
            Finding::INFO,
            sprintf('the class matches %s through its other members already', implode(', ', $removed)),
            (string) $class,
            (string) $kept,
        );
    }

    /**
     * ^a|b$: the anchors bind the first and the last branch only.
     */
    private function anchoredBranches(Alternation $alternation): void
    {
        $branches = $alternation->branches;
        $count = count($branches);

        // ^\s+|\s+$ trims both ends: two branches are often meant so
        if ($count < 3) {
            return;
        }

        $first = $branches[0]->items[0] ?? null;
        $last = $branches[$count - 1]->items[count($branches[$count - 1]->items) - 1] ?? null;

        if (!$first instanceof Assertion || !in_array($first->text, ['^', '\\A'], true)
            || !$last instanceof Assertion || !in_array($last->text, ['$', '\\z', '\\Z'], true)) {
            return;
        }

        $loose = false;

        foreach (array_slice($branches, 1, -1) as $branch) {
            $loose = $loose || !self::has($branch, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion);
        }

        if (!$loose) {
            return;
        }

        $branches[0] = new Sequence(...array_slice($branches[0]->items, 1));
        $branches[$count - 1] = new Sequence(...array_slice($branches[$count - 1]->items, 0, -1));

        $this->report(
            'anchor.alternation',
            Finding::WARNING,
            sprintf('%s binds the first branch only and %s the last one only: the other branches match anywhere', $first->text, $last->text),
            (string) $alternation,
            $first . '(?:' . new Alternation(...$branches) . ')' . $last,
        );
    }

    /**
     * a|b|a: the second a is never tried.
     */
    private function duplicateBranches(Alternation $alternation): void
    {
        $seen = [];

        foreach ($alternation->branches as $branch) {
            $text = (string) $branch;

            if (isset($seen[$text]) && !self::captures($branch)) {
                $this->report(
                    'alternation.duplicate',
                    Finding::WARNING,
                    'the same branch twice: the second one never matches what the first did not',
                    $text === '' ? '(empty branch)' : $text,
                );
            }

            $seen[$text] = true;
        }
    }

    /**
     * a|b|\d: one character from a class.
     *
     * @param list<SyntaxNode> $ancestors
     */
    private function characterBranches(Alternation $alternation, array $ancestors): void
    {
        if (count($alternation->branches) < 2 || !end($ancestors) instanceof Group) {
            return;
        }

        $items = [];

        foreach ($alternation->branches as $branch) {
            if (count($branch->items) !== 1) {
                return;
            }

            $item = $branch->items[0];

            if ($item instanceof CharacterClass && !$item->negative) {
                $items = [...$items, ...$item->items];
            } elseif ($item instanceof Literal || $item instanceof UnicodeProperty
                || ($item instanceof CharacterType && in_array($item->type, self::CLASS_TYPES, true))) {
                $items[] = $item;
            } else {
                return;
            }
        }

        $this->report(
            'alternation.characters',
            Finding::INFO,
            'every branch is one character: a class says it shorter and matches faster',
            (string) $alternation,
            (string) new CharacterClass(false, ...$items),
        );
    }

    /**
     * \d\d\d\d, a a*: one part repeated.
     */
    private function repeatedRuns(Sequence $sequence): void
    {
        $items = $sequence->items;
        $count = count($items);

        for ($start = 0; $start < $count; $start = $end) {
            $key = self::runKey($items[$start]);
            $end = $start + 1;

            if ($key === null) {
                continue;
            }

            $quantified = $items[$start] instanceof Quantified;

            while ($end < $count && self::runKey($items[$end]) === $key) {
                $quantified = $quantified || $items[$end] instanceof Quantified;
                ++$end;
            }

            $length = $end - $start;

            if ($length < 2 || (!$quantified && $length < 4)) {
                continue;
            }

            $run = array_slice($items, $start, $length);
            [$atom, $min, $max] = self::merge($run);
            $merged = (string) ($min === 1 && $max === 1 ? $atom : new Quantified($atom, $min, $max));
            $text = implode('', array_map(strval(...), $run));

            // \s\s+ is no longer than \s{2,}
            if (strlen($merged) >= strlen($text)) {
                continue;
            }

            $this->report(
                'quantifier.mergeable',
                Finding::INFO,
                'one part repeated in a row: a single quantifier says it shorter',
                $text,
                $merged,
            );
        }
    }

    private function unusedModifiers(RegularExpression $regex, Pattern $tree): void
    {
        $text = (string) $tree;
        $used = [
            'i' => self::hasCase($tree->body, $this->utf),
            's' => self::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof CharacterType && $node->type === CharacterType::DOT),
            'm' => self::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion && in_array($node->text, ['^', '$'], true)),
            'D' => !str_contains($regex->modifiers, 'm') && self::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion && $node->text === '$'),
            'U' => self::has($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Quantified),
        ];

        foreach ($used as $modifier => $isUsed) {
            // (?-i) and the like: the modifier is about more than the tree shows
            if ($isUsed || !str_contains($regex->modifiers, $modifier) || preg_match('{\\(\\?[\\w^-]*' . $modifier . '}', $text) === 1) {
                continue;
            }

            $this->report(
                'modifier.unused',
                Finding::INFO,
                sprintf('the %s modifier changes nothing in this pattern', $modifier),
                $modifier,
                '',
            );
        }
    }

    /**
     * Two neighbours that cannot both match: a*+a, (?=a)b, a\bb, $a, a^.
     *
     * @param list<SyntaxNode> $items
     */
    private function neighbours(array $items, int $index): void
    {
        $item = $items[$index];
        $next = self::firstCharacter($items[$index + 1] ?? null);
        $previous = self::lastCharacter($items[$index - 1] ?? null);

        // a*+a: the repeat takes every a and gives none back
        if ($item instanceof Quantified && $item->mode === Quantified::POSSESSIVE && $item->max === null
            && self::isCharacter($item->node) && $next instanceof Literal
            && CharacterSets::surelyMatches($item->node, $next->codePoint, $this->caseless, $this->dotAll)) {
            $this->report(
                'quantifier.possessiveImpossible',
                Finding::WARNING,
                sprintf('%s takes every %s and gives none back, so nothing is left for what follows: this never matches', $item, $next),
                (string) $item,
            );
        }

        if ($item instanceof Group && in_array($item->kind, [Group::LOOKAHEAD, Group::NEGATIVE_LOOKAHEAD], true) && $next instanceof Literal) {
            $this->lookaheadAgainst($item, $next);
        }

        if ($item instanceof Group && in_array($item->kind, [Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND], true) && $previous instanceof Literal) {
            $this->lookbehindAgainst($item, $previous);
        }

        if ($item instanceof Assertion && $previous instanceof Literal && $next instanceof Literal && in_array($item->text, ['\\b', '\\B'], true)) {
            $word = [CharacterSets::isWord($previous->codePoint), CharacterSets::isWord($next->codePoint)];
            $known = (CharacterSets::isWord($previous->codePoint) || CharacterSets::isNonWord($previous->codePoint))
                && (CharacterSets::isWord($next->codePoint) || CharacterSets::isNonWord($next->codePoint));

            if ($known && ($item->text === '\\b') === ($word[0] === $word[1])) {
                $this->report(
                    'anchor.impossibleBoundary',
                    Finding::WARNING,
                    sprintf('%s between %s and %s is never true: this never matches', $item->text, $previous, $next),
                    (string) $item,
                );
            }
        }

        if ($this->newlines || !$item instanceof Assertion) {
            return;
        }

        // without m, ^ and $ with D are the rule about the whole subject's
        if (in_array($item->text, ['$', '\\Z'], true) && !($item->text === '$' && $this->dollarEndOnly && !$this->multiline)
            && $next instanceof Literal && !CharacterSets::isLineBreak($next->codePoint)) {
            $this->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the end of a line, but %s comes after it here: this never matches', $item->text, $next),
                (string) $item,
            );
        } elseif ($item->text === '^' && $this->multiline && $previous instanceof Literal && !CharacterSets::isLineBreak($previous->codePoint)) {
            $this->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('^ is the start of a line, but %s comes before it here: this never matches', $previous),
                (string) $item,
            );
        }
    }

    private function lookaheadAgainst(Group $lookahead, Literal $next): void
    {
        $branches = $lookahead->body->branches;

        if ($lookahead->kind === Group::LOOKAHEAD) {
            foreach ($branches as $branch) {
                $first = self::firstCharacter($branch->items[0] ?? null);

                if (!$first instanceof Literal || !CharacterSets::surelyMisses($first, $next->codePoint, $this->caseless)) {
                    return;
                }
            }

            $message = sprintf('%s wants another character than the %s that follows: this never matches', $lookahead, $next);
        } else {
            $hit = false;

            foreach ($branches as $branch) {
                $hit = $hit || (count($branch->items) === 1 && self::isCharacter($branch->items[0])
                    && CharacterSets::surelyMatches($branch->items[0], $next->codePoint, $this->caseless, $this->dotAll));
            }

            if (!$hit) {
                return;
            }

            $message = sprintf('%s forbids the %s that follows: this never matches', $lookahead, $next);
        }

        $this->report('lookaround.impossible', Finding::WARNING, $message, (string) $lookahead);
    }

    private function lookbehindAgainst(Group $lookbehind, Literal $previous): void
    {
        $branches = $lookbehind->body->branches;

        if ($lookbehind->kind === Group::LOOKBEHIND) {
            foreach ($branches as $branch) {
                $last = self::lastCharacter($branch->items[count($branch->items) - 1] ?? null);

                if (!$last instanceof Literal || !CharacterSets::surelyMisses($last, $previous->codePoint, $this->caseless)) {
                    return;
                }
            }

            $message = sprintf('%s wants another character than the %s before it: this never matches', $lookbehind, $previous);
        } else {
            $hit = false;

            foreach ($branches as $branch) {
                $hit = $hit || (count($branch->items) === 1 && self::isCharacter($branch->items[0])
                    && CharacterSets::surelyMatches($branch->items[0], $previous->codePoint, $this->caseless, $this->dotAll));
            }

            if (!$hit) {
                return;
            }

            $message = sprintf('%s forbids the %s before it: this never matches', $lookbehind, $previous);
        }

        $this->report('lookaround.impossible', Finding::WARNING, $message, (string) $lookbehind);
    }

    /**
     * (?i) when i is on already.
     */
    private function redundantOptions(string $on, string $off, bool $reset, string $text): void
    {
        if ($reset) {
            return;
        }

        $state = ['i' => $this->caseless, 'm' => $this->multiline, 's' => $this->dotAll, 'U' => $this->ungreedy];
        $same = [];

        foreach ($state as $letter => $isOn) {
            if (str_contains($on, $letter) && $isOn || str_contains($off, $letter) && !$isOn) {
                $same[] = $letter;
            }
        }

        if ($same !== []) {
            $this->report(
                'modifier.redundant',
                Finding::INFO,
                sprintf('%s sets %s as it already is', $text, implode(', ', $same)),
                $text,
            );
        }
    }

    /**
     * (.|\n): any character, slowly.
     */
    private function dotOrNewline(Alternation $alternation): void
    {
        $texts = array_map(strval(...), $alternation->branches);

        if (count($texts) === 2 && in_array('.', $texts, true) && in_array('\\n', $texts, true)) {
            $this->report(
                'alternation.dotNewline',
                Finding::WARNING,
                'any character, written as a choice: one branch tried after another, for every character',
                (string) $alternation,
                '[\\s\\S]',
            );
        }
    }

    /**
     * (?:a|): an optional part.
     *
     * @param list<SyntaxNode> $ancestors
     */
    private function emptyBranch(Alternation $alternation, array $ancestors): void
    {
        $branches = $alternation->branches;
        $group = end($ancestors);

        if (count($branches) !== 2 || !$group instanceof Group || $group->kind !== Group::NON_CAPTURING
            || $group->on !== '' || $group->off !== '' || ($branches[0]->items === []) === ($branches[1]->items === [])) {
            return;
        }

        $full = $branches[0]->items === [] ? $branches[1] : $branches[0];
        $inner = count($full->items) === 1 && self::isAtom($full->items[0]) ? (string) $full : '(?:' . $full . ')';

        $this->report(
            'alternation.empty',
            Finding::INFO,
            'a branch of nothing makes the other one optional',
            (string) $group,
            $inner . ($branches[0]->items === [] ? '??' : '?'),
        );
    }

    /**
     * (?:a|ab) at the end: a always wins, ab is never tried.
     */
    private function unreachableBranches(Alternation $alternation): void
    {
        $texts = [];

        foreach ($alternation->branches as $branch) {
            $text = '';

            foreach ($branch->items as $item) {
                if (!$item instanceof Literal || $item->codePoint >= 0x80 && $this->caseless) {
                    $text = null;

                    break;
                }

                $text .= $this->caseless ? strtolower($item->value()) : $item->value();
            }

            foreach ($texts as $earlier) {
                // an empty match is tried again for a longer one by preg_match_all() and preg_replace()
                if ($text !== null && $earlier !== null && $earlier !== '' && $earlier !== $text && str_starts_with($text, $earlier)) {
                    $this->report(
                        'alternation.unreachable',
                        Finding::WARNING,
                        'an earlier branch matches the start of this one, and nothing follows: this branch never matches; put the longer one first',
                        (string) $branch,
                    );

                    break;
                }
            }

            $texts[] = $text;
        }
    }

    /**
     * Rules about how the pattern is written, not what it means.
     */
    private function sourceRules(RegularExpression $regex, Pattern $tree): void
    {
        $source = $regex->pattern;

        // \1 in a class: a character, not a reference
        if (preg_match('{(?<!\\\\)(?:\\\\\\\\)*\\[(?:[^\\]\\\\]|\\\\.)*?(\\\\[1-7])(?![0-9])}', $source, $match) === 1) {
            $this->report(
                'class.octalReference',
                Finding::WARNING,
                sprintf('%s in a class is the character with code %s, not a reference to a group: references do not work in a class', $match[1], $match[1][1]),
                $match[1],
            );
        }

        // characters that cannot be seen
        if (preg_match_all('{[\\x{00A0}\\x{00AD}\\x{1680}\\x{180E}\\x{2000}-\\x{200F}\\x{2028}-\\x{202F}\\x{205F}-\\x{206F}\\x{3000}\\x{FEFF}]}u', $source, $found) > 0) {
            foreach (array_unique($found[0]) as $char) {
                $code = sprintf('\\x{%x}', mb_ord($char, 'UTF-8'));
                $this->report('literal.invisible', Finding::INFO, sprintf('a character that cannot be seen, %s, written as it is', $code), $code, $code);
            }
        }

        if (str_contains($regex->modifiers, 'x') && preg_match('{[\\s#]}', $source) !== 1) {
            $this->report('modifier.unused', Finding::INFO, 'the x modifier changes nothing in this pattern', 'x', '');
        }

        if (!$this->utf) {
            $property = null;
            self::has($tree->body, static function (SyntaxNode|ClassItem $node) use (&$property): bool {
                if ($node instanceof UnicodeProperty) {
                    $property ??= $node;

                    return true;
                }

                return false;
            });

            if ($property !== null) {
                $this->report(
                    'unicode.propertyWithoutU',
                    Finding::WARNING,
                    'a Unicode property without the u modifier reads bytes: é is two bytes, and neither is a letter',
                    (string) $property,
                );
            }
        }
    }

    /**
     * ^…$ for checking input: $ lets a line break through at the end.
     */
    private function dollarNewline(RegularExpression $regex, Pattern $tree): void
    {
        $branches = $tree->body->branches;

        if (count($branches) !== 1 || $this->dollarEndOnly || str_contains($regex->modifiers, 'm') || $this->newlines) {
            return;
        }

        $items = $branches[0]->items;
        $first = $items[0] ?? null;
        $last = $items[count($items) - 1] ?? null;

        if ($first instanceof Assertion && in_array($first->text, ['^', '\\A'], true) && $last instanceof Assertion && $last->text === '$') {
            $this->report(
                'anchor.dollarNewline',
                Finding::INFO,
                '$ at the end also matches before a final line break: "abc\\n" passes a check of "abc"; \\z or the D modifier does not let it through',
                '$',
                '\\z',
            );
        }
    }

    private function switch(string $on, string $off, bool $reset): void
    {
        if ($reset) {
            $this->caseless = $this->multiline = $this->ungreedy = $this->dotAll = false;
        }

        $this->dotAll = ($this->dotAll || str_contains($on, 's')) && !str_contains($off, 's');
        $this->ungreedy = ($this->ungreedy || str_contains($on, 'U')) && !str_contains($off, 'U');
        $this->caseless = ($this->caseless || str_contains($on, 'i')) && !str_contains($off, 'i');
        $this->multiline = ($this->multiline || str_contains($on, 'm')) && !str_contains($off, 'm');
    }

    /**
     * @param Finding::* $severity
     */
    private function report(string $rule, string $severity, string $message, string $part, string|null $fix = null): void
    {
        $this->findings[] = new Finding($rule, $severity, $message, str_replace("\0", '\\0', $part), $fix);
    }
}
