<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Integration\Values;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;

use function array_merge;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function strtolower;

/**
 * What the code alone tells of its values, without a static analyser: string literals, their
 * concatenations, class constants of the files read, arrays of these, the classes of new objects
 * and of Laravel's fluent routes.
 *
 * @internal
 */
final class SourceValues implements Values
{
    private const LARAVEL_FACADE = 'Illuminate\\Support\\Facades\\Route';

    private const LARAVEL_ROUTE = 'Illuminate\\Routing\\Route';

    private const ROUTE_MAKERS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match', 'redirect', 'permanentredirect', 'view', 'fallback'];

    /**
     * the class the code being read is in, for self:: and static::
     */
    public string|null $class = null;

    /**
     * @param array<string, string> $constants string constants of classes, by Class::NAME
     */
    public function __construct(private readonly array $constants)
    {
    }

    public function strings(Expr $expr): array
    {
        $found = match (true) {
            $expr instanceof String_ => [$expr->value],
            $expr instanceof Concat => $this->concatenations($expr),
            $expr instanceof ClassConstFetch => $this->constant($expr),
            $expr instanceof Ternary && $expr->if !== null => $this->either($this->strings($expr->if), $this->strings($expr->else)),
            default => [],
        };

        return array_values(array_unique($found));
    }

    public function arrays(Expr $expr): array
    {
        if (!$expr instanceof Array_) {
            return [];
        }

        $array = [];

        foreach ($expr->items as $item) {
            if ($item->unpack || $item->byRef) {
                return [];
            }

            $values = $this->strings($item->value);

            if (count($values) !== 1) {
                return [];
            }

            if ($item->key === null) {
                $array[] = $values[0];
            } elseif ($item->key instanceof Int_) {
                $array[$item->key->value] = $values[0];
            } else {
                $keys = $this->strings($item->key);

                if (count($keys) !== 1) {
                    return [];
                }

                $array[$keys[0]] = $values[0];
            }
        }

        return [$array];
    }

    public function classes(Expr $expr): array
    {
        if ($expr instanceof New_ && $expr->class instanceof Name) {
            return [$this->resolve($expr->class)];
        }

        // Route::get(…)->name(…)->where(…): the facade makes a route, and a route's fluent methods return it
        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier
            && $this->resolve($expr->class) === self::LARAVEL_FACADE && in_array($expr->name->toLowerString(), self::ROUTE_MAKERS, true)) {
            return [self::LARAVEL_ROUTE];
        }

        if ($expr instanceof MethodCall && in_array(self::LARAVEL_ROUTE, $this->classes($expr->var), true)) {
            return [self::LARAVEL_ROUTE];
        }

        return [];
    }

    public function resolve(Name $name): string
    {
        $lower = $name->toLowerString();

        return in_array($lower, ['self', 'static'], true) && $this->class !== null ? $this->class : $name->toString();
    }

    public function pattern(Expr $expr): string|null
    {
        return null;
    }

    /**
     * @return list<string>
     */
    private function concatenations(Concat $concat): array
    {
        $found = [];
        $rights = $this->strings($concat->right);

        foreach ($this->strings($concat->left) as $left) {
            foreach ($rights as $right) {
                $found[] = $left . $right;
            }
        }

        // a few constants each side at most: a pattern built in a loop is not read
        return count($found) <= 16 ? $found : [];
    }

    /**
     * @return list<string>
     */
    private function constant(ClassConstFetch $fetch): array
    {
        if (!$fetch->class instanceof Name || !$fetch->name instanceof Identifier) {
            return [];
        }

        $key = strtolower($this->resolve($fetch->class)) . '::' . $fetch->name->toString();

        return isset($this->constants[$key]) ? [$this->constants[$key]] : [];
    }

    /**
     * @param list<string> $one
     * @param list<string> $other
     *
     * @return list<string>
     */
    private function either(array $one, array $other): array
    {
        return $one === [] || $other === [] ? [] : array_merge($one, $other);
    }
}
