<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_slice;
use function count;
use function in_array;
use function sprintf;

/**
 * ^a|b$: the anchors hold one branch each, not the whole alternation.
 */
final class AnchoredBranches implements NodeRule
{
    public function codes(): array
    {
        return ['anchor.alternation'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional) {
            $this->anchoredBranches($node, $check);
        }
    }

    /**
     * ^a|b$: the anchors bind the first and the last branch only.
     */
    private function anchoredBranches(Alternation $alternation, Check $check): void
    {
        $branches = $alternation->branches;
        $count = count($branches);

        // ^\s+|\s+$ trims both ends: two branches are often meant so
        if ($count < 3) {
            return;
        }

        $first = $branches[0]->items[0] ?? null;
        $last = $branches[$count - 1]->items[count($branches[$count - 1]->items) - 1] ?? null;

        if (!$first instanceof Assertion || !in_array($first->text, ['^', '\\A'], true)
            || !$last instanceof Assertion || !in_array($last->text, ['$', '\\z', '\\Z'], true)) {
            return;
        }

        $loose = false;

        foreach (array_slice($branches, 1, -1) as $branch) {
            $loose = $loose || !Walker::any($branch, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion);
        }

        if (!$loose) {
            return;
        }

        $branches[0] = new Sequence(...array_slice($branches[0]->items, 1));
        $branches[$count - 1] = new Sequence(...array_slice($branches[$count - 1]->items, 0, -1));

        $check->report(
            'anchor.alternation',
            Finding::WARNING,
            sprintf('%s binds the first branch only and %s the last one only: the other branches match anywhere', $first->text, $last->text),
            (string) $alternation,
            $first . '(?:' . new Alternation(...$branches) . ')' . $last,
        );
    }
}
