<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;

/**
 * (?:a), (?:a)+ and (?:): a group that groups nothing.
 */
final class PlainGroup implements NodeRule
{
    public function codes(): array
    {
        return ['group.empty', 'group.redundant'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Group && $node->kind === Group::NON_CAPTURING && $node->on === '' && $node->off === '' && !$node->reset) {
            $this->plainGroup($node, $check->context->parent(), $check);
        }
    }

    /**
     * (?:a), (?:a)+ and (?:): a group that groups nothing.
     */
    private function plainGroup(Group $group, SyntaxNode|null $parent, Check $check): void
    {
        $branches = $group->body->branches;

        if (count($branches) !== 1) {
            return;
        }

        $items = $branches[0]->items;

        foreach ($items as $item) {
            // (?:(?i)a)b: the option ends with the group
            if ($item instanceof OptionSetting) {
                return;
            }
        }

        if ($items === [] && $parent instanceof Sequence) {
            $check->report('group.empty', Finding::INFO, 'an empty group matches nothing and can be left out', (string) $group, '');

            return;
        }

        if ($parent instanceof Sequence) {
            $check->report('group.redundant', Finding::INFO, 'the group groups nothing: its parts can stand on their own', (string) $group, (string) $branches[0]);
        } elseif ($parent instanceof Quantified && $parent->max !== 0 && count($items) === 1 && Facts::isAtom($items[0])) {
            $check->report(
                'group.redundant',
                Finding::INFO,
                'the group holds one part, which can be repeated on its own',
                (string) $parent,
                (string) new Quantified($items[0], $parent->min, $parent->max, $parent->mode),
            );
        }
    }
}
