<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Values;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

use function count;

/**
 * What PHPStan knows of the values in the code.
 *
 * @internal
 */
final readonly class ScopeValues implements Values
{
    public function __construct(private Scope $scope)
    {
    }

    public function strings(Expr $expr): array
    {
        $strings = [];

        foreach ($this->scope->getType($expr)->getConstantStrings() as $string) {
            $strings[] = $string->getValue();
        }

        return $strings;
    }

    public function arrays(Expr $expr): array
    {
        $arrays = [];

        foreach ($this->scope->getType($expr)->getConstantArrays() as $array) {
            $values = [];

            foreach ($array->getKeyTypes() as $index => $key) {
                $strings = $array->getValueTypes()[$index]->getConstantStrings();

                if (count($strings) === 1) {
                    $values[$key->getValue()] = $strings[0]->getValue();
                }
            }

            $arrays[] = $values;
        }

        return $arrays;
    }

    public function classes(Expr $expr): array
    {
        return $this->scope->getType($expr)->getObjectClassNames();
    }

    public function resolve(Name $name): string
    {
        return $this->scope->resolveName($name);
    }

    public function pattern(Expr $expr): string|null
    {
        $type = $this->scope->getType($expr);

        return $type instanceof RegularExpressionType ? $type->source : null;
    }
}
