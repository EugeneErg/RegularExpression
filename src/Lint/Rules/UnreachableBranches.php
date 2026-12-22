<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function end;
use function preg_match_all;
use function str_starts_with;
use function strtolower;

/**
 * a|ab at the end: a branch that an earlier one always wins over.
 */
final class UnreachableBranches implements NodeRule
{
    public function codes(): array
    {
        return ['alternation.unreachable'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Alternation && !$check->context->parent() instanceof Conditional
            && !$check->context->inLookaround && !$check->scope->calls && $check->context->atEnd()) {
            $this->unreachableBranches($node, $check);
        }
    }

    /**
     * (?:a|ab) at the end: a always wins, ab is never tried.
     */
    private function unreachableBranches(Alternation $alternation, Check $check): void
    {
        $texts = [];

        foreach ($alternation->branches as $branch) {
            $text = '';

            foreach ($branch->items as $item) {
                if (!$item instanceof Literal || $item->codePoint >= 0x80 && $check->context->has('i')) {
                    $text = null;

                    break;
                }

                $text .= $check->context->has('i') ? strtolower($item->value()) : $item->value();
            }

            foreach ($texts as $earlier) {
                // an empty match is tried again for a longer one by preg_match_all() and preg_replace()
                if ($text !== null && $earlier !== null && $earlier !== '' && $earlier !== $text && str_starts_with($text, $earlier)) {
                    $check->report(
                        'alternation.unreachable',
                        Finding::WARNING,
                        'an earlier branch matches the start of this one, and nothing follows: this branch never matches; put the longer one first',
                        (string) $branch,
                        place: $check->at($branch),
                    );

                    break;
                }
            }

            $texts[] = $text;
        }
    }
}
