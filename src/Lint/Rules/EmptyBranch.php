<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function end;

/**
 * (?:a|): an empty branch, a ? instead.
 */
final class EmptyBranch implements NodeRule
{
    public function codes(): array
    {
        return ['alternation.empty'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional) {
            $this->emptyBranch($node, $check->context->ancestors, $check);
        }
    }

    /**
     * (?:a|): an optional part.
     *
     * @param list<SyntaxNode> $ancestors
     */
    private function emptyBranch(Alternation $alternation, array $ancestors, Check $check): void
    {
        $branches = $alternation->branches;
        $group = end($ancestors);

        if (count($branches) !== 2 || !$group instanceof Group || $group->kind !== Group::NON_CAPTURING
            || $group->on !== '' || $group->off !== '' || ($branches[0]->items === []) === ($branches[1]->items === [])) {
            return;
        }

        $full = $branches[0]->items === [] ? $branches[1] : $branches[0];
        $inner = count($full->items) === 1 && Facts::isAtom($full->items[0]) ? (string) $full : '(?:' . $full . ')';

        $check->report(
            'alternation.empty',
            Finding::INFO,
            'a branch of nothing makes the other one optional',
            (string) $group,
            $inner . ($branches[0]->items === [] ? '??' : '?'),
        );
    }
}
