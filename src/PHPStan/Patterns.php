<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use ArgumentCountError;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use TypeError;

use function count;
use function in_array;

/**
 * What PHPStan can know of a pattern written as constant strings: the pattern, made the way the code
 * makes it, and its groups.
 *
 * @internal
 */
final class Patterns
{
    /**
     * @var array<string, RegularExpression|RegularExpressionException> patterns read, by how they were made
     */
    private static array $made = [];

    /**
     * @var array<string, array<int|string, bool>> the groups of each pattern: true for one that takes part in every match
     */
    private static array $groups = [];

    /**
     * The pattern an expression makes — new RegularExpression('…', '…'), RegularExpression::fromPattern('…'),
     * literal('…'), ->withModifiers('…') — or the error making it gives; null when it is not made of constants.
     */
    public static function of(Expr $expr, Scope $scope): RegularExpression|RegularExpressionException|null
    {
        $class = RegularExpression::class;

        if ($expr instanceof New_ && $expr->class instanceof Name && $scope->resolveName($expr->class) === $class) {
            return self::make('new', self::constants($expr->getArgs(), $scope, 1));
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier
            && $scope->resolveName($expr->class) === $class && in_array($expr->name->toLowerString(), ['frompattern', 'literal'], true)) {
            return self::make($expr->name->toLowerString(), self::constants($expr->getArgs(), $scope, 1));
        }

        if ($expr instanceof MethodCall && $expr->name instanceof Identifier && $expr->name->toLowerString() === 'withmodifiers') {
            $type = $scope->getType($expr->var);
            $modifiers = self::constants($expr->getArgs(), $scope, 1);

            if ($type instanceof RegularExpressionType && $modifiers !== null) {
                return self::make('with', [$type->source, ...$modifiers]);
            }
        }

        return null;
    }

    /**
     * The groups of a pattern: number or name => whether it takes part in every match.
     *
     * @return array<int|string, bool>
     */
    public static function groups(string $source): array
    {
        if (isset(self::$groups[$source])) {
            return self::$groups[$source];
        }

        $regex = self::make('frompattern', [$source]);
        $groups = [0 => true];

        if ($regex instanceof RegularExpression) {
            $tree = $regex->syntaxTree();
            // (*ACCEPT) can end a match before any group
            $sure = !self::has($tree->body, static fn (SyntaxNode $node): bool => $node instanceof Verb && $node->name === 'ACCEPT');
            self::collect($tree->body, $sure, $groups);
        }

        return self::$groups[$source] = $groups;
    }

    /**
     * @param list<string> $arguments
     */
    private static function make(string $how, array|null $arguments): RegularExpression|RegularExpressionException|null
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
     * The values of the arguments if each is one constant string (named arguments in their place), else null.
     *
     * @param array<Arg> $args
     *
     * @return list<string>|null
     */
    private static function constants(array $args, Scope $scope, int $required): array|null
    {
        $values = [];

        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return null;
            }

            $strings = $scope->getType($arg->value)->getConstantStrings();

            if (count($strings) !== 1) {
                return null;
            }

            $values[] = $strings[0]->getValue();
        }

        return count($values) >= $required ? $values : null;
    }

    /**
     * @param array<int|string, bool> $groups
     */
    private static function collect(SyntaxNode $node, bool $sure, array &$groups): void
    {
        if ($node instanceof Group && $node->kind === Group::CAPTURING) {
            foreach ([$node->number, $node->name] as $key) {
                if ($key !== null) {
                    // a name or number used twice is sure only if each use is
                    $groups[$key] = isset($groups[$key]) ? $groups[$key] && $sure : $sure;
                }
            }
        }

        [$children, $sure] = match (true) {
            $node instanceof Alternation => [$node->branches, $sure && count($node->branches) === 1],
            $node instanceof Sequence => [$node->items, $sure],
            $node instanceof Quantified => [[$node->node], $sure && $node->min > 0],
            $node instanceof Group => [[$node->body], $sure && !in_array($node->kind, [Group::NEGATIVE_LOOKAHEAD, Group::NEGATIVE_LOOKBEHIND, Group::BRANCH_RESET], true)],
            $node instanceof Conditional => [[$node->body], false],
            default => [[], $sure],
        };

        foreach ($children as $child) {
            self::collect($child, $sure, $groups);
        }
    }

    /**
     * @param callable(SyntaxNode): bool $test
     */
    private static function has(SyntaxNode $node, callable $test): bool
    {
        if ($test($node)) {
            return true;
        }

        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => [$node->body],
            $node instanceof Conditional => [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::has($child, $test)) {
                return true;
            }
        }

        return false;
    }
}
