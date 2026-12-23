<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\GroupTable;
use EugeneErg\RegularExpression\Syntax\Lengths;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Text\Utf8;

use function count;
use function in_array;
use function min;
use function spl_object_id;
use function strlen;

/**
 * What a walk needs to know of one pattern and its parts, worked out once. Kept by the ids of the nodes: a
 * plan lives no longer than its tree.
 *
 * @internal
 */
final class Plan
{
    /**
     * @var array<int, array<string, non-empty-list<string>>> the characters a part takes, by the flags it is under
     */
    public array $characters = [];

    /**
     * the pattern was found to have strings no longer than the generator makes.
     */
    public bool $checked = false;

    /**
     * @var array<int, array{list<int>, list<int|null>, bool}>
     */
    private array $sequences = [];

    /**
     * @var array<int, bool>
     */
    private array $ends = [];

    /**
     * the capturing groups.
     */
    public readonly GroupTable $groups;

    public readonly Lengths $lengths;

    public readonly Alternation $body;

    public readonly bool $utf;

    /**
     * the modifiers the pattern starts with.
     */
    public readonly Flags $flags;

    /**
     * @var list<string> the characters written in the pattern, whole: é is one even without UTF mode. Changing
     *                   a string with them makes near misses
     */
    public readonly array $alphabet;

    /**
     * the pattern anchored at both ends, with delimiters. Built from the tree, which has no comments that
     * could swallow the closing parenthesis in x mode.
     */
    public readonly string $whole;

    public function __construct(RegularExpression $regex)
    {
        $tree = $regex->syntaxTree();
        $this->body = $tree->body;
        $this->groups = GroupTable::of($tree);
        $this->lengths = new Lengths($tree->body, $this->groups);
        $this->utf = $regex->isUtf();
        $this->flags = Flags::of($regex->modifiers, $this->utf);
        $this->alphabet = array_values(array_unique(Utf8::characters($regex->pattern)));
        $this->whole = "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $regex->modifiers;
    }

    /**
     * Characters, not bytes, in UTF mode.
     *
     * @return int<0, max>
     */
    public function length(string $string): int
    {
        return $this->utf ? Utf8::length($string) : strlen($string);
    }

    /**
     * The fewest and the most characters of the items after each one, and whether the sequence is only parts
     * that follow one another: nothing in it looks around.
     *
     * @return array{list<int>, list<int|null>, bool}
     */
    public function sequence(Sequence $sequence): array
    {
        $id = spl_object_id($sequence);

        if (isset($this->sequences[$id])) {
            return $this->sequences[$id];
        }

        $restMin = [];
        $restMax = [];
        $min = 0;
        $max = 0;
        $plain = true;

        for ($i = count($sequence->items) - 1; $i >= 0; --$i) {
            $item = $sequence->items[$i];
            $restMin[] = $min;
            $restMax[] = $max;
            $min = min(Lengths::IMPOSSIBLE, $min + $this->lengths->min($item));
            $itemMax = $this->lengths->max($item);
            $max = $max === null || $itemMax === null ? null : $max + $itemMax;
            $plain = $plain && !$item instanceof Assertion && !($item instanceof Group && $item->isAssertion());
        }

        return $this->sequences[$id] = [array_reverse($restMin), array_reverse($restMax), $plain];
    }

    /**
     * Whether an end anchor stands in the sequence itself.
     */
    public function hasEnd(Sequence $sequence): bool
    {
        return $this->ends[spl_object_id($sequence)] ??= array_filter(
            $sequence->items,
            static fn (SyntaxNode $item): bool => $item instanceof Assertion && in_array($item->text, ['\\z', '\\Z', '$'], true),
        ) !== [];
    }
}
