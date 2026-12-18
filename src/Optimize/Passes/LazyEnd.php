<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function sprintf;

/**
 * a+? at the end of the pattern takes as little as it can: a; a*? goes.
 */
final class LazyEnd implements NodePass
{
    public function name(): string
    {
        return 'lazy end';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode|null
    {
        if (!$node instanceof Quantified || !$step->context->atEnd() || $step->scope->calls || Facts::captures($node->node)) {
            return $node;
        }

        $ungreedy = $step->context->has('U');
        $lazy = $node->mode === Quantified::LAZY && !$ungreedy
            || $node->mode === Quantified::GREEDY && $ungreedy && $node->min !== $node->max;

        if (!$lazy) {
            return $node;
        }

        $short = match ($node->min) {
            0 => null,
            1 => $node->node,
            default => new Quantified($node->node, $node->min, $node->min),
        };
        $step->change(sprintf('%s at the end takes as little as it can: %s', $node, $short === null ? 'nothing, so it is left out' : $short));

        return $short;
    }
}
