<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function sprintf;

/**
 * Groups that group nothing: (?:ab)c becomes abc, (?:a)+ becomes a+, (?:) goes.
 */
final class Groups implements NodePass
{
    /**
     * @phpstan-assert-if-true Group $node
     */
    private static function plain(SyntaxNode $node): bool
    {
        if (!$node instanceof Group || $node->kind !== Group::NON_CAPTURING || $node->on !== '' || $node->off !== '' || $node->reset) {
            return false;
        }

        foreach ($node->body->branches as $branch) {
            foreach ($branch->items as $item) {
                // (?:(?i)a)b: the option ends with the group
                if ($item instanceof OptionSetting) {
                    return false;
                }
            }
        }

        return true;
    }

    public function name(): string
    {
        return 'groups';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
    {
        if ($node instanceof Sequence) {
            $items = [];

            foreach ($node->items as $item) {
                // (?:ab) in a sequence: ab
                if (self::plain($item) && count($item->body->branches) === 1) {
                    $inner = $item->body->branches[0]->items;
                    $step->change($inner === [] ? 'the empty group is left out' : sprintf('%s becomes %s', $item, new Sequence(...$inner)));

                    foreach ($inner as $part) {
                        $items[] = $part;
                    }

                    continue;
                }

                $items[] = $item;
            }

            return new Sequence(...$items);
        }

        // (?:a)+: a+
        if ($node instanceof Quantified && self::plain($node->node) && count($node->node->body->branches) === 1
            && count($node->node->body->branches[0]->items) === 1 && Facts::isAtom($node->node->body->branches[0]->items[0])) {
            $inner = $node->node->body->branches[0]->items[0];
            $step->change(sprintf('%s becomes %s', $node->node, $inner));

            return new Quantified($inner, $node->min, $node->max, $node->mode);
        }

        return $node;
    }
}
