<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * (?i), (?x-s), (?^m): options for the rest of the group.
 */
final readonly class OptionSetting implements SyntaxNode
{
    public function __construct(public string $on, public string $off = '', public bool $reset = false)
    {
    }

    public function __toString(): string
    {
        return '(?' . self::flags($this->on, $this->off, $this->reset) . ')';
    }

    public static function flags(string $on, string $off, bool $reset): string
    {
        return ($reset ? '^' : '') . $on . ($off === '' ? '' : '-' . $off);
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
