<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use ArgumentCountError;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use TypeError;

use function count;
use function implode;
use function in_array;

/**
 * The patterns this library is given in the code: new RegularExpression('…', '…'),
 * RegularExpression::fromPattern('…'), literal('…'), ->withModifiers('…').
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
