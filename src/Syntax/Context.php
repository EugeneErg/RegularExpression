<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function str_contains;

/**
 * Where a node stands in the tree, as Walker and Transformer give it: the nodes around it, the
 * sequences it is in, the options in effect and whether it is inside a lookaround or a repeat.
 */
final readonly class Context
{
    /**
     * the options inline settings can change, from the modifiers and (?…) settings: i, m, n, s, x, U and J.
     */
    public const OPTIONS = 'imnsxUJ';

    /**
     * @param list<SyntaxNode> $ancestors the nodes around this one, the root's body first and the parent last
     * @param list<array{Sequence, int}> $positions each sequence this node is in, outermost first, and the index
     *                                              of the item that holds it
     * @param string $options the options in effect at this node: letters of OPTIONS
     * @param bool $inLookaround inside a lookahead, a lookbehind or the condition of a conditional
     * @param bool $repeated inside a repeat that may match more than once
     */
    public function __construct(
        public array $ancestors = [],
        public array $positions = [],
        public string $options = '',
        public bool $inLookaround = false,
        public bool $repeated = false,
    ) {
    }

    public function parent(): SyntaxNode|null
    {
        return $this->ancestors[count($this->ancestors) - 1] ?? null;
    }

    /**
     * Whether an option is in effect here: has('i') after (?i), or inside (?i:…).
     */
    public function has(string $option): bool
    {
        return str_contains($this->options, $option);
    }

    /**
     * The item before this node in the sequence it is an item of; null at the start or for a node
     * that is not an item of a sequence.
     */
    public function previous(): SyntaxNode|null
    {
        return $this->sibling(-1);
    }

    /**
     * The item after this node in the sequence it is an item of.
     */
    public function next(): SyntaxNode|null
    {
        return $this->sibling(1);
    }

    /**
     * Whether nothing can come after this node in a match: it ends every sequence it is in, and none
     * of the nodes around it repeats it, makes it a lookaround or an atomic group, or a condition.
     */
    public function atEnd(): bool
    {
        foreach ($this->positions as [$sequence, $index]) {
            if ($index !== count($sequence->items) - 1) {
                return false;
            }
        }

        foreach ($this->ancestors as $ancestor) {
            if ($ancestor instanceof Quantified && $ancestor->max !== 1
                || $ancestor instanceof Group && $ancestor->kind !== Group::CAPTURING && $ancestor->kind !== Group::NON_CAPTURING
                || $ancestor instanceof Conditional) {
                return false;
            }
        }

        return true;
    }

    private function sibling(int $step): SyntaxNode|null
    {
        $position = $this->positions[count($this->positions) - 1] ?? null;

        if ($position === null || $this->parent() !== $position[0]) {
            return null;
        }

        return $position[0]->items[$position[1] + $step] ?? null;
    }
}
