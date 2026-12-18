<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function implode;
use function sprintf;
use function str_contains;

/**
 * (?i) where i is on already: an option setting that changes nothing.
 */
final class RedundantOptions implements NodeRule
{
    public function codes(): array
    {
        return ['modifier.redundant'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof OptionSetting || $node instanceof Group) {
            $this->redundantOptions($node->on, $node->off, $node->reset, (string) $node, $check);
        }
    }

    /**
     * (?i) when i is on already.
     */
    private function redundantOptions(string $on, string $off, bool $reset, string $text, Check $check): void
    {
        if ($reset) {
            return;
        }

        $state = ['i' => $check->context->has('i'), 'm' => $check->context->has('m'), 's' => $check->context->has('s'), 'U' => $check->context->has('U')];
        $same = [];

        foreach ($state as $letter => $isOn) {
            if (str_contains($on, $letter) && $isOn || str_contains($off, $letter) && !$isOn) {
                $same[] = $letter;
            }
        }

        if ($same !== []) {
            $check->report(
                'modifier.redundant',
                Finding::INFO,
                sprintf('%s sets %s as it already is', $text, implode(', ', $same)),
                $text,
            );
        }
    }
}
