<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function sprintf;

/**
 * a|b|a: a branch written twice is left once, unless it captures.
 */
final class Branches implements NodePass
{
    public function name(): string
    {
        return 'branches';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
    {
        if (!$node instanceof Alternation) {
            return $node;
        }

        $branches = [];
        $seen = [];

        foreach ($node->branches as $branch) {
            $text = (string) $branch;

            if (isset($seen[$text]) && !Facts::captures($branch)) {
                $step->change(sprintf('the branch %s, written twice, is left once', $text === '' ? '(empty)' : $text));

                continue;
            }

            $seen[$text] = true;
            $branches[] = $branch;
        }

        return new Alternation(...$branches);
    }
}
