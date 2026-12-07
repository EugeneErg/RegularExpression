<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;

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
     * @var array<string, array<int|string, bool>> the groups of each pattern: true for one that takes part in every match
     */
    private static array $groups = [];

    /**
     * The pattern an expression makes — new RegularExpression('…', '…'), RegularExpression::fromPattern('…'),
     * literal('…'), ->withModifiers('…') — or the error making it gives; null when it is not made of constants.
     */
    public static function of(Expr $expr, Scope $scope): RegularExpression|RegularExpressionException|null
    {
        return LibraryPatterns::of($expr, new ScopeValues($scope));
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

        $regex = LibraryPatterns::make('frompattern', [$source]);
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
