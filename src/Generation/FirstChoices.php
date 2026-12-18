<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use Random\Engine;

/**
 * An engine that always gives zero: a Randomizer on it takes the lowest number of every range, so the
 * generator takes the first branch, the fewest repeats, the shortest length.
 *
 * @internal
 */
final class FirstChoices implements Engine
{
    public function generate(): string
    {
        return "\0\0\0\0\0\0\0\0";
    }
}
