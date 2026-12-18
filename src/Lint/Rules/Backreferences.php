<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function is_int;
use function sprintf;

/**
 * \1 before group 1: a reference to a group that has not matched.
 */
final class Backreferences implements NodeRule
{
    public function codes(): array
    {
        return ['backreference.unset'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Backreference) {
            $this->backreference($node, $check->context->repeated, $check);
        }
    }

    /**
     * \1 before group 1: an unset group matches nothing.
     */
    private function backreference(Backreference $reference, bool $repeated, Check $check): void
    {
        if ($repeated || $check->scope->calls) {
            return;
        }

        $numbers = is_int($reference->group) ? [$reference->group] : ($check->scope->names[$reference->group] ?? []);

        if ($numbers === []) {
            return;
        }

        foreach ($numbers as $number) {
            if (isset($check->scope->opened[$number])) {
                return;
            }
        }

        $check->report(
            'backreference.unset',
            Finding::WARNING,
            sprintf('refers to group %s, which has not matched yet here: this never matches', is_int($reference->group) ? $reference->group : '"' . $reference->group . '"'),
            (string) $reference,
        );
    }
}
