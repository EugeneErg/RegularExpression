<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use PhpParser\Node\Expr;

/**
 * Where a value kept under a name is written: the expression, and what its own names mean there.
 *
 * @internal
 */
final readonly class SourcePlace
{
    /**
     * the value assigned.
     */
    public const VALUE = 'value';

    /**
     * a value of the array foreach walks.
     */
    public const EACH = 'each';

    /**
     * a key of it.
     */
    public const EACH_KEY = 'eachKey';

    /**
     * @param self::* $how how the value is taken from the expression
     * @param SourceScope|null $scope the scope the expression is in; null: it has no variables
     * @param string|null $class the class it is in, when not the one around
     */
    public function __construct(
        public Expr $value,
        public string $how = self::VALUE,
        public SourceScope|null $scope = null,
        public string|null $class = null,
    ) {
    }
}
