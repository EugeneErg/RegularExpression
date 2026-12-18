<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

use EugeneErg\RegularExpression\RegularExpression;

/**
 * What the passes know of the pattern being optimized, the same for all its nodes.
 */
final readonly class Scope
{
    /**
     * @param bool $calls whether it calls groups or defines some for calls: a part may then run elsewhere
     */
    public function __construct(public RegularExpression $regex, public bool $utf, public bool $calls)
    {
    }
}
