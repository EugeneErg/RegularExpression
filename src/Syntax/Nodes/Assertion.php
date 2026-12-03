<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * Something that matches no character: ^ $ \A \z \Z \G \b \B \K, [[:<:]] and [[:>:]].
 */
final readonly class Assertion implements SyntaxNode
{
    public function __construct(public string $text)
    {
    }

    public function __toString(): string
    {
        return $this->text;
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
