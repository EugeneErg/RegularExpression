<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function sprintf;

/**
 * [0-9] becomes \d, [^0-9] \D: the same without the u modifier, where \d is ASCII digits.
 */
final class Digits implements NodePass
{
    public function name(): string
    {
        return 'digits';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
    {
        $item = $node instanceof CharacterClass && count($node->items) === 1 ? $node->items[0] : null;

        if (!$node instanceof CharacterClass || $step->scope->utf || !$item instanceof Range
            || $item->from->codePoint !== 0x30 || $item->to->codePoint !== 0x39) {
            return $node;
        }

        $digits = new CharacterType($node->negative ? 'D' : 'd');
        $step->change(sprintf('%s becomes %s', $node, $digits));

        return $digits;
    }
}
