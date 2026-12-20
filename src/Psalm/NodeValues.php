<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use EugeneErg\RegularExpression\Integration\Values;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use Psalm\NodeTypeProvider;
use Psalm\StatementsSource;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_values;
use function count;
use function is_string;

/**
 * What Psalm knows of the values in the code; literals Psalm left without a type, as in the
 * arguments of attributes, are read as they are written.
 *
 * @internal
 */
final class NodeValues implements Values
{
    private NodeTypeProvider $types;

    public function __construct(private StatementsSource $source)
    {
        $this->types = $source->getNodeTypeProvider();
    }

    /**
     * @return list<string>|null the strings, if the type is only literal strings
     */
    private static function literals(Union $type): array|null
    {
        $strings = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString) {
                return null;
            }

            $strings[] = $atomic->value;
        }

        return $strings;
    }

    public function strings(Expr $expr): array
    {
        $type = $this->types->getType($expr);

        if ($type === null) {
            return $expr instanceof String_ ? [$expr->value] : [];
        }

        return self::literals($type) ?? [];
    }

    public function arrays(Expr $expr): array
    {
        $type = $this->types->getType($expr);

        if ($type === null) {
            return $expr instanceof Array_ ? [$this->written($expr)] : [];
        }

        $arrays = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TKeyedArray) {
                continue;
            }

            $values = [];

            foreach ($atomic->properties as $key => $value) {
                $strings = self::literals($value);

                if ($strings !== null && count($strings) === 1) {
                    $values[$key] = $strings[0];
                }
            }

            $arrays[] = $values;
        }

        return $arrays;
    }

    public function classes(Expr $expr): array
    {
        $classes = [];

        foreach ($this->types->getType($expr)?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TNamedObject) {
                $classes[] = $atomic->value;
            }
        }

        return $classes;
    }

    public function resolve(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        // the names of attributes are left unresolved
        return match (true) {
            is_string($resolved) => $resolved,
            $name instanceof FullyQualified => $name->toString(),
            default => Type::getFQCLNFromString($name->toString(), $this->source->getAliases()),
        };
    }

    public function pattern(Expr $expr): string|null
    {
        $atomics = $this->types->getType($expr)?->getAtomicTypes() ?? [];
        $atomic = count($atomics) === 1 ? array_values($atomics)[0] : null;

        if (!$atomic instanceof TGenericObject || $atomic->value !== RegularExpression::class) {
            return null;
        }

        $parameter = $atomic->type_params[0]->getAtomicTypes();
        $literal = count($parameter) === 1 ? array_values($parameter)[0] : null;

        return $literal instanceof TLiteralString ? $literal->value : null;
    }

    /**
     * @return array<int|string, string>
     */
    private function written(Array_ $array): array
    {
        $values = [];

        foreach ($array->items as $index => $item) {
            $strings = $this->strings($item->value);
            $key = $item->key === null ? $index : $this->strings($item->key)[0] ?? null;

            if ($key !== null && count($strings) === 1) {
                $values[$key] = $strings[0];
            }
        }

        return $values;
    }
}
