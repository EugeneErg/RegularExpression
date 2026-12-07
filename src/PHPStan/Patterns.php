<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;

/**
 * What PHPStan can know of a pattern written as constant strings: the pattern, made the way the code
 * makes it, and its groups.
 *
 * @internal
 */
final class Patterns
{
    /**
     * The pattern an expression makes — new RegularExpression('…', '…'), RegularExpression::fromPattern('…'),
     * literal('…'), ->withModifiers('…') — or the error making it gives; null when it is not made of constants.
     */
    public static function of(Expr $expr, Scope $scope): RegularExpression|RegularExpressionException|null
    {
        return LibraryPatterns::of($expr, new ScopeValues($scope));
    }
}
