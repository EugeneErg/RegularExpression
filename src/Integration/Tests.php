<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_filter;
use function array_slice;
use function count;
use function in_array;
use function preg_match;
use function sprintf;

/**
 * Patterns that make a test which is none: preg_match('{[0-9]*}', $text), asked only whether it matches.
 *
 * @internal
 */
final class Tests
{
    /**
     * the steps given to the proof.
     */
    private const STEPS = 10_000;

    /**
     * subjects a pattern that matches everything matches.
     */
    private const SUBJECTS = ['', 'a', "\n", '0 b', "!\n!"];

    /**
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}> message, kind and severity
     */
    public static function of(string $call, string $pattern): array
    {
        try {
            $regex = RegularExpression::fromPattern($pattern);

            // preg_match('//u', $text): whether the text is UTF-8
            if (!self::asksForUtf8($regex) && self::always($regex)) {
                return [[sprintf('%s: matches every string, so %s() tells nothing: it can match an empty part of any text.', Checks::shown($pattern), $call), 'test.always', Finding::WARNING]];
            }

            if (self::half($regex)) {
                return [[sprintf('%s: ^ binds the first branch only and $ the last one only, so %s() takes a text that starts with one or ends with the other: group them, ^(?:…|…)$.', Checks::shown($pattern), $call), 'anchor.alternation', Finding::WARNING]];
            }
        } catch (RegularExpressionException) {
            // said as it is
        }

        return [];
    }

    /**
     * With u, nothing or any characters: //u, /^.*$/su. The match fails when the text is not UTF-8, which is what is asked.
     */
    private static function asksForUtf8(RegularExpression $regex): bool
    {
        $branches = $regex->syntaxTree()->body->branches;
        $items = array_filter($branches[0]->items, static fn (SyntaxNode $item): bool => !$item instanceof Assertion
            && !($item instanceof Quantified && $item->node instanceof CharacterType && $item->node->type === CharacterType::DOT)
            && (string) $item !== '(?:)');

        return $regex->isUtf() && count($branches) === 1 && $items === [];
    }

    private static function always(RegularExpression $regex): bool
    {
        foreach (self::SUBJECTS as $subject) {
            if (@preg_match((string) $regex, $subject) !== 1) {
                return false;
            }
        }

        // no text is without a match
        // with x a comment can end the pattern: a line break closes it
        $none = new RegularExpression('\\A(?!(?s:.*)(?:' . $regex->pattern . (str_contains($regex->modifiers, 'x') ? "\n" : '') . '))', $regex->modifiers);

        return (new Comparer(self::STEPS))->disjoint($none, $none)->holds === true;
    }

    /**
     * ^admin|root$: two words, each bound at one end.
     */
    private static function half(RegularExpression $regex): bool
    {
        $branches = $regex->syntaxTree()->body->branches;

        if (count($branches) !== 2 || str_contains($regex->modifiers, 'm')) {
            return false;
        }

        [$first, $second] = [$branches[0]->items, $branches[1]->items];
        [$start, $end] = [$first[0] ?? null, $second[count($second) - 1] ?? null];

        return $start instanceof Assertion && in_array($start->text, ['^', '\\A'], true)
            && $end instanceof Assertion && in_array($end->text, ['$', '\\z', '\\Z'], true)
            && self::word(array_slice($first, 1)) && self::word(array_slice($second, 0, -1))
            && (string) new Sequence(...array_slice($first, 1)) !== (string) new Sequence(...array_slice($second, 0, -1));
    }

    /**
     * A text: letters and digits, not marks to look for at an end.
     *
     * @param array<SyntaxNode> $items
     */
    private static function word(array $items): bool
    {
        return $items !== []
            && array_filter($items, static fn (SyntaxNode $item): bool => $item instanceof Assertion) === []
            && array_filter($items, static fn (SyntaxNode $item): bool => $item instanceof Literal && preg_match('{^\\w$}D', $item->value()) === 1) !== [];
    }
}
