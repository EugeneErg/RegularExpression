<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * Parts one after another: one branch of an alternation.
 */
final readonly class Sequence implements SyntaxNode
{
    /**
     * @var list<SyntaxNode>
     */
    public array $items;

    public function __construct(SyntaxNode ...$items)
    {
        $this->items = array_values($items);
    }

    public function __toString(): string
    {
        return implode('', array_map(strval(...), $this->items));
    }

    public function getMinLength(): int
    {
        $result = 0;

        foreach ($this->items as $item) {
            $result += $item->getMinLength();
        }

        return $result;
    }

    public function getMaxLength(): int|null
    {
        $result = 0;

        foreach ($this->items as $item) {
            $length = $item->getMaxLength();

            if ($length === null) {
                return null;
            }

            $result += $length;
        }

        return $result;
    }
}
