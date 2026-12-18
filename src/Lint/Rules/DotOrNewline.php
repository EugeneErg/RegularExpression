<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_map;
use function count;
use function in_array;

/**
 * (?:.|\n): a dot and a newline, the s modifier.
 */
final class DotOrNewline implements NodeRule
{
    public function codes(): array
    {
        return ['alternation.dotNewline'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional) {
            $this->dotOrNewline($node, $check);
        }
    }

    /**
     * (.|\n): any character, slowly.
     */
    private function dotOrNewline(Alternation $alternation, Check $check): void
    {
        $texts = array_map(strval(...), $alternation->branches);

        if (count($texts) === 2 && in_array('.', $texts, true) && in_array('\\n', $texts, true)) {
            $check->report(
                'alternation.dotNewline',
                Finding::WARNING,
                'any character, written as a choice: one branch tried after another, for every character',
                (string) $alternation,
                '[\\s\\S]',
            );
        }
    }
}
