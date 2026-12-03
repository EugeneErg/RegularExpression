<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * \p{L}, or with $negative \P{L}.
 */
final readonly class UnicodeProperty implements ClassItem, SyntaxNode
{
    public function __construct(public string $name, public bool $negative = false)
    {
    }

    public function __toString(): string
    {
        return '\\' . ($this->negative ? 'P' : 'p') . '{' . $this->name . '}';
    }

    public function toClassString(): string
    {
        return (string) $this;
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
