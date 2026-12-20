<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use ArgumentCountError;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use TypeError;

use function array_map;
use function array_slice;
use function count;
use function implode;
use function in_array;
use function is_array;
use function serialize;

/**
 * The patterns this library is given in the code: new RegularExpression('…', '…'),
 * RegularExpression::fromPattern('…'), literal('…'), template('…', […]), ->withModifiers('…'),
 * ->prefixed('…').
 *
 * @internal
 */
final class LibraryPatterns
{
    /**
     * @var array<string, RegularExpression|RegularExpressionException> patterns read, by how they were made
     */
    private static array $made = [];

    /**
     * The pattern an expression makes, or the error making it gives; null when it is not made of constants.
     */
    public static function of(Expr $expr, Values $values): RegularExpression|RegularExpressionException|null
    {
        // RegularExpression::fromPattern(...): a callable, not a pattern
        if ($expr instanceof CallLike && $expr->isFirstClassCallable()) {
            return null;
        }

        $class = RegularExpression::class;

        if ($expr instanceof New_ && $expr->class instanceof Name && $values->resolve($expr->class) === $class) {
            return self::make('new', self::constants($expr->getArgs(), $values, 1));
        }

        $method = $expr instanceof StaticCall || $expr instanceof MethodCall ? $expr->name : null;

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $method instanceof Identifier
            && $values->resolve($expr->class) === $class && in_array($method->toLowerString(), ['frompattern', 'literal'], true)) {
            return self::make($method->toLowerString(), self::constants($expr->getArgs(), $values, 1));
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $method instanceof Identifier
            && $values->resolve($expr->class) === $class && $method->toLowerString() === 'template') {
            return self::template($expr->getArgs(), $values);
        }

        if ($expr instanceof MethodCall && $method instanceof Identifier && $method->toLowerString() === 'prefixed') {
            $made = self::known($expr->var, $values);
            $prefix = self::constants($expr->getArgs(), $values, 1);

            return $made === null || $prefix === null ? null : self::made('prefixed', [$made, ...$prefix], static fn (): RegularExpression => $made->prefixed($prefix[0]));
        }

        if ($expr instanceof MethodCall && $method instanceof Identifier && $method->toLowerString() === 'withmodifiers') {
            $made = $values->pattern($expr->var) === null ? self::of($expr->var, $values) : null;
            $source = $values->pattern($expr->var) ?? ($made instanceof RegularExpression ? (string) $made : null);
            $modifiers = self::constants($expr->getArgs(), $values, 1);

            if ($source !== null && $modifiers !== null) {
                return self::make('with', [$source, ...$modifiers]);
            }
        }

        return null;
    }

    /**
     * @param list<string>|null $arguments
     */
    public static function make(string $how, array|null $arguments): RegularExpression|RegularExpressionException|null
    {
        if ($arguments === null) {
            return null;
        }

        $key = $how . "\x00" . implode("\x00", $arguments);

        if (!isset(self::$made[$key])) {
            try {
                self::$made[$key] = match ($how) {
                    'new' => new RegularExpression(...$arguments),
                    'frompattern' => RegularExpression::fromPattern($arguments[0]),
                    'literal' => RegularExpression::literal(...$arguments),
                    default => RegularExpression::fromPattern($arguments[0])->withModifiers($arguments[1] ?? ''),
                };
            } catch (RegularExpressionException $exception) {
                self::$made[$key] = $exception;
            } catch (ArgumentCountError|TypeError) {
                return null;
            }
        }

        return self::$made[$key];
    }

    /**
     * The pattern an expression is known to be: of its type, or made of constants.
     */
    private static function known(Expr $expr, Values $values): RegularExpression|null
    {
        $source = $values->pattern($expr);

        if ($source !== null) {
            try {
                return RegularExpression::fromPattern($source);
            } catch (RegularExpressionException) {
                return null;
            }
        }

        $made = self::of($expr, $values);

        return $made instanceof RegularExpression ? $made : null;
    }

    /**
     * template('…', ['name' => …], '…', '…'): known when the pattern, the modifiers and every value
     * are — text, a list of it, a known RegularExpression — and the values are written as an array.
     *
     * @param array<Arg> $args
     */
    private static function template(array $args, Values $values): RegularExpression|RegularExpressionException|null
    {
        if (count($args) < 2 || !$args[1]->value instanceof Array_ || $args[1]->unpack || $args[1]->name !== null) {
            return null;
        }

        $rest = self::constants([$args[0], ...array_slice($args, 2)], $values, 1);
        $given = self::values($args[1]->value, $values);

        if ($rest === null || $given === null) {
            return null;
        }

        return self::made('template', [...$rest, ...$given], static fn (): RegularExpression => RegularExpression::template($rest[0], $given, ...array_slice($rest, 1)));
    }

    /**
     * The values of an array written in the code, by name: text, a known pattern, or a list of them.
     *
     * @return array<string, list<RegularExpression|string>|RegularExpression|string>|null
     */
    private static function values(Array_ $array, Values $values): array|null
    {
        $found = [];

        foreach ($array->items as $item) {
            $keys = $item->key === null || $item->unpack || $item->byRef ? [] : $values->strings($item->key);
            $value = $item->value instanceof Array_ ? self::items($item->value, $values) : self::value($item->value, $values);

            if (count($keys) !== 1 || $value === null) {
                return null;
            }

            $found[$keys[0]] = $value;
        }

        return $found;
    }

    /**
     * The items of a list written in the code: text or known patterns.
     *
     * @return list<RegularExpression|string>|null
     */
    private static function items(Array_ $array, Values $values): array|null
    {
        $found = [];

        foreach ($array->items as $item) {
            $value = $item->unpack || $item->byRef ? null : self::value($item->value, $values);

            if ($value === null) {
                return null;
            }

            $found[] = $value;
        }

        return $found;
    }

    private static function value(Expr $expr, Values $values): RegularExpression|string|null
    {
        $strings = $values->strings($expr);

        if (count($strings) === 1) {
            return $strings[0];
        }

        return self::known($expr, $values);
    }

    /**
     * What making gives, read once for the same arguments.
     *
     * @param array<int|string, array<int|string, RegularExpression|string>|RegularExpression|string> $arguments
     * @param callable(): RegularExpression $make
     */
    private static function made(string $how, array $arguments, callable $make): RegularExpression|RegularExpressionException|null
    {
        $key = $how . "\x00" . serialize(array_map(static fn (array|RegularExpression|string $argument): array|string => is_array($argument)
            ? array_map(strval(...), $argument)
            : (string) $argument, $arguments));

        if (!isset(self::$made[$key])) {
            try {
                self::$made[$key] = $make();
            } catch (RegularExpressionException $exception) {
                self::$made[$key] = $exception;
            } catch (ArgumentCountError|TypeError) {
                return null;
            }
        }

        return self::$made[$key];
    }

    /**
     * The values of the arguments if each is one constant string, else null.
     *
     * @param array<Arg> $args
     *
     * @return list<string>|null
     */
    private static function constants(array $args, Values $values, int $required): array|null
    {
        $found = [];

        foreach ($args as $arg) {
            $strings = $arg->unpack || $arg->name !== null ? [] : $values->strings($arg->value);

            if (count($strings) !== 1) {
                return null;
            }

            $found[] = $strings[0];
        }

        return count($found) >= $required ? $found : null;
    }
}
