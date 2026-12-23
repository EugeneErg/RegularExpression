<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Transformer;

use function array_slice;
use function count;
use function in_array;

/**
 * What a proof over every subject shows, however far apart in the pattern the reasons are: a pattern
 * that matches nothing, a branch or a lookaround that can go with nothing changed, a group that is
 * always empty, a lazy repeat that need not be. What is beyond proof is left alone.
 */
final readonly class Proofs implements PatternRule
{
    /**
     * parts tried in one pattern, at most.
     */
    private const PARTS = 40;

    /**
     * @param int $steps how far each proof goes before it is given up
     */
    public function __construct(private int $steps = 10_000)
    {
    }

    private static function replace(Pattern $tree, string $modifiers, int $place, SyntaxNode|null $by): Pattern
    {
        $at = 0;

        return Transformer::transform($tree, static function (SyntaxNode $node) use (&$at, $place, $by): SyntaxNode|null {
            return ++$at === $place ? $by : $node;
        }, $modifiers);
    }

    public function codes(): array
    {
        return ['pattern.impossible', 'alternation.redundant', 'lookaround.redundant', 'group.alwaysEmpty', 'quantifier.lazyToClass', 'quantifier.uselessLazy', 'lookaround.repeat'];
    }

    public function checkPattern(Check $check): void
    {
        $regex = $check->scope->regex;
        $tree = $check->scope->tree;
        $comparer = new Comparer($this->steps);

        // a pattern of assertions only, such as (?!) or $^, is meant to match nothing
        if ($tree->body->getMaxLength() === 0) {
            return;
        }

        $impossible = $comparer->disjoint($regex, $regex)->holds;

        if ($impossible === null) {
            return;
        }

        if ($impossible) {
            if (!$check->scope->reported('never matches')) {
                $check->report('pattern.impossible', Finding::WARNING, 'no string matches this pattern: its parts contradict each other', (string) $tree);
            }

            return;
        }

        $count = 0;
        Transformer::transform($tree, static function (SyntaxNode $node) use (&$count): SyntaxNode {
            ++$count;

            return $node;
        }, $regex->modifiers);
        $tried = 0;

        // from the end: of two branches that make each other needless, the later one goes
        for ($place = $count; $place > 0; --$place) {
            do {
                $before = $tree;

                foreach ($this->without($tree, $regex->modifiers, $place) as $tryout) {
                    [$code, $severity, $message, $part, $shorter] = $tryout;

                    if (++$tried > self::PARTS) {
                        return;
                    }

                    if ($comparer->same($regex, new RegularExpression((string) $shorter, $regex->modifiers))->holds !== true) {
                        continue;
                    }

                    if (!$check->scope->reported($part)) {
                        $check->report($code, $severity, $message, $part, $tryout[5] ?? null);
                    }

                    if ($code === 'quantifier.lazyToClass') {
                        // one of the ways is enough
                        break;
                    }

                    if ($code === 'alternation.redundant') {
                        // the others are tried with this one gone: of [ab]|[ba] only one can go
                        $tree = $shorter;

                        break;
                    }
                }
            } while ($tree !== $before);
        }
    }

    /**
     * The pattern without what could be needless in one node: each with the finding if it is, and the fix.
     *
     * @return iterable<array{0: string, 1: Finding::INFO|Finding::WARNING, 2: string, 3: string, 4: Pattern, 5?: string}>
     */
    private function without(Pattern $tree, string $modifiers, int $place): iterable
    {
        $found = null;
        $at = 0;
        Transformer::transform($tree, static function (SyntaxNode $node, Context $context) use (&$found, &$at, $place): SyntaxNode {
            if (++$at === $place) {
                $found = [$node, $context];
            }

            return $node;
        }, $modifiers);

        if ($found === null) {
            return;
        }

        [$node, $context] = $found;

        if ($node instanceof Alternation && count($node->branches) > 1 && !$context->parent() instanceof Conditional) {
            yield from $this->fewerBranches($tree, $modifiers, $place, $node);
        } elseif ($node instanceof Group && $node->isAssertion() && $context->parent() instanceof Sequence && !Facts::captures($node->body)) {
            yield [
                'lookaround.redundant',
                Finding::INFO,
                'it changes nothing: whatever the pattern matches without it, it matches with it',
                (string) $node,
                self::replace($tree, $modifiers, $place, null),
            ];

            if ($node->kind === Group::LOOKAHEAD || $node->kind === Group::NEGATIVE_LOOKAHEAD) {
                yield from $this->shorterLookahead($tree, $modifiers, $place, $node);
            }
        } elseif ($node instanceof Quantified && $node->mode === Quantified::LAZY && !$context->has('U') && !$context->inLookaround && $node->min !== $node->max) {
            yield from $this->notLazy($tree, $modifiers, $place, $node, $context);
        } elseif ($node instanceof Group && $node->kind === Group::CAPTURING && $node->body->getMaxLength() !== 0
            && $node->body->getMinLength() === 0 && !Facts::captures($node->body)) {
            yield [
                'group.alwaysEmpty',
                Finding::WARNING,
                'what comes before it takes everything it could match: the group is always empty',
                (string) $node,
                self::replace($tree, $modifiers, $place, new Group(Group::CAPTURING, new Alternation(new Sequence()), $node->number, $node->name)),
            ];
        }
    }

    /**
     * @return iterable<array{0: string, 1: Finding::WARNING, 2: string, 3: string, 4: Pattern}>
     */
    private function fewerBranches(Pattern $tree, string $modifiers, int $place, Alternation $node): iterable
    {
        for ($index = count($node->branches) - 1; $index >= 0; --$index) {
            $branch = $node->branches[$index];

            if ($branch->items === [] || Facts::captures($branch) || array_filter($branch->items, static fn (SyntaxNode $item): bool => $item instanceof OptionSetting) !== []) {
                continue;
            }

            $rest = $node->branches;
            array_splice($rest, $index, 1);

            yield [
                'alternation.redundant',
                Finding::WARNING,
                'this branch changes nothing: without it the pattern matches the same',
                (string) $branch,
                self::replace($tree, $modifiers, $place, new Alternation($rest[0], ...array_slice($rest, 1))),
            ];
        }
    }

    /**
     * ".*?" as "[^"\n]*", which does not try the rest at each character; or .*? as .*.
     *
     * @return iterable<array{0: string, 1: Finding::INFO, 2: string, 3: string, 4: Pattern, 5: string}>
     */
    private function notLazy(Pattern $tree, string $modifiers, int $place, Quantified $node, Context $context): iterable
    {
        $next = $context->next();
        // "(.*?)": what follows the group
        $group = $context->ancestors[count($context->ancestors) - 3] ?? null;
        $outer = $context->positions[count($context->positions) - 2] ?? null;

        if ($next === null && $group instanceof Group && in_array($group->kind, [Group::CAPTURING, Group::NON_CAPTURING], true)
            && count($group->body->branches) === 1 && $outer !== null && ($outer[0]->items[$outer[1]] ?? null) === $group) {
            $next = $outer[0]->items[$outer[1] + 1] ?? null;
        }

        if ($next instanceof Literal && $node->node instanceof CharacterType && $node->node->type === CharacterType::DOT) {
            $items = [$next, ...$context->has('s') ? [] : [new Literal(10, $next->utf)]];
            $class = new Quantified(new CharacterClass(true, ...$items), $node->min, $node->max);

            yield [
                'quantifier.lazyToClass',
                Finding::INFO,
                'the rest is tried after each character: a class that stops at the next one matches the same at once',
                (string) $node,
                self::replace($tree, $modifiers, $place, $class),
                (string) $class,
            ];
        }

        $greedy = new Quantified($node->node, $node->min, $node->max);

        yield [
            'quantifier.uselessLazy',
            Finding::INFO,
            'it matches the same when it is not lazy',
            (string) $node,
            self::replace($tree, $modifiers, $place, $greedy),
            (string) $greedy,
        ];
    }

    /**
     * (?=.*a.*) as (?=.*a): what ends a lookahead need not be repeated past its minimum.
     *
     * @return iterable<array{0: string, 1: Finding::INFO, 2: string, 3: string, 4: Pattern, 5: string}>
     */
    private function shorterLookahead(Pattern $tree, string $modifiers, int $place, Group $node): iterable
    {
        $items = $node->body->branches[0]->items;
        $last = $items[count($items) - 1] ?? null;

        if (count($node->body->branches) !== 1 || !$last instanceof Quantified || $last->min === $last->max || $last->mode === Quantified::POSSESSIVE) {
            return;
        }

        array_pop($items);

        if ($last->min > 0) {
            $items[] = $last->min === 1 ? $last->node : new Quantified($last->node, $last->min, $last->min);
        }

        if ($items === []) {
            return;
        }

        $shorter = new Group($node->kind, new Alternation(new Sequence(...$items)));

        yield [
            'lookaround.repeat',
            Finding::INFO,
            'a lookahead only looks whether its end is there: how often it repeats changes nothing',
            (string) $node,
            self::replace($tree, $modifiers, $place, $shorter),
            (string) $shorter,
        ];
    }
}
