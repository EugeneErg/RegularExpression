<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function in_array;
use function sprintf;

/**
 * ^ after a character, or \z before one: an anchor that never holds.
 */
final class Anchors implements NodeRule
{
    public function codes(): array
    {
        return ['anchor.impossible'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Assertion) {
            $this->assertion($node, $check->context->positions, $check->context->inLookaround, $check);
        }
    }

    /**
     * ^ after a character, or \z before one: never true.
     *
     * @param list<array{Sequence, int}> $path
     */
    private function assertion(Assertion $assertion, array $path, bool $lookaround, Check $check): void
    {
        if ($lookaround || $check->scope->calls) {
            return;
        }

        $start = in_array($assertion->text, ['\\A', '\\G'], true) || ($assertion->text === '^' && !$check->context->has('m'));
        $end = $assertion->text === '\\z' || ($assertion->text === '$' && $check->scope->dollarEndOnly && !$check->context->has('m'));

        if ($start && Facts::consumesBefore($path)) {
            $check->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the start of the subject, but characters must come before it here: this never matches', $assertion->text),
                (string) $assertion,
            );
        } elseif ($end && Facts::consumesAfter($path)) {
            $check->report(
                'anchor.impossible',
                Finding::WARNING,
                sprintf('%s is the end of the subject, but characters must come after it here: this never matches', $assertion->text),
                (string) $assertion,
            );
        }
    }
}
