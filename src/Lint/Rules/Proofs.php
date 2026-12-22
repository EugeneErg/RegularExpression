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
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Transformer;

use function array_slice;
use function count;

/**
 * What a proof over every subject shows, however far apart in the pattern the reasons are: a pattern
 * that matches nothing, a branch or a lookaround that can go with nothing changed, a group that is
 * always empty. What is beyond proof is left alone.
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
        return ['pattern.impossible', 'alternation.redundant', 'lookaround.redundant', 'group.alwaysEmpty'];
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

                foreach ($this->without($tree, $regex->modifiers, $place) as [$code, $severity, $message, $part, $shorter]) {
                    if (++$tried > self::PARTS) {
                        return;
                    }

                    if ($comparer->same($regex, new RegularExpression((string) $shorter, $regex->modifiers))->holds !== true) {
                        continue;
                    }

                    if (!$check->scope->reported($part)) {
                        $check->report($code, $severity, $message, $part);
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
     * The pattern without what could be needless in one node: each with the finding if it is.
     *
     * @return iterable<array{string, Finding::INFO|Finding::WARNING, string, string, Pattern}>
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
        } elseif ($node instanceof Group && $node->isAssertion() && $context->parent() instanceof Sequence && !Facts::captures($node->body)) {
            yield [
                'lookaround.redundant',
                Finding::INFO,
                'it changes nothing: whatever the pattern matches without it, it matches with it',
                (string) $node,
                self::replace($tree, $modifiers, $place, null),
            ];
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
}
