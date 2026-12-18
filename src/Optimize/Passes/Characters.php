<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;

use function count;
use function in_array;
use function sprintf;

/**
 * (?:a|b|[cd]): branches of one character each in a group become one class, [abcd].
 */
final class Characters implements NodePass
{
    /**
     * @param list<Sequence> $branches
     */
    private static function characterClass(array $branches): CharacterClass|null
    {
        $items = [];

        foreach ($branches as $branch) {
            $item = count($branch->items) === 1 ? $branch->items[0] : null;

            if ($item instanceof CharacterClass && !$item->negative) {
                $items = [...$items, ...$item->items];
            } elseif ($item instanceof Literal || $item instanceof UnicodeProperty
                || ($item instanceof CharacterType && Facts::isCharacter($item) && $item->type !== CharacterType::DOT && $item->type !== 'N')) {
                $items[] = $item;
            } else {
                return null;
            }
        }

        return new CharacterClass(false, ...$items);
    }

    public function name(): string
    {
        return 'characters';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
    {
        $parent = $step->context->parent();

        if (!$node instanceof Alternation || count($node->branches) < 2
            || !($parent instanceof Group && in_array($parent->kind, [Group::CAPTURING, Group::NON_CAPTURING, Group::ATOMIC], true))) {
            return $node;
        }

        $class = self::characterClass($node->branches);

        if ($class === null) {
            return $node;
        }

        $step->change(sprintf('%s becomes %s', $node, $class));

        return new Alternation(new Sequence($class));
    }
}
