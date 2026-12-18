<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_map;
use function array_slice;
use function count;
use function implode;
use function sprintf;
use function strlen;

/**
 * Repeats written shorter: \d\d\d\d becomes \d{4}, a{1} becomes a, a{0} goes.
 */
final class Quantifiers implements NodePass
{
    /**
     * @param list<SyntaxNode> $items
     */
    private static function mergeRuns(array $items, Step $step): Sequence
    {
        $result = [];
        $count = count($items);

        for ($start = 0; $start < $count; $start = $end) {
            $key = Facts::runKey($items[$start]);
            $end = $start + 1;

            while ($key !== null && $end < $count && Facts::runKey($items[$end]) === $key) {
                ++$end;
            }

            $run = array_slice($items, $start, $end - $start);
            $quantified = false;

            foreach ($run as $item) {
                $quantified = $quantified || $item instanceof Quantified;
            }

            [$atom, $min, $max] = Facts::merge($run);
            $merged = $min === 1 && $max === 1 ? $atom : new Quantified($atom, $min, $max);
            $text = implode('', array_map(strval(...), $run));

            // \s\s+ is no longer than \s{2,}
            if (count($run) < 2 || (!$quantified && count($run) < 4) || strlen((string) $merged) >= strlen($text)) {
                foreach ($run as $item) {
                    $result[] = $item;
                }

                continue;
            }

            $step->change(sprintf('%s becomes %s', $text, $merged));
            $result[] = $merged;
        }

        return new Sequence(...$result);
    }

    public function name(): string
    {
        return 'quantifiers';
    }

    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode|null
    {
        if ($node instanceof Sequence) {
            return self::mergeRuns($node->items, $step);
        }

        if (!$node instanceof Quantified || Facts::captures($node->node)) {
            return $node;
        }

        if ($node->max === 0) {
            $step->change(sprintf('%s, repeated no times, is left out', $node));

            return null;
        }

        if ($node->min === 1 && $node->max === 1 && ($node->mode !== Quantified::POSSESSIVE || Facts::isCharacter($node->node))) {
            $step->change(sprintf('%s becomes %s', $node, $node->node));

            return $node->node;
        }

        return $node;
    }
}
