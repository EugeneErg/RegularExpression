<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * [abc], [^a-z\d].
 */
final readonly class CharacterClass implements SyntaxNode
{
    /**
     * @var list<ClassItem>
     */
    public array $items;

    public function __construct(public bool $negative, ClassItem ...$items)
    {
        $this->items = array_values($items);
    }

    public function __toString(): string
    {
        return '[' . ($this->negative ? '^' : '')
            . implode('', array_map(static fn (ClassItem $item): string => $item->toClassString(), $this->items))
            . ']';
    }

    public function getMinLength(): int
    {
        return 1;
    }

    public function getMaxLength(): int
    {
        return 1;
    }
}
