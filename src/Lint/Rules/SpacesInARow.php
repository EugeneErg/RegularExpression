<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function sprintf;
use function str_repeat;

/**
 * "a   b": spaces written one after another, which nobody counts.
 */
final class SpacesInARow implements NodeRule
{
    public function codes(): array
    {
        return ['literal.spaces'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if (!$node instanceof Sequence) {
            return;
        }

        $first = null;
        $count = 0;

        foreach ([...$node->items, null] as $item) {
            // "\ " is seen
            if ($item instanceof Literal && $item->codePoint === 0x20 && ($check->at($item)[1] ?? 0) === 1) {
                $first ??= $check->at($item);
                ++$count;

                continue;
            }

            if ($count > 1 && $first !== null && !($item instanceof Quantified && (string) $item->node === '\\ ')) {
                $check->report(
                    'literal.spaces',
                    Finding::INFO,
                    sprintf('%d spaces in a row, hard to count', $count),
                    str_repeat(' ', $count),
                    sprintf(' {%d}', $count),
                    [$first[0], $count],
                );
            }

            $first = null;
            $count = 0;
        }
    }
}
