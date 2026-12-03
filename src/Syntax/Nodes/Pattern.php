<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * A whole pattern: its start options and its branches.
 */
final readonly class Pattern implements SyntaxNode
{
    /**
     * @var list<StartOption>
     */
    public array $options;

    /**
     * @param array<int, string|null> $groups the capturing groups: number => name or null
     */
    public function __construct(public Alternation $body, public array $groups = [], StartOption ...$options)
    {
        $this->options = array_values($options);
    }

    public function __toString(): string
    {
        return implode('', array_map(strval(...), $this->options)) . $this->body;
    }

    public function getMinLength(): int
    {
        return $this->body->getMinLength();
    }

    public function getMaxLength(): int|null
    {
        return $this->body->getMaxLength();
    }
}
