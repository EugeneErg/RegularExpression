<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_slice;
use function implode;
use function preg_match;
use function sprintf;
use function strlen;

/**
 * [1-12], \d{1-3}: numbers written where a pattern reads characters.
 */
final class MisreadNumbers implements NodeRule
{
    public function codes(): array
    {
        return ['class.numbers', 'quantifier.asText'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof CharacterClass) {
            $this->class($node, $check);
        } elseif ($node instanceof Sequence) {
            $this->braces($node, $check);
        }
    }

    /**
     * [1-12] is 1 or 2.
     */
    private function class(CharacterClass $class, Check $check): void
    {
        $text = implode('', array_map(static fn ($item): string => $item->toClassString(), $class->items));

        if ($class->negative || preg_match('{^(\\d*)(\\d)-(\\d)(\\d*)$}D', $text, $match) !== 1 || $match[1] === '' && $match[4] === '') {
            return;
        }

        [, $before, $from, $to, $after] = $match;
        $low = (int) ($before . $from);
        $high = (int) ($to . $after);

        // as numbers it has to be a range; as digits it has to say one of them twice, or be odd in another way
        if ($low >= $high || $before !== '' && $before[0] === '0' || strlen($before . $from) > strlen($to . $after)) {
            return;
        }

        $digits = $before . $after;
        $twice = $from === $to || preg_match('{(.).*\\1}', $digits) === 1;

        foreach (str_split($digits) as $digit) {
            // [0-23]: 3 right after 2 would be in the range
            $twice = $twice || $digit >= $from && $digit <= $to || (int) $digit === (int) $to + 1;
        }

        if ($twice || $text === '0-59') {
            $check->report(
                'class.numbers',
                Finding::WARNING,
                sprintf('a class is one character: this one is a digit, not a number from %d to %d', $low, $high),
                (string) $class,
            );
        }
    }

    /**
     * \d{1-3} is a digit and the text {1-3}.
     */
    private function braces(Sequence $sequence, Check $check): void
    {
        foreach ($sequence->items as $index => $item) {
            if (!$item instanceof CharacterType && !$item instanceof CharacterClass && !$item instanceof Group) {
                continue;
            }

            $text = '';

            foreach (array_slice($sequence->items, $index + 1, 12) as $literal) {
                if (!$literal instanceof Literal) {
                    break;
                }

                $text .= $literal->value();
            }

            if (preg_match('/^\\{(\\d{1,3})(?:-|;|\\.\\.?)(\\d{1,3})\\}/', $text, $match) === 1 && (int) $match[1] < (int) $match[2]) {
                $check->report(
                    'quantifier.asText',
                    Finding::WARNING,
                    sprintf('%s after it is text, not a count: a count has a comma', $match[0]),
                    (string) $item,
                    sprintf('%s{%s,%s}', $item, $match[1], $match[2]),
                    $check->at($item),
                );
            }
        }
    }
}
