<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * A kind of character: \d \D \h \H \s \S \v \V \w \W \N, the dot, \R (a line break, one or
 * two characters), \X (an extended grapheme cluster) and \C (one code unit: in UTF-8 a part of a
 * character, so it counts as 0 to 1 characters).
 */
final readonly class CharacterType implements ClassItem, SyntaxNode
{
    public const DOT = '.';

    public function __construct(public string $type)
    {
    }

    public function __toString(): string
    {
        return $this->type === self::DOT ? '.' : '\\' . $this->type;
    }

    public function toClassString(): string
    {
        return (string) $this;
    }

    public function getMinLength(): int
    {
        return $this->type === 'C' ? 0 : 1;
    }

    public function getMaxLength(): int|null
    {
        return match ($this->type) {
            'R' => 2,
            'X' => null,
            default => 1,
        };
    }
}
