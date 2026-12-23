<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\CharacterSets;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function in_array;
use function sprintf;

/**
 * Two neighbours that cannot both match: a*+a, (?=a)b, a\bb, $a, a^.
 */
final class Neighbours implements NodeRule
{
    public function codes(): array
    {
        return ['anchor.impossible', 'anchor.impossibleBoundary', 'quantifier.possessiveImpossible', 'lookaround.impossible'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        $parent = $check->context->parent();

        if ($parent instanceof Sequence && !$node instanceof OptionSetting && !$check->scope->calls) {
            $this->neighbours($parent->items, $check->context->positions[count($check->context->positions) - 1][1], $check);
        }
    }

    /**
     * Two neighbours that cannot both match: a*+a, (?=a)b, a\bb, $a, a^.
     *
     * @param list<SyntaxNode> $items
     */
    private function neighbours(array $items, int $index, Check $check): void
    {
        $item = $items[$index];
        $next = Facts::firstCharacter($items[$index + 1] ?? null);
        $previous = Facts::lastCharacter($items[$index - 1] ?? null);

        if ($item instanceof Quantified && $next instanceof Literal) {
            $this->possessive($item, $next, $check);
        } elseif ($item instanceof Group) {
            if (in_array($item->kind, [Group::LOOKAHEAD, Group::NEGATIVE_LOOKAHEAD], true) && $next instanceof Literal) {
                $this->lookaheadAgainst($item, $next, $check);
            } elseif (in_array($item->kind, [Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND], true) && $previous instanceof Literal) {
                $this->lookbehindAgainst($item, $previous, $check);
            }
        } elseif ($item instanceof Assertion) {
            if (in_array($item->text, ['\\b', '\\B'], true) && $previous instanceof Literal && $next instanceof Literal) {
                $this->boundary($item, $previous, $next, $check);
            } elseif (!$check->scope->newlines) {
                $this->lineAnchor($item, $previous, $next, $check);
            }
        }
    }

    private function possessive(Quantified $repeat, Literal $next, Check $check): void
    {
        // a*+a: the repeat takes every a and gives none back
        if ($repeat->mode === Quantified::POSSESSIVE && $repeat->max === null
            && Facts::isCharacter($repeat->node)
            && CharacterSets::surelyMatches($repeat->node, $next->codePoint, $check->context->has('i'), $check->context->has('s'))) {
            $check->report(
                'quantifier.possessiveImpossible',
                Finding::WARNING,
                sprintf('%s takes every %s and gives none back, so nothing is left for what follows: this never matches', $repeat, $next),
                (string) $repeat,
            );
        }
    }

    private function boundary(Assertion $item, Literal $previous, Literal $next, Check $check): void
    {
        $word = [CharacterSets::isWord($previous->codePoint), CharacterSets::isWord($next->codePoint)];
        $known = (CharacterSets::isWord($previous->codePoint) || CharacterSets::isNonWord($previous->codePoint))
            && (CharacterSets::isWord($next->codePoint) || CharacterSets::isNonWord($next->codePoint));

        if ($known && ($item->text === '\\b') === ($word[0] === $word[1])) {
            $check->report(
                'anchor.impossibleBoundary',
                Finding::WARNING,
                sprintf('%s between %s and %s is never true: this never matches', $item->text, $previous, $next),
                (string) $item,
            );
        }
    }

    private function lineAnchor(Assertion $item, SyntaxNode|null $previous, SyntaxNode|null $next, Check $check): void
    {
        // without m, ^ and $ with D are the rule about the whole subject's
        if (in_array($item->text, ['$', '\\Z'], true) && !($item->text === '$' && $check->scope->dollarEndOnly && !$check->context->has('m'))
            && $next instanceof Literal && !CharacterSets::isLineBreak($next->codePoint)) {
            $check->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the end of a line, but %s comes after it here: this never matches', $item->text, $next),
                (string) $item,
            );
        } elseif ($item->text === '^' && $check->context->has('m') && $previous instanceof Literal && !CharacterSets::isLineBreak($previous->codePoint)) {
            $check->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('^ is the start of a line, but %s comes before it here: this never matches', $previous),
                (string) $item,
            );
        }
    }

    private function lookaheadAgainst(Group $lookahead, Literal $next, Check $check): void
    {
        $branches = $lookahead->body->branches;

        if ($lookahead->kind === Group::LOOKAHEAD) {
            foreach ($branches as $branch) {
                $first = Facts::firstCharacter($branch->items[0] ?? null);

                if (!$first instanceof Literal || !CharacterSets::surelyMisses($first, $next->codePoint, $check->context->has('i'))) {
                    return;
                }
            }

            $message = sprintf('%s wants another character than the %s that follows: this never matches', $lookahead, $next);
        } else {
            $hit = false;

            foreach ($branches as $branch) {
                $hit = $hit || (count($branch->items) === 1 && Facts::isCharacter($branch->items[0])
                    && CharacterSets::surelyMatches($branch->items[0], $next->codePoint, $check->context->has('i'), $check->context->has('s')));
            }

            if (!$hit) {
                return;
            }

            $message = sprintf('%s forbids the %s that follows: this never matches', $lookahead, $next);
        }

        $check->report('lookaround.impossible', Finding::WARNING, $message, (string) $lookahead);
    }

    private function lookbehindAgainst(Group $lookbehind, Literal $previous, Check $check): void
    {
        $branches = $lookbehind->body->branches;

        if ($lookbehind->kind === Group::LOOKBEHIND) {
            foreach ($branches as $branch) {
                $last = Facts::lastCharacter($branch->items[count($branch->items) - 1] ?? null);

                if (!$last instanceof Literal || !CharacterSets::surelyMisses($last, $previous->codePoint, $check->context->has('i'))) {
                    return;
                }
            }

            $message = sprintf('%s wants another character than the %s before it: this never matches', $lookbehind, $previous);
        } else {
            $hit = false;

            foreach ($branches as $branch) {
                $hit = $hit || (count($branch->items) === 1 && Facts::isCharacter($branch->items[0])
                    && CharacterSets::surelyMatches($branch->items[0], $previous->codePoint, $check->context->has('i'), $check->context->has('s')));
            }

            if (!$hit) {
                return;
            }

            $message = sprintf('%s forbids the %s before it: this never matches', $lookbehind, $previous);
        }

        $check->report('lookaround.impossible', Finding::WARNING, $message, (string) $lookbehind);
    }
}
