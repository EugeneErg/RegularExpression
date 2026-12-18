<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use Closure;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use LogicException;

use function sprintf;

/**
 * A tree rebuilt with nodes replaced, from the leaves up:
 *
 *     $tree = Transformer::transform($regex->syntaxTree(), function (SyntaxNode $node, Context $context): SyntaxNode|null {
 *         return $node instanceof CharacterClass && (string) $node === '[0-9]' && !$context->has('u') ? new CharacterType('d') : $node;
 *     }, $regex->modifiers);
 *
 * The callable gets each node with the nodes inside it already rebuilt, and the Context of the place
 * it stood in the tree given. It returns the node to put there: the same one, another, or null to
 * leave an item of a sequence out. A null anywhere else keeps the node as it was. An alternation
 * stays an alternation, a sequence a sequence, a group a group: the tree must stay a tree.
 */
final class Transformer
{
    private Options $options;

    /**
     * @param Closure(SyntaxNode, Context): (SyntaxNode|null) $replace
     */
    private function __construct(string $modifiers, private readonly Closure $replace)
    {
        $this->options = new Options($modifiers);
    }

    /**
     * @param callable(SyntaxNode, Context): (SyntaxNode|null) $replace
     * @param string $modifiers the pattern's modifiers, where the options start
     */
    public static function transform(Pattern $tree, callable $replace, string $modifiers = ''): Pattern
    {
        $transformer = new self($modifiers, Closure::fromCallable($replace));
        $body = $transformer->node($tree->body, new Context(options: $transformer->options->current));

        $new = new Pattern(self::as(Alternation::class, $body ?? $tree->body, $tree->body), $tree->groups, ...$tree->options);
        // the nodes kept as they were keep where they were written
        $new->positions->copy($tree->positions);

        return $new;
    }

    /**
     * @template T of SyntaxNode
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function as(string $class, SyntaxNode $node, SyntaxNode $was): SyntaxNode
    {
        if (!$node instanceof $class) {
            throw new LogicException(sprintf('%s must stay a %s, not become %s', $was, $class, $node::class));
        }

        return $node;
    }

    private function node(SyntaxNode $node, Context $context): SyntaxNode|null
    {
        $inside = new Context([...$context->ancestors, $node], $context->positions, $context->options, $context->inLookaround, $context->repeated);

        $rebuilt = match (true) {
            $node instanceof Alternation => $this->branches($node, $inside),
            $node instanceof Sequence => $this->items($node, $inside),
            $node instanceof Group => $this->group($node, $inside),
            $node instanceof Quantified => new Quantified(
                $this->node($node->node, Walker::repeated($inside, $node)) ?? $node->node,
                $node->min,
                $node->max,
                $node->mode,
            ),
            $node instanceof Conditional => $this->conditional($node, $inside),
            default => $node,
        };

        return ($this->replace)($rebuilt, $context);
    }

    private function branches(Alternation $alternation, Context $inside): Alternation
    {
        $branches = [];

        foreach ($alternation->branches as $branch) {
            $new = $this->node($branch, Walker::withOptions($inside, $this->options->current));
            $branches[] = self::as(Sequence::class, $new ?? $branch, $branch);
        }

        return new Alternation(...$branches);
    }

    private function items(Sequence $sequence, Context $inside): Sequence
    {
        $items = [];

        foreach ($sequence->items as $index => $item) {
            $new = $this->node($item, new Context(
                $inside->ancestors,
                [...$inside->positions, [$sequence, $index]],
                $this->options->current,
                $inside->inLookaround,
                $inside->repeated,
            ));

            if ($item instanceof OptionSetting) {
                $this->options->change($item->on, $item->off, $item->reset);
            }

            if ($new !== null) {
                $items[] = $new;
            }
        }

        return new Sequence(...$items);
    }

    private function group(Group $group, Context $inside): Group
    {
        $outer = $this->options->current;
        $this->options->change($group->on, $group->off, $group->reset);
        $body = $this->node($group->body, new Context(
            $inside->ancestors,
            $inside->positions,
            $this->options->current,
            $inside->inLookaround || $group->isAssertion(),
            $inside->repeated,
        ));
        $this->options->current = $outer;

        return new Group(
            $group->kind,
            self::as(Alternation::class, $body ?? $group->body, $group->body),
            $group->number,
            $group->name,
            $group->on,
            $group->off,
            $group->reset,
            $group->groups,
        );
    }

    private function conditional(Conditional $conditional, Context $inside): Conditional
    {
        $condition = $conditional->condition;

        if ($condition instanceof Group) {
            $new = $this->node($condition, new Context($inside->ancestors, $inside->positions, $this->options->current, true, $inside->repeated));
            $condition = self::as(Group::class, $new ?? $condition, $condition);
        }

        $body = $this->node($conditional->body, Walker::withOptions($inside, $this->options->current));

        return new Conditional($condition, self::as(Alternation::class, $body ?? $conditional->body, $conditional->body), $conditional->callout);
    }
}
