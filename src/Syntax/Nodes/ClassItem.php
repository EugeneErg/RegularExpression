<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * What a character class may contain.
 */
interface ClassItem
{
    /**
     * The item as it is written inside [ ].
     */
    public function toClassString(): string;
}
