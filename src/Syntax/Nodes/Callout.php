<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * (?C), (?C1), (?C"text").
 */
final readonly class Callout implements SyntaxNode
{
    /**
     * @param string $argument what follows ?C: a number, a delimited string, or nothing
     */
    public function __construct(public string $argument = '')
    {
    }

    public function __toString(): string
    {
        return '(?C' . $this->argument . ')';
    }

    public function getMinLength(): int
    {
        return 0;
    }

    public function getMaxLength(): int
    {
        return 0;
    }
}
