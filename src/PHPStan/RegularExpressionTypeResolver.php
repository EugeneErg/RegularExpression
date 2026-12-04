<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;

/**
 * new RegularExpression('…'), RegularExpression::fromPattern('…') and the like, of constant strings,
 * are RegularExpressions whose pattern is known.
 *
 * @internal
 */
final class RegularExpressionTypeResolver implements ExpressionTypeResolverExtension
{
    public function getType(Expr $expr, Scope $scope): Type|null
    {
        $regex = Patterns::of($expr, $scope);

        return $regex instanceof RegularExpression ? new RegularExpressionType((string) $regex) : null;
    }
}
