<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function implode;
use function max;
use function min;
use function sprintf;

/**
 * [A-z]: a range across letters, digits and punctuation, likely a mistake.
 */
final class SuspiciousRanges implements NodeRule
{
    public function codes(): array
    {
        return ['class.suspiciousRange'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof CharacterClass) {
            $this->suspiciousRanges($node, $check);
        }
    }

    /**
     * [A-z]: the range takes [ \ ] ^ _ ` as well.
     */
    private function suspiciousRanges(CharacterClass $class, Check $check): void
    {
        foreach ($class->items as $item) {
            if (!$item instanceof Range) {
                continue;
            }

            [$from, $to] = [$item->from->codePoint, $item->to->codePoint];

            if (!Facts::isAlphanumeric($from) || !Facts::isAlphanumeric($to)
                || ($to < 0x3A || $from > 0x40) && ($to < 0x5B || $from > 0x60)) {
                continue;
            }

            $pieces = [];

            foreach ([[0x30, 0x39], [0x41, 0x5A], [0x61, 0x7A]] as [$low, $high]) {
                if ($from <= $high && $to >= $low) {
                    $pieces[] = Facts::range(max($from, $low), min($to, $high));
                }
            }

            $check->report(
                'class.suspiciousRange',
                Finding::WARNING,
                sprintf('the range %s takes the punctuation between letters and digits too', $item->toClassString()),
                $item->toClassString(),
                implode('', $pieces),
            );
        }
    }
}
