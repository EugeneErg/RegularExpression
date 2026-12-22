<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function sprintf;

/**
 * [👨‍👩‍👧] with u: one character to the eye, several to a class, which takes any one of them.
 */
final class Graphemes implements NodeRule
{
    public function codes(): array
    {
        return ['class.grapheme'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if (!$node instanceof CharacterClass || !$check->scope->utf) {
            return;
        }

        // the members written next to each other
        $runs = [''];

        foreach ($node->items as $item) {
            if ($item instanceof Literal) {
                $runs[count($runs) - 1] .= $item->value();
            } else {
                $runs[] = '';
            }
        }

        foreach ($runs as $run) {
            if (preg_match_all('{\\X}u', $run, $characters) < 1) {
                continue;
            }

            foreach ($characters[0] as $character) {
                // written by code, \x{65}\x{301}, each is meant on its own
                if (preg_match('{^[^\\p{M}\\p{C}\\p{Z}].*[\\p{M}\\x{200D}\\x{1F1E6}-\\x{1F1FF}\\x{1F3FB}-\\x{1F3FF}]}su', $character) === 1
                    && str_contains($check->scope->regex->pattern, $character)) {
                    $check->report(
                        'class.grapheme',
                        Finding::WARNING,
                        sprintf('%s is several characters written as one, and a class takes any one of them alone: write (?:%s|…) instead', $character, $character),
                        $character,
                    );
                }
            }
        }
    }
}
