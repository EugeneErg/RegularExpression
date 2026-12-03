<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * a-z inside a class.
 */
final readonly class Range implements ClassItem
{
    public function __construct(public Literal $from, public Literal $to)
    {
    }

    public function toClassString(): string
    {
        return $this->from->toClassString() . '-' . $this->to->toClassString();
    }
}
