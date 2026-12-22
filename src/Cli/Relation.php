<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\RegularExpression;

/**
 * How two patterns that do not match the same relate, in words.
 *
 * @internal
 */
final class Relation
{
    /**
     * @return string|null null: nothing more is proven
     */
    public static function of(Comparer $comparer, RegularExpression $first, RegularExpression $second): string|null
    {
        $wider = $comparer->includes($first, $second)->holds;
        $narrower = $comparer->includes($second, $first)->holds;

        return match (true) {
            $wider === true && $narrower === true => 'both find a match in the same strings, but not the same match',
            $wider === true => 'the first finds a match wherever the second does, and in more strings',
            $narrower === true => 'the second finds a match wherever the first does, and in more strings',
            $comparer->disjoint($first, $second)->holds === true => 'no string has a match of both',
            default => null,
        };
    }
}
