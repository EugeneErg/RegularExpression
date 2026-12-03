<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * A backtracking control verb: (*FAIL), (*COMMIT), (*MARK:name), (*:name), (*ACCEPT).
 * The lengths ignore what (*ACCEPT) does to a match.
 */
final readonly class Verb implements SyntaxNode
{
    public function __construct(public string $name, public string|null $argument = null)
    {
    }

    public function __toString(): string
    {
        return '(*' . $this->name . ($this->argument === null ? '' : ':' . $this->argument) . ')';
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
