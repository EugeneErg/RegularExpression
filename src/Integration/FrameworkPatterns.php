<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

use function count;
use function explode;
use function in_array;
use function is_string;
use function preg_match;
use function sprintf;
use function strtolower;

/**
 * The patterns frameworks keep in strings, where PHPStan sees no pattern: Laravel's route
 * where() and pattern(), its regex: and not_regex: validation rules; Symfony's Regex constraint and
 * route requirements; eugene-erg/assert's regex() rule and Regex attribute. The frameworks need not be
 * installed: classes are known by their names.
 *
 * @internal
 */
final class FrameworkPatterns
{
    private const LARAVEL_ROUTES = ['Illuminate\\Routing\\Route', 'Illuminate\\Routing\\RouteRegistrar', 'Illuminate\\Routing\\Router'];

    private const LARAVEL_FACADE = 'Illuminate\\Support\\Facades\\Route';

    private const SYMFONY_REGEX = 'Symfony\\Component\\Validator\\Constraints\\Regex';

    private const ASSERT = 'EugeneErg\\Assert\\Assert';

    private const ASSERT_CHAIN = 'EugeneErg\\Assert\\Chain';

    private const ASSERT_REGEX = 'EugeneErg\\Assert\\Attributes\\Regex';

    private const SYMFONY_ROUTES = ['Symfony\\Component\\Routing\\Attribute\\Route', 'Symfony\\Component\\Routing\\Annotation\\Route', 'Symfony\\Component\\Routing\\Route'];

    /**
     * @return list<FrameworkPattern>
     */
    public static function of(Node $node, Values $values): array
    {
        // $route->where(...): a callable, with no pattern yet
        if ($node instanceof CallLike && $node->isFirstClassCallable()) {
            return [];
        }

        return match (true) {
            $node instanceof MethodCall => [...self::laravelRoute($node, $values), ...self::assertChain($node, $values)],
            $node instanceof StaticCall => [...self::laravelFacade($node, $values), ...self::assert($node, $values)],
            $node instanceof Array_ => self::laravelRules($node, $values),
            $node instanceof New_ && $node->class instanceof Name => self::symfony($values->resolve($node->class), $node->getArgs(), $values),
            $node instanceof Attribute => self::symfony($values->resolve($node->name), $node->args, $values),
            default => [],
        };
    }

    /**
     * $route->where('id', '[0-9]+'), ->where(['id' => '[0-9]+']).
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelRoute(MethodCall $call, Values $values): array
    {
        $method = $call->name;

        if (!$method instanceof Identifier || !in_array($method->toLowerString(), ['where', 'pattern', 'patterns'], true)) {
            return [];
        }

        $classes = $values->classes($call->var);

        foreach ($classes as $class) {
            if (in_array($class, self::LARAVEL_ROUTES, true)) {
                return self::requirements($call->getArgs(), $values, sprintf('Laravel route %s()', $method->toString()));
            }
        }

        return [];
    }

    /**
     * Route::pattern('id', '[0-9]+'), Route::patterns([…]).
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelFacade(StaticCall $call, Values $values): array
    {
        $method = $call->name;

        if (!$call->class instanceof Name || !$method instanceof Identifier || $values->resolve($call->class) !== self::LARAVEL_FACADE
            || !in_array($method->toLowerString(), ['pattern', 'patterns'], true)) {
            return [];
        }

        return self::requirements($call->getArgs(), $values, sprintf('Laravel Route::%s()', $method->toString()));
    }

    /**
     * ['code' => 'required|regex:/^\d+$/'], ['code' => ['required', 'not_regex:/x/']].
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelRules(Array_ $array, Values $values): array
    {
        $found = [];

        foreach ($array->items as $item) {
            // the rules of a field as a string are split at every |; an item of a list is one rule
            $piped = $item->key !== null && $values->strings($item->key) !== [];

            foreach ($values->strings($item->value) as $value) {
                $rules = $piped ? explode('|', $value) : [$value];

                foreach ($rules as $index => $rule) {
                    if (preg_match('{^((?:not_?)?regex):(.*)$}is', $rule, $match) !== 1) {
                        continue;
                    }

                    // '…|regex:/a|b/': Laravel cut the pattern at the |
                    $cut = $index < count($rules) - 1;
                    $found[] = new FrameworkPattern(
                        sprintf('Laravel validation rule %s', strtolower($match[1])),
                        $match[2],
                        false,
                        $cut ? 'Laravel splits the rules of a field at every |; if the pattern has one, write the rules as an array' : null,
                        $item->getStartLine(),
                    );
                }
            }
        }

        return $found;
    }

    /**
     * Assert::regex($subject, '/…/').
     *
     * @return list<FrameworkPattern>
     */
    private static function assert(StaticCall $call, Values $values): array
    {
        $method = $call->name;

        if (!$call->class instanceof Name || !$method instanceof Identifier || $method->toLowerString() !== 'regex'
            || $values->resolve($call->class) !== self::ASSERT) {
            return [];
        }

        return self::pattern($call->getArgs(), 1, $values, 'Assert regex rule');
    }

