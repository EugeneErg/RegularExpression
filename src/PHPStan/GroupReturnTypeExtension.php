<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Capture;
use EugeneErg\RegularExpression\Integration\Groups;
use EugeneErg\RegularExpression\MatchResult;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

use function count;
use function in_array;
use function is_int;
use function is_string;

/**
 * group(), capture() and has() of a match of a known pattern: never null for a group that takes part
 * in every match, always null for one the pattern does not have.
 *
 * @internal
 */
final class GroupReturnTypeExtension implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return MatchResult::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['group', 'capture', 'has'], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): Type|null
    {
        $type = $scope->getType($methodCall->var);
        $arg = $methodCall->getArgs()[0] ?? null;

        if (!$type instanceof MatchResultType || $arg === null) {
            return null;
        }

        $values = $scope->getType($arg->value)->getConstantScalarValues();

        if (count($values) !== 1 || !is_int($values[0]) && !is_string($values[0])) {
            return null;
        }

        $groups = Groups::of($type->source);
        $sure = $groups[$values[0]] ?? null;
        $value = $methodReflection->getName() === 'capture' ? new ObjectType(Capture::class) : new StringType();

        return match (true) {
            $methodReflection->getName() === 'has' => $sure === null ? new ConstantBooleanType(false) : ($sure ? new ConstantBooleanType(true) : null),
            $sure === null => new NullType(),
            $sure => $value,
            default => TypeCombinator::addNull($value),
        };
    }
}
