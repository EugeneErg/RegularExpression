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
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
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

        $words = false;

        foreach (array_slice($branches, 1, -1) as $branch) {
            // ^a_|_b_|^c$|_d$: each branch is anchored as it is meant
            if (Walker::any($branch, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion)) {
                return;
            }

            $words = $words || array_filter($branch->items, static fn (SyntaxNode $node): bool => $node instanceof Literal) !== [];
        }

        // ^[-_]+|[^a-z]+|[-_]+$: characters taken out, at the ends and between; a list of values has words
        if (!$words) {
            return;
        }

        $branches[0] = new Sequence(...array_slice($branches[0]->items, 1));
        $branches[$count - 1] = new Sequence(...array_slice($branches[$count - 1]->items, 0, -1));

        // ^x|…|x$: the same at either end, as a check of the ends is written
        if ((string) $branches[0] === (string) $branches[$count - 1]) {
            return;
        }

        $check->report(
            'anchor.alternation',
            Finding::WARNING,
            sprintf('%s binds the first branch only and %s the last one only: the other branches match anywhere', $first->text, $last->text),
            (string) $alternation,
            $first . '(?:' . new Alternation(...$branches) . ')' . $last,
        );
    }
}
