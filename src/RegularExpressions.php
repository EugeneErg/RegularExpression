<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use InvalidArgumentException;

use function count;
use function is_array;
use function is_callable;
use function is_string;

/**
 * Several patterns applied one after another, as preg_replace() does with an array of patterns:
 * each to what the ones before it made.
 *
 *     $cleanup = new RegularExpressions(
 *         RegularExpression::fromPattern('/\s+/'),
 *         RegularExpression::fromPattern('/^ | $/'),
 *     );
 *     $cleanup->replace('  a   b  ', [' ', '']);   // "a b"
 */
final readonly class RegularExpressions
{
    /**
     * @var list<RegularExpression>
     */
    public array $items;

    public function __construct(RegularExpression ...$regularExpressions)
    {
        $this->items = array_values($regularExpressions);
    }

    /**
     * @template S of string|array<array-key, string>
     *
     * @param S $subject one string, or several: their keys are kept
     * @param callable(MatchResult): string|list<callable(MatchResult): string|string>|string $replacement
     *                                                                                                     one for all the patterns, or one for each
     * @param int $limit the most replacements of each pattern in each subject, -1 for all
     *
     * @param-out int $count how many were made
     *
     * @return (S is string ? string : array<array-key, string>)
     *
     * @throws InvalidArgumentException not one replacement for each pattern
     * @throws RegularExpressionException
     */
    public function replace(string|array $subject, string|callable|array $replacement, int $limit = -1, int|null &$count = null): string|array
    {
        if (is_array($replacement) && !is_callable($replacement) && count($replacement) !== count($this->items)) {
            throw new InvalidArgumentException(count($this->items) . ' replacements are needed, ' . count($replacement) . ' are given.');
        }

        $count = 0;
        $result = $subject;

        foreach ($this->items as $index => $regularExpression) {
            $each = is_array($replacement) && !is_callable($replacement) ? $replacement[$index] ?? null : $replacement;

            if (!is_string($each) && !is_callable($each)) {
                throw new InvalidArgumentException('Replacement ' . $index . ' is neither a string nor a callable.');
            }

            $result = $regularExpression->replace($result, $each, $limit, $made);
            $count += $made;
        }

        return $result;
    }
}
