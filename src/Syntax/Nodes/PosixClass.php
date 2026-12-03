<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * [:alpha:] inside a class, or with $negative [:^alpha:].
 */
final readonly class PosixClass implements ClassItem
{
    public function __construct(public string $name, public bool $negative = false)
    {
    }

    public function toClassString(): string
    {
        return '[:' . ($this->negative ? '^' : '') . $this->name . ':]';
    }
}
