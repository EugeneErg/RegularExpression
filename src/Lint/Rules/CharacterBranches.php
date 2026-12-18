<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;

use function count;
use function end;
use function in_array;

/**
 * (?:a|b|c): branches of one character each, a class.
 */
final class CharacterBranches implements NodeRule
{
    public function codes(): array
    {
        return ['alternation.characters'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional) {
            $this->characterBranches($node, $check->context->ancestors, $check);
        }
    }

    /**
     * a|b|\d: one character from a class.
     *
     * @param list<SyntaxNode> $ancestors
     */
    private function characterBranches(Alternation $alternation, array $ancestors, Check $check): void
    {
        if (count($alternation->branches) < 2 || !end($ancestors) instanceof Group) {
            return;
        }

        $items = [];

        foreach ($alternation->branches as $branch) {
            if (count($branch->items) !== 1) {
                return;
            }

            $item = $branch->items[0];

            if ($item instanceof CharacterClass && !$item->negative) {
                $items = [...$items, ...$item->items];
            } elseif ($item instanceof Literal || $item instanceof UnicodeProperty
                || ($item instanceof CharacterType && in_array($item->type, Facts::CLASS_TYPES, true))) {
                $items[] = $item;
            } else {
                return;
            }
        }

        $check->report(
            'alternation.characters',
            Finding::INFO,
            'every branch is one character: a class says it shorter and matches faster',
            (string) $alternation,
            (string) new CharacterClass(false, ...$items),
        );
    }
}
