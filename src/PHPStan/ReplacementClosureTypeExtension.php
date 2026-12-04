<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Type\ClosureType;
use PHPStan\Type\MethodParameterClosureTypeExtension;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;

/**
 * The callback of replace() gets a match that knows its groups.
 *
 * @internal
 */
final class ReplacementClosureTypeExtension implements MethodParameterClosureTypeExtension
{
    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return $methodReflection->getDeclaringClass()->getName() === RegularExpression::class
            && $methodReflection->getName() === 'replace'
            && $parameter->getName() === 'replacement';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, ParameterReflection $parameter, Scope $scope): Type|null
    {
        $type = $scope->getType($methodCall->var);

        if (!$type instanceof RegularExpressionType) {
            return null;
        }

        return new ClosureType(
            [new MatchParameter(new MatchResultType($type->source))],
            new StringType(),
            false,
        );
    }
}
