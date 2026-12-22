<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * a|b|a: a branch written twice.
 */
final class DuplicateBranches implements NodeRule
{
    public function codes(): array
    {
        return ['alternation.duplicate'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional) {
            $this->duplicateBranches($node, $check);
        }
    }

    /**
     * a|b|a: the second a is never tried.
     */
    private function duplicateBranches(Alternation $alternation, Check $check): void
    {
        $seen = [];

        foreach ($alternation->branches as $branch) {
            $text = (string) $branch;

            if (isset($seen[$text]) && !Facts::captures($branch)) {
                $check->report(
                    'alternation.duplicate',
                    Finding::WARNING,
                    'the same branch twice: the second one never matches what the first did not',
                    $text === '' ? '(empty branch)' : $text,
                    place: $check->at($branch),
                );
            }

            $seen[$text] = true;
        }
    }
}
