<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function sprintf;

/**
 * (): a capturing group that can only capture an empty string.
 */
final class EmptyCapture implements NodeRule
{
    public function codes(): array
    {
        return ['group.emptyCapture'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Group && $node->kind === Group::CAPTURING && !$check->scope->conditions && $node->body->getMaxLength() === 0) {
            $check->report(
                'group.emptyCapture',
                Finding::INFO,
                sprintf('group %s can only capture an empty string', $node->name ?? (string) $node->number),
                (string) $node,
            );
        }
    }
}
