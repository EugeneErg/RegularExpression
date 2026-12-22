<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Syntax\Lengths;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function in_array;
use function min;
use function spl_object_id;

/**
 * What a walk needs to know of the parts of one tree, worked out once. Kept by the ids of the nodes: a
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

    public function __construct(public readonly Lengths $lengths)
    {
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
