<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use Stringable;

/**
 * A part of a pattern. Written back with __toString(), in a canonical form that means the same
 * in every mode (spaces and # are escaped, so (?x) does not change it).
 */
interface SyntaxNode extends Stringable
{
    /**
     * The fewest characters the part can match.
     *
     * @return int<0, max>
     */
    public function getMinLength(): int;

    /**
     * The most characters the part can match, null if there is no limit or it is not known
     * (backreferences, recursion).
     *
     * @return int<0, max>|null
     */
    public function getMaxLength(): int|null;
}