    /**
     * Assert::that($x)->regex('/…/'), Assert::key('a')->regex('/…/').
     *
     * @return list<FrameworkPattern>
     */
    private static function assertChain(MethodCall $call, Values $values): array
    {
        $method = $call->name;

        if (!$method instanceof Identifier || $method->toLowerString() !== 'regex'
            || !in_array(self::ASSERT_CHAIN, $values->classes($call->var), true)) {
            return [];
        }

        return self::pattern($call->getArgs(), 0, $values, 'Assert regex rule');
    }

    /**
     * The pattern argument, when it is one constant string; a reference to another field or an
     * expression is known only when the data are checked.
     *
     * @param array<Arg> $args
     *
     * @return list<FrameworkPattern>
     */
    private static function pattern(array $args, int $position, Values $values, string $where): array
    {
        $pattern = self::argument($args, $position, 'pattern');
        $strings = $pattern === null ? [] : $values->strings($pattern);

        return count($strings) === 1 ? [new FrameworkPattern($where, $strings[0], false)] : [];
    }

    /**
     * new Assert\Regex('/…/'), #[Assert\Regex(pattern: '/…/')], #[Route('/{id}', requirements: ['id' => '\d+'])].
     *
     * @param array<Arg> $args
     *
     * @return list<FrameworkPattern>
     */
    private static function symfony(string $class, array $args, Values $values): array
    {
        if ($class === self::SYMFONY_REGEX) {
            return self::pattern($args, 0, $values, 'Symfony Regex constraint');
        }

        if ($class === self::ASSERT_REGEX) {
            return self::pattern($args, 0, $values, 'Assert Regex attribute');
        }

        if (in_array($class, self::SYMFONY_ROUTES, true)) {
            // the requirements are the third argument of the attribute and of the Route class alike
            $requirements = self::argument($args, 2, 'requirements');

            // _custom_access and the like are not of the path: options kept beside the requirements, as Drupal does
            return $requirements === null ? [] : array_values(array_filter(
                self::named($requirements, $values, 'Symfony route requirement'),
                static fn (FrameworkPattern $pattern): bool => preg_match('{\\{_(?!locale\\}|format\\})}', $pattern->where) !== 1,
            ));
        }

        return [];
    }

    /**
     * where('id', '…') or where(['id' => '…']).
     *
     * @param array<Arg> $args
     *
     * @return list<FrameworkPattern>
     */
    private static function requirements(array $args, Values $values, string $where): array
    {
        $first = $args[0]->value ?? null;
        $second = $args[1]->value ?? null;

        if ($first === null) {
            return [];
        }

        if ($second === null) {
            return self::named($first, $values, $where);
        }

        $names = $values->strings($first);
        $patterns = $values->strings($second);

        if (count($names) !== 1 || count($patterns) !== 1) {
            return [];
        }

        return [new FrameworkPattern(sprintf('%s for {%s}', $where, $names[0]), $patterns[0], true)];
    }

    /**
     * ['id' => '\d+', …].
     *
     * @return list<FrameworkPattern>
     */
    private static function named(Expr $expr, Values $values, string $where): array
    {
        $found = [];

        foreach ($values->arrays($expr) as $array) {
            foreach ($array as $name => $pattern) {
                if (is_string($name)) {
                    $found[] = new FrameworkPattern(sprintf('%s for {%s}', $where, $name), $pattern, true);
                }
            }
        }

        return $found;
    }

    /**
     * @param array<Arg> $args
     */
    private static function argument(array $args, int $position, string $name): Expr|null
    {
        foreach ($args as $index => $arg) {
            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }
}
