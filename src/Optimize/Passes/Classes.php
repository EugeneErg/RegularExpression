<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;

use function count;
use function implode;
use function sprintf;

/**
 * Classes written shorter: [a-a] becomes [a], members other members match go, [a] becomes a.
 */
final class Classes implements NodePass
{
    public function name(): string
    {
        return 'classes';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
    {
        if (!$node instanceof CharacterClass) {
            return $node;
        }

        $items = [];

        foreach ($node->items as $item) {
            $single = $item instanceof Range && $item->from->codePoint === $item->to->codePoint;
            $items[] = $single ? $item->from : $item;

            if ($single) {
                $step->change(sprintf('the range %s becomes %s', $item->toClassString(), $item->from->toClassString()));
            }
        }

        [$class, $removed] = Facts::withoutDuplicates(new CharacterClass($node->negative, ...$items), $step->context->has('i'));

        if ($removed !== []) {
            $step->change(sprintf('%s, matched by other members, is left out of the class', implode(', ', $removed)));
        }

        $item = count($class->items) === 1 ? $class->items[0] : null;

        if (!$class->negative && ($item instanceof Literal || $item instanceof UnicodeProperty
            || ($item instanceof CharacterType && Facts::isCharacter($item)))) {
            $step->change(sprintf('%s becomes %s', $class, $item));

            return $item;
        }

        return $class;
    }
}
