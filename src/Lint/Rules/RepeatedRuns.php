<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_map;
use function array_slice;
use function count;
use function implode;
use function strlen;

/**
 * aa*, a{2}a{3}: repeats of one thing side by side, one repeat.
 */
final class RepeatedRuns implements NodeRule
{
    public function codes(): array
    {
        return ['quantifier.mergeable'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Sequence) {
            $this->repeatedRuns($node, $check);
        }
    }

    /**
     * \d\d\d\d, a a*: one part repeated.
     */
    private function repeatedRuns(Sequence $sequence, Check $check): void
    {
        $items = $sequence->items;
        $count = count($items);

        for ($start = 0; $start < $count; $start = $end) {
            $key = Facts::runKey($items[$start]);
            $end = $start + 1;

            if ($key === null) {
                continue;
            }

            $quantified = $items[$start] instanceof Quantified;

            while ($end < $count && Facts::runKey($items[$end]) === $key) {
                $quantified = $quantified || $items[$end] instanceof Quantified;
                ++$end;
            }

            $length = $end - $start;

            if ($length < 2 || (!$quantified && $length < 4)) {
                continue;
            }

            $run = array_slice($items, $start, $length);
            [$atom, $min, $max] = Facts::merge($run);
            $merged = (string) ($min === 1 && $max === 1 ? $atom : new Quantified($atom, $min, $max));
            $text = implode('', array_map(strval(...), $run));

            // \s\s+ is no longer than \s{2,}
            if (strlen($merged) >= strlen($text)) {
                continue;
            }

            $check->report(
                'quantifier.mergeable',
                Finding::INFO,
                'one part repeated in a row: a single quantifier says it shorter',
                $text,
                $merged,
            );
        }
    }
}
