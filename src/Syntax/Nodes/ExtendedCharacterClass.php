<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * A Perl extended class, PCRE2 10.45: (?[ [a-z] - [aeiou] ]). Kept as written.
 */
final readonly class ExtendedCharacterClass implements SyntaxNode
{
    /**
     * @param string $body what stands between (?[ and ])
     */
    public function __construct(public string $body)
    {
    }

    public function __toString(): string
    {
        return '(?[' . $this->body . '])';
    }

    public function getMinLength(): int
    {
        return 1;
    }

    public function getMaxLength(): int
    {
        return 1;
    }
}
