<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use Stringable;

/**
 * The text a group matched and where it starts in the subject, in bytes.
 */
final readonly class Capture implements Stringable
{
    public function __construct(public string $text, public int $offset)
    {
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
