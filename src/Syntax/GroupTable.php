<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * The capturing groups of a pattern by number and by name. A number can have several groups,
 * (?|(a)|(bb)), and with J a name can too: a call goes to the first.
 *
 * @internal
 */
final readonly class GroupTable
{
    /**
     * @param array<int|string, Group> $first the first group of each number and of each name
     * @param array<string, list<int>> $names the numbers of the groups of each name
     * @param array<int, non-empty-list<Group>> $numbered all the groups of each number
     */
    private function __construct(public array $first, public array $names, public array $numbered)
    {
    }

    public static function of(Pattern $pattern): self
    {
        $first = [];
        $names = [];
        $numbered = [];
        $collect = static function (SyntaxNode $node) use (&$collect, &$first, &$names, &$numbered): void {
            if ($node instanceof Group && $node->number !== null) {
                $first[$node->number] ??= $node;
                $numbered[$node->number][] = $node;

                if ($node->name !== null) {
                    $first[$node->name] ??= $node;
                    $names[$node->name][] = $node->number;
                }
            }

            foreach (Walker::children($node) as $child) {
                $collect($child);
            }
        };
        $collect($pattern->body);

        return new self($first, $names, $numbered);
    }
}
