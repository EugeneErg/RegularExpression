<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * a|b|c: the branches of a pattern or a group.
 */
final readonly class Alternation implements SyntaxNode
{
    /**
     * @var non-empty-list<Sequence>
     */
    public array $branches;

    public function __construct(Sequence $first, Sequence ...$others)
    {
        $this->branches = [$first, ...array_values($others)];
    }

    public function __toString(): string
    {
        return implode('|', array_map(strval(...), $this->branches));
    }

    public function getMinLength(): int
    {
        return min(array_map(static fn (Sequence $branch): int => $branch->getMinLength(), $this->branches));
    }

    public function getMaxLength(): int|null
    {
        $result = 0;

        foreach ($this->branches as $branch) {
            $length = $branch->getMaxLength();

            if ($length === null) {
                return null;
            }

            $result = max($result, $length);
        }

        return $result;
    }
}
