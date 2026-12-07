<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;

/**
 * What a static analyser knows of the values in the code: the one thing PHPStan and Psalm each
 * answer their own way, so that the patterns are found and checked by the same code for both.
 *
 * @internal
 */
interface Values
{
    /**
     * The strings the expression can be, when it is known to be one of a few constants; [] otherwise.
     *
     * @return list<string>
     */
    public function strings(Expr $expr): array;

    /**
     * The arrays of constant strings the expression can be, as key => value.
     *
     * @return list<array<int|string, string>>
     */
    public function arrays(Expr $expr): array;

    /**
     * The classes of the objects the expression can be.
     *
     * @return list<string>
     */
    public function classes(Expr $expr): array;

    /**
     * The full name of a class as the code names it.
     */
    public function resolve(Name $name): string;

    /**
     * The pattern of a RegularExpression the expression is, as /…/modifiers, when known.
     */
    public function pattern(Expr $expr): string|null;
}
