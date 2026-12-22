<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;

use function count;
use function implode;
use function in_array;
use function is_int;
use function ksort;
use function sprintf;

/**
 * The groups of a pattern, for the types the analysers give: which a match always has, which it may.
 *
 * @internal
 */
final class Groups
{
    /**
     * @var array<string, array<int|string, bool>> the groups of each pattern: true for one that takes part in every match
     */
    private static array $groups = [];

    /**
     * The groups of a pattern: number or name => whether it takes part in every match.
     *
     * @return array<int|string, bool>
     */
    public static function of(string $source): array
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
     * The numbers of the groups with their names, or null for a pattern that does not compile; each
     * name is a key too.
     *
     * @return array<int|string, string>|null
     */
    public static function known(string $source): array|null
    {
        $regex = LibraryPatterns::make('frompattern', [$source]);

        if (!$regex instanceof RegularExpression) {
            return null;
        }

        $known = [0 => ''];

        foreach ($regex->groups() as $number => $name) {
            $known[$number] = $name ?? '';

            if ($name !== null) {
                $known[$name] = '';
            }
        }

        return $known;
    }

    /**
     * What an analyser says when a group is not in the pattern, or null when it is.
     */
    public static function unknown(string $source, int|string $group): string|null
    {
        if (isset(self::of($source)[$group])) {
            return null;
        }

        // the groups by number, with their names: 0, 1 "year", 2
        $known = ['0'];

        foreach (RegularExpression::fromPattern($source)->groups() as $number => $name) {
            $known[$number] = $number . ($name === null ? '' : ' "' . $name . '"');
        }

        ksort($known);

        return sprintf('%s has no group %s; its groups are %s.', $source, is_int($group) ? $group : '"' . $group . '"', implode(', ', $known));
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
