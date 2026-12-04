<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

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
 * route requirements. The frameworks need not be installed: classes are known by their names.
 *
 * @internal
 */
final class FrameworkPatterns
{
    private const LARAVEL_ROUTES = ['Illuminate\\Routing\\Route', 'Illuminate\\Routing\\RouteRegistrar', 'Illuminate\\Routing\\Router'];

    private const LARAVEL_FACADE = 'Illuminate\\Support\\Facades\\Route';

    private const SYMFONY_REGEX = 'Symfony\\Component\\Validator\\Constraints\\Regex';

    private const SYMFONY_ROUTES = ['Symfony\\Component\\Routing\\Attribute\\Route', 'Symfony\\Component\\Routing\\Annotation\\Route', 'Symfony\\Component\\Routing\\Route'];

    /**
     * @return list<FrameworkPattern>
     */
    public static function of(Node $node, Scope $scope): array
    {
        return match (true) {
            $node instanceof MethodCall => self::laravelRoute($node, $scope),
            $node instanceof StaticCall => self::laravelFacade($node, $scope),
            $node instanceof Array_ => self::laravelRules($node, $scope),
            $node instanceof New_ && $node->class instanceof Name => self::symfony($scope->resolveName($node->class), $node->getArgs(), $scope),
            $node instanceof Attribute => self::symfony($scope->resolveName($node->name), $node->args, $scope),
            default => [],
        };
    }

    /**
     * $route->where('id', '[0-9]+'), ->where(['id' => '[0-9]+']).
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelRoute(MethodCall $call, Scope $scope): array
    {
        $method = $call->name;

        if (!$method instanceof Identifier || !in_array($method->toLowerString(), ['where', 'pattern', 'patterns'], true)) {
            return [];
        }

        $classes = $scope->getType($call->var)->getObjectClassNames();

        foreach ($classes as $class) {
            if (in_array($class, self::LARAVEL_ROUTES, true)) {
                return self::requirements($call->getArgs(), $scope, sprintf('Laravel route %s()', $method->toString()));
            }
        }

        return [];
    }

    /**
     * Route::pattern('id', '[0-9]+'), Route::patterns([…]).
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelFacade(StaticCall $call, Scope $scope): array
    {
        $method = $call->name;

        if (!$call->class instanceof Name || !$method instanceof Identifier || $scope->resolveName($call->class) !== self::LARAVEL_FACADE
            || !in_array($method->toLowerString(), ['pattern', 'patterns'], true)) {
            return [];
        }

        return self::requirements($call->getArgs(), $scope, sprintf('Laravel Route::%s()', $method->toString()));
    }

    /**
     * ['code' => 'required|regex:/^\d+$/'], ['code' => ['required', 'not_regex:/x/']].
     *
     * @return list<FrameworkPattern>
     */
    private static function laravelRules(Array_ $array, Scope $scope): array
    {
        $found = [];

        foreach ($array->items as $item) {
            // the rules of a field as a string are split at every |; an item of a list is one rule
            $piped = $item->key !== null && $scope->getType($item->key)->isString()->yes();

            foreach ($scope->getType($item->value)->getConstantStrings() as $string) {
                $value = $string->getValue();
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
     * new Assert\Regex('/…/'), #[Assert\Regex(pattern: '/…/')], #[Route('/{id}', requirements: ['id' => '\d+'])].
     *
     * @param array<Arg> $args
     *
     * @return list<FrameworkPattern>
     */
    private static function symfony(string $class, array $args, Scope $scope): array
    {
        if ($class === self::SYMFONY_REGEX) {
            $pattern = self::argument($args, 0, 'pattern');
            $strings = $pattern === null ? [] : $scope->getType($pattern)->getConstantStrings();

            return count($strings) === 1 ? [new FrameworkPattern('Symfony Regex constraint', $strings[0]->getValue(), false)] : [];
        }

        if (in_array($class, self::SYMFONY_ROUTES, true)) {
            // the requirements are the third argument of the attribute and of the Route class alike
            $requirements = self::argument($args, 2, 'requirements');

            return $requirements === null ? [] : self::named($requirements, $scope, 'Symfony route requirement');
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
    private static function requirements(array $args, Scope $scope, string $where): array
    {
        $first = $args[0]->value ?? null;
        $second = $args[1]->value ?? null;

        if ($first === null) {
            return [];
        }

        if ($second === null) {
            return self::named($first, $scope, $where);
        }

        $names = $scope->getType($first)->getConstantStrings();
        $patterns = $scope->getType($second)->getConstantStrings();

        if (count($names) !== 1 || count($patterns) !== 1) {
            return [];
        }

        return [new FrameworkPattern(sprintf('%s for {%s}', $where, $names[0]->getValue()), $patterns[0]->getValue(), true)];
    }

    /**
     * ['id' => '\d+', …].
     *
     * @return list<FrameworkPattern>
     */
    private static function named(Expr $expr, Scope $scope, string $where): array
    {
        $found = [];

        foreach ($scope->getType($expr)->getConstantArrays() as $array) {
            foreach ($array->getKeyTypes() as $index => $key) {
                $values = $array->getValueTypes()[$index]->getConstantStrings();
                $name = $key->getValue();

                if (count($values) === 1 && is_string($name)) {
                    $found[] = new FrameworkPattern(sprintf('%s for {%s}', $where, $name), $values[0]->getValue(), true);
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
