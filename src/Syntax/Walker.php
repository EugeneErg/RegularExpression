<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use Closure;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * A walk through the nodes of a tree, each given with its Context:
 *
 *     Walker::walk($regex->syntaxTree(), function (SyntaxNode $node, Context $context): void {
 *         if ($node instanceof Literal && $context->has('i')) { … }
 *     }, $regex->modifiers);
 *
 * Every node is entered before the nodes inside it and left after them; the members of a character
 * class are not walked, the class is one node. The condition of a conditional is walked as a
 * lookaround.
 */
final class Walker
{
    private Options $options;

    /**
     * @param Closure(SyntaxNode, Context): void|null $enter
     * @param Closure(SyntaxNode, Context): void|null $leave
     */
    private function __construct(string $modifiers, private readonly Closure|null $enter, private readonly Closure|null $leave)
    {
        $this->options = new Options($modifiers);
    }

    /**
     * @param callable(SyntaxNode, Context): void|Visitor $visitor a callable is called as the nodes are entered
     * @param string $modifiers the pattern's modifiers, where the options start
     */
    public static function walk(Pattern $tree, Visitor|callable $visitor, string $modifiers = ''): void
    {
        $walker = $visitor instanceof Visitor
            ? new self($modifiers, $visitor->enter(...), $visitor->leave(...))
            : new self($modifiers, Closure::fromCallable($visitor), null);
        $walker->node($tree->body, new Context(options: $walker->options->current));
    }

    /**
     * Whether the test is true of the node or of one inside it, the members of character classes too;
     * the walk stops at the first.
     *
     * @param callable(ClassItem|SyntaxNode): bool $test
     */
    public static function any(SyntaxNode|ClassItem $node, callable $test): bool
    {
        if ($test($node)) {
            return true;
        }

        $children = match (true) {
            $node instanceof CharacterClass => $node->items,
            $node instanceof Range => [$node->from, $node->to],
            $node instanceof SyntaxNode => self::children($node),
            default => [],
        };

        foreach ($children as $child) {
            if (self::any($child, $test)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The nodes right inside a node, in the order they are written: the branches, the items, the body, and
     * the lookaround that is the condition of a conditional. The members of a character class are no nodes of
     * the tree.
     *
     * @return list<SyntaxNode>
     */
    public static function children(SyntaxNode $node): array
    {
        return match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group, $node instanceof Pattern => [$node->body],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };
    }

    /**
     * @internal
     */
    public static function repeated(Context $inside, Quantified $quantified): Context
    {
        $many = $quantified->max === null || $quantified->max > 1;

        return new Context($inside->ancestors, $inside->positions, $inside->options, $inside->inLookaround, $inside->repeated || $many);
    }

    /**
     * @internal
     */
    public static function withOptions(Context $context, string $options): Context
    {
        return new Context($context->ancestors, $context->positions, $options, $context->inLookaround, $context->repeated);
    }

    private function node(SyntaxNode $node, Context $context): void
    {
        $this->enter?->__invoke($node, $context);
        $inside = new Context([...$context->ancestors, $node], $context->positions, $context->options, $context->inLookaround, $context->repeated);

        match (true) {
            $node instanceof Alternation => $this->branches($node, $inside),
            $node instanceof Sequence => $this->items($node, $inside),
            $node instanceof Group => $this->group($node, $inside),
            $node instanceof Quantified => $this->node($node->node, self::repeated($inside, $node)),
            $node instanceof Conditional => $this->conditional($node, $inside),
            default => null,
        };

        $this->leave?->__invoke($node, $context);
    }

    private function branches(Alternation $alternation, Context $inside): void
    {
        foreach ($alternation->branches as $branch) {
            $this->node($branch, self::withOptions($inside, $this->options->current));
        }
    }

    private function items(Sequence $sequence, Context $inside): void
    {
        foreach ($sequence->items as $index => $item) {
            $this->node($item, new Context(
                $inside->ancestors,
                [...$inside->positions, [$sequence, $index]],
                $this->options->current,
                $inside->inLookaround,
                $inside->repeated,
            ));

            if ($item instanceof OptionSetting) {
                $this->options->change($item->on, $item->off, $item->reset);
            }
        }
    }

    private function group(Group $group, Context $inside): void
    {
        $outer = $this->options->current;
        $this->options->change($group->on, $group->off, $group->reset);
        $this->node($group->body, new Context(
            $inside->ancestors,
            $inside->positions,
            $this->options->current,
            $inside->inLookaround || $group->isAssertion(),
            $inside->repeated,
        ));
        $this->options->current = $outer;
    }

    private function conditional(Conditional $conditional, Context $inside): void
    {
        if ($conditional->condition instanceof Group) {
            $this->node($conditional->condition, new Context($inside->ancestors, $inside->positions, $this->options->current, true, $inside->repeated));
        }

        $this->node($conditional->body, self::withOptions($inside, $this->options->current));
    }
}
