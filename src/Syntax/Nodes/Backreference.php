<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use function is_int;

/**
 * The text a group matched: \g{1}, or \k<name>. Relative references are resolved to numbers.
 * Its length is not worked out: 0 to unlimited.
 */
final readonly class Backreference implements SyntaxNode
{
    public function __construct(public int|string $group)
    {
    }

    public function __toString(): string
    {
        return is_int($this->group) ? '\\g{' . $this->group . '}' : '\\k<' . $this->group . '>';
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
