<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function count;
use function sprintf;

/**
 * Repeats that do nothing, nothing at all, or keep only their last capture.
 */
final class Quantifiers implements NodeRule
{
    public function codes(): array
    {
        return ['group.quantifiedCapture', 'quantifier.assertion', 'quantifier.emptyRepeat', 'quantifier.lazyAtEnd', 'quantifier.redundant', 'quantifier.zero'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if (!$node instanceof Quantified) {
            return;
        }

        $this->assertion($node, $check);
        $this->needless($node, $check);

        if ($node->max === null || $node->max > 1) {
            $this->capture($node, $check);
            $this->empty($node, $check);
        }

        $this->lazyAtEnd($node, $check);
    }

    /**
     * (?=a)+, \b?.
     */
    private function assertion(Quantified $quantified, Check $check): void
    {
        $node = $quantified->node;

        if ($node instanceof Assertion || ($node instanceof Group && $node->isAssertion())) {
            $check->report(
                'quantifier.assertion',
                Finding::WARNING,
                $quantified->min === 0
                    ? 'an assertion that may be skipped checks nothing'
                    : 'an assertion matches no characters: repeating it checks the same thing again',
                (string) $quantified,
                Facts::captures($node) ? null : ($quantified->min === 0 ? '' : (string) $node),
            );
        }
    }

    /**
     * a{1}, a{0}.
     */
    private function needless(Quantified $quantified, Check $check): void
    {
        $node = $quantified->node;

        if ($quantified->min === 1 && $quantified->max === 1 && ($quantified->mode !== Quantified::POSSESSIVE || Facts::isAtom($node))) {
            $check->report('quantifier.redundant', Finding::INFO, '{1} repeats once: it can be left out', (string) $quantified, (string) $node);
        } elseif ($quantified->max === 0 && !Facts::captures($node)) {
            $check->report('quantifier.zero', Finding::WARNING, '{0} repeats no times: the part is skipped, as if it were not there', (string) $quantified, '');
        }
    }

    /**
     * (a|b)+ keeps the last one only.
     */
    private function capture(Quantified $quantified, Check $check): void
    {
        $node = $quantified->node;

        if (!$node instanceof Group || $node->kind !== Group::CAPTURING) {
            return;
        }

        $items = $node->body->branches[0]->items;
        $atom = count($node->body->branches) === 1 && count($items) === 1 && Facts::isAtom($items[0])
            ? $items[0]
            : new Group(Group::NON_CAPTURING, $node->body);
        $inner = new Quantified($atom, $quantified->min, $quantified->max, $quantified->mode);
        $fix = $node->name === null ? '(' . $inner . ')' : '(?<' . $node->name . '>' . $inner . ')';
        $check->report(
            'group.quantifiedCapture',
            Finding::INFO,
            sprintf('group %s is repeated: it keeps only what the last repetition matched', $node->name ?? (string) $node->number),
            (string) $quantified,
            $fix,
        );
    }

    /**
     * (a*)+.
     */
    private function empty(Quantified $quantified, Check $check): void
    {
        $node = $quantified->node;

        if (!Facts::canBeEmpty($node)) {
            return;
        }

        // (?:[^"\\\\]*+|\\\\.)*: a run in a branch, which PCRE stops by itself; ReDoS is looked for on its own
        $run = $node instanceof Group && (count($node->body->branches) > 1 || count($node->body->branches[0]->items) > 1);
        $check->report(
            'quantifier.emptyRepeat',
            $run ? Finding::INFO : Finding::WARNING,
            'repeats a part that can match nothing: the repeat adds nothing, and can make matching slow',
            (string) $quantified,
        );
    }

    /**
     * a+? with nothing after it.
     */
    private function lazyAtEnd(Quantified $quantified, Check $check): void
    {
        $node = $quantified->node;
        $lazy = $quantified->mode === Quantified::LAZY && !$check->context->has('U')
            || $quantified->mode === Quantified::GREEDY && $check->context->has('U') && $quantified->min !== $quantified->max;

        if ($lazy && !$check->context->inLookaround && !$check->scope->calls && $check->context->atEnd()) {
            $check->report(
                'quantifier.lazyAtEnd',
                Finding::WARNING,
                'a lazy repeat at the end of the pattern always takes as little as it can: '
                    . match ($quantified->min) {
                        0 => 'nothing',
                        1 => 'one repetition',
                        default => $quantified->min . ' repetitions',
                    },
                (string) $quantified,
                Facts::captures($node) ? null : match ($quantified->min) {
                    0 => '',
                    1 => (string) $node,
                    default => (string) new Quantified($node, $quantified->min, $quantified->min),
                },
            );
        }
    }
}
