<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use function is_int;

/**
 * A call of a group's pattern: (?R) for the whole pattern, (?1), (?&name).
 * Relative calls are resolved to numbers. Its length is not worked out: 0 to unlimited.
 */
final readonly class Subroutine implements SyntaxNode
{
    /**
     * @param int|string $group 0 for the whole pattern, a number or a name
     */
    public function __construct(public int|string $group)
    {
    }

    public function __toString(): string
    {
        return match (true) {
            $this->group === 0 => '(?R)',
            is_int($this->group) => '(?' . $this->group . ')',
            default => '(?&' . $this->group . ')',
        };
    }

    public function getMinLength(): int
    {
        return 0;
    }

    public function getMaxLength(): int|null
    {
        return null;
    }
}
