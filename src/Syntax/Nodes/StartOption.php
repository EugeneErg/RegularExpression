<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * An option at the very start of a pattern: (*UTF), (*CRLF), (*LIMIT_MATCH=100).
 */
final readonly class StartOption
{
    public function __construct(public string $name)
    {
    }

    public function __toString(): string
    {
        return '(*' . $this->name . ')';
    }
}
