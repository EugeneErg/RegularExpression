<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_map;
use function is_string;
use function preg_match;
use function str_starts_with;
use function substr;

/**
 * Group names in nodes: the name a group has and the names a node refers to.
 *
 * @internal
 */
final class Names
{
    /**
     * The node with the names prefixed.
     */
    public static function prefix(SyntaxNode $node, string $prefix): SyntaxNode
    {
        $name = static fn (int|string $group): int|string => is_string($group) ? $prefix . $group : $group;
        $list = static fn (array $groups): array => array_map($name, $groups);

        return match (true) {
            $node instanceof Group => new Group(
                $node->kind,
                $node->body,
                $node->number,
                $node->name === null ? null : $prefix . $node->name,
                $node->on,
                $node->off,
                $node->reset,
                $list($node->groups),
            ),
            $node instanceof Backreference => new Backreference($name($node->group)),
            $node instanceof Subroutine => new Subroutine($name($node->group), $list($node->returns)),
            $node instanceof Conditional && is_string($node->condition) => new Conditional(self::condition($node->condition, $prefix), $node->body, $node->callout),
            default => $node,
        };
    }

    /**
     * Whether a condition is a check of something other than a group: DEFINE, a recursion (R, R1,
     * R&name) or a version. A group named R1 or DEFINE reads as the check, as PCRE reads it.
     */
    public static function isCheck(string $condition): bool
    {
        return $condition === 'DEFINE' || preg_match('{^(?:R(?:\\d*+|&.++)|VERSION.*+)$}Ds', $condition) === 1;
    }

    private static function condition(string $condition, string $prefix): string
    {
        if (str_starts_with($condition, 'R&')) {
            return 'R&' . $prefix . substr($condition, 2);
        }

        return self::isCheck($condition) ? $condition : $prefix . $condition;
    }
}
