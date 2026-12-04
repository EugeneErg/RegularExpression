<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\IntegerType;
use PHPStan\Type\NullType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function in_array;

/**
 * match() and matchAll() of a known pattern give matches that know their groups.
 *
 * @internal
 */
final class MatchReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return RegularExpression::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['match', 'matchAll'], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): Type|null
    {
        $type = $scope->getType($methodCall->var);

        if (!$type instanceof RegularExpressionType) {
            return null;
        }

        $match = new MatchResultType($type->source);

        return $methodReflection->getName() === 'match'
            ? TypeCombinator::union($match, new NullType())
            : TypeCombinator::intersect(new ArrayType(new IntegerType(), $match), new AccessoryArrayListType());
    }
}
