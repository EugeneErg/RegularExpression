<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function array_map;
use function chr;
use function count;
use function implode;
use function max;
use function mb_chr;
use function mb_strlen;
use function min;
use function preg_last_error_msg;
use function preg_match_all;
use function range;
use function strlen;
use function substr;
use function substr_count;
use function usort;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;

/**
 * The characters a construct of one character takes, asked of PCRE itself: the construct is run over
 * every code point (every byte without u), so what PCRE does with i, s, its Unicode tables and its
 * version is what the set holds. Sets are sorted lists of [first, last] ranges.
 *
 * @internal
 */
final class CodePoints
{
    public const MAX = 0x10FFFF;

    private const SURROGATES = [0xD800, 0xDFFF];

    private const CHUNK = 0x8000;

    /**
     * The general categories a set may be written with, by group: those PCRE's tables give, so a set is
     * written with one only where it holds every character PCRE puts in it. Unassigned, private use and
     * surrogates are left out: engines on other Unicode versions disagree most there.
     */
    private const CATEGORIES = [
        'L' => ['Lu', 'Ll', 'Lt', 'Lm', 'Lo'],
        'M' => ['Mn', 'Mc', 'Me'],
        'N' => ['Nd', 'Nl', 'No'],
        'P' => ['Pc', 'Pd', 'Ps', 'Pe', 'Pi', 'Pf', 'Po'],
        'S' => ['Sm', 'Sc', 'Sk', 'So'],
        'Z' => ['Zs', 'Zl', 'Zp'],
        'C' => ['Cc', 'Cf'],
    ];

    /**
     * the most ranges written out beside the categories.
     */
    private const REST = 16;

    /**
     * @var array<string, list<array{int, int}>>
     */
    private static array $cache = [];

    /**
     * @var array<int, string>|null
     */
    private static array|null $chunks = null;

    private static string|null $bytes = null;

    /**
     * The code points (bytes without $utf) the construct matches, as one character.
     *
     * @param string $construct PCRE syntax that takes one character: a class, \w, ., a letter
     * @param string $flags i and s as they hold where the construct stands
     * @param bool $ucp \d, \w and \s are Unicode ones, as PHP's u makes them; false: ASCII, as with (*UTF) alone
     *
     * @return list<array{int, int}>
     */
    public static function of(string $construct, bool $utf, string $flags, bool $ucp = true): array
    {
        $key = ($utf ? ($ucp ? 'u' : 'c') : '') . $flags . "\0" . $construct;

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $pattern = (string) new RegularExpression(($utf && !$ucp ? '(*UTF)' : '') . '(?:' . $construct . ')++', ($utf && $ucp ? 'u' : '') . $flags);
        $set = [];

        foreach ($utf ? self::chunks() : [0 => self::bytes()] as $start => $subject) {
            if (preg_match_all($pattern, $subject, $runs, PREG_SET_ORDER|PREG_OFFSET_CAPTURE) === false) {
                throw new RegularExpressionException('Cannot list the characters of ' . $construct . ': ' . preg_last_error_msg(), 0);
            }

            // the code point at a byte of the subject, counted on from the run before
            $code = $start;
            $byte = 0;

            foreach ($runs as $run) {
                [$text, $offset] = $run[0];
                $code += $utf ? mb_strlen(substr($subject, $byte, $offset - $byte), 'UTF-8') : $offset - $byte;
                $length = $utf ? mb_strlen($text, 'UTF-8') : strlen($text);
                $set[] = [$code, $code + $length - 1];
                $code += $length;
                $byte = $offset + strlen($text);
            }
        }

        return self::$cache[$key] = self::normalize($set);
    }

    /**
     * @param list<array{int, int}> $set
     *
     * @return list<array{int, int}>
     */
    public static function complement(array $set, int $max = self::MAX): array
    {
        $result = [];
        $next = 0;

        foreach ($set as [$first, $last]) {
            if ($first > $next) {
                $result[] = [$next, $first - 1];
            }

            $next = $last + 1;
        }

        if ($next <= $max) {
            $result[] = [$next, $max];
        }

        return self::normalize($result);
    }

    /**
     * @param list<array{int, int}> $set
     */
    public static function highest(array $set): int
    {
        return $set === [] ? -1 : $set[count($set) - 1][1];
    }

    /**
     * @param list<array{int, int}> $set
     * @param list<array{int, int}> $other
     *
     * @return list<array{int, int}>
     */
    public static function union(array $set, array $other): array
    {
        return self::normalize([...$set, ...$other]);
    }

    /**
     * @param list<array{int, int}> $set
     * @param list<array{int, int}> $part
     */
    public static function contains(array $set, array $part): bool
    {
        return self::minus($part, $set) === [];
    }

    /**
     * @param list<array{int, int}> $set
     * @param list<array{int, int}> $taken
     *
     * @return list<array{int, int}>
     */
    public static function minus(array $set, array $taken): array
    {
        $result = [];
        $index = 0;
        $count = count($taken);

        foreach ($set as [$first, $last]) {
            while ($index < $count && $taken[$index][1] < $first) {
                ++$index;
            }

            $at = $first;

            for ($next = $index; $next < $count && $taken[$next][0] <= $last; ++$next) {
                if ($taken[$next][0] > $at) {
                    $result[] = [$at, $taken[$next][0] - 1];
                }

                $at = max($at, $taken[$next][1] + 1);
            }

            if ($at <= $last) {
                $result[] = [$at, $last];
            }
        }

        return self::normalize($result);
    }

    /**
     * The set as short as it goes: a Unicode property and what is left beside it, \d or \w where it is
     * exactly that, one character, or the shorter of a class and a negated class.
     *
     * @param list<array{int, int}> $set
     * @param bool $properties a property may be used: the pattern is UTF-8
     * @param Notation $notation the syntax: ECMA-262 with the u flag, unless told
     */
    public static function write(array $set, bool $properties = true, Notation $notation = new EcmaNotation()): string
    {
        if ($set === []) {
            return $notation->none();
        }

        if ($set === [[0, self::MAX]]) {
            return '[\\s\\S]';
        }

        foreach ($notation->escapes() as $escape => $same) {
            if ($set === $same) {
                return $escape;
            }
        }

        if (count($set) === 1 && $set[0][0] === $set[0][1]) {
            return $notation->character($set[0][0], false);
        }

        $complement = self::complement($set);
        $written = [
            '[' . self::body($set, $notation) . ']',
            '[^' . self::body($complement, $notation) . ']',
        ];

        if ($properties) {
            $members = $notation->members();
            $written[] = $members === null ? self::withCategories($set, '', $notation) : self::withMembers($set, '', $members, $notation);
            $written[] = $members === null ? self::withCategories($complement, '^', $notation) : self::withMembers($complement, '^', $members, $notation);
        }

        // the shortest; of two alike, the one with fewer ranges
        $best = $written[0];

        foreach ($written as $one) {
            if ($one !== null && mb_strlen($one, 'UTF-8') < mb_strlen($best, 'UTF-8')) {
                $best = $one;
            }
        }

        return $best;
    }

    /**
     * The ranges as the inside of a class.
     *
     * @param list<array{int, int}> $set
     */
    public static function body(array $set, Notation $notation = new EcmaNotation()): string
    {
        $parts = [];

        foreach ($set as [$first, $last]) {
            $parts[] = match (true) {
                $first === $last => $notation->character($first, true),
                $first + 1 === $last => $notation->character($first, true) . $notation->character($last, true),
                default => $notation->character($first, true) . '-' . $notation->character($last, true),
            };
        }

        return implode('', $parts);
    }

    /**
     * The set as the named sets it holds whole and the ranges left beside them.
     *
     * @param list<array{int, int}> $set
     * @param array<string, list<array{int, int}>> $members
     */
    private static function withMembers(array $set, string $negation, array $members, Notation $notation): string|null
    {
        $written = '';
        $rest = $set;

        foreach ($members as $name => $characters) {
            if (self::contains($set, $characters)) {
                $left = self::minus($rest, $characters);

                if ($left !== $rest) {
                    $written .= $name;
                    $rest = $left;
                }
            }
        }

        return $written === '' ? null : '[' . $negation . $written . self::body($rest, $notation) . ']';
    }

    /**
     * The set as the general categories it holds whole and the few ranges left beside them.
     *
     * @param list<array{int, int}> $set
     */
    private static function withCategories(array $set, string $negation, Notation $notation): string|null
    {
        $written = [];
        $rest = $set;

        foreach (self::CATEGORIES as $group => $categories) {
            $whole = [];

            foreach ($categories as $category) {
                $characters = self::of('\\p{' . $category . '}', true, '');

                if ($characters !== [] && self::contains($set, $characters)) {
                    $whole[] = $category;
                    $rest = self::minus($rest, $characters);
                }
            }

            // C is only a part of its group here: \p{C} would take the unassigned too
            $written[] = count($whole) === count($categories) && $group !== 'C' ? '\\p{' . $group . '}' : implode('', array_map(static fn (string $category): string => '\\p{' . $category . '}', $whole));
        }

        $properties = implode('', $written);

        if ($properties === '' || count($rest) > self::REST) {
            return null;
        }

        if ($rest === [] && substr_count($properties, '\\p') === 1) {
            return $negation === '' ? $properties : '\\P' . substr($properties, 2);
        }

        return '[' . $negation . $properties . self::body($rest, $notation) . ']';
    }

    /**
     * @param list<array{int, int}> $set
     *
     * @return list<array{int, int}>
     */
    private static function normalize(array $set): array
    {
        usort($set, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $result = [];

        foreach ($set as [$first, $last]) {
            $previous = count($result) - 1;

            // the surrogates are no characters of a string: a set that holds both sides holds them too
            if ($previous >= 0 && $result[$previous][1] === self::SURROGATES[0] - 1 && $first === self::SURROGATES[1] + 1) {
                $result[$previous] = [$result[$previous][0], $last];

                continue;
            }

            if ($previous >= 0 && $first <= $result[$previous][1] + 1) {
                $result[$previous] = [$result[$previous][0], max($result[$previous][1], $last)];

                continue;
            }

            $result[] = [$first, $last];
        }

        return $result;
    }

    /**
     * Every code point but the surrogates, in pieces keyed by their first one: short subjects keep
     * each run short.
     *
     * @return array<int, string>
     */
    private static function chunks(): array
    {
        if (self::$chunks === null) {
            $chunks = self::pieces(0, self::SURROGATES[0] - 1) + self::pieces(self::SURROGATES[1] + 1, self::MAX);
            self::$chunks = $chunks;
        }

        return self::$chunks;
    }

    /**
     * @return array<int, string>
     */
    private static function pieces(int $first, int $last): array
    {
        $pieces = [];

        for ($start = $first; $start <= $last; $start += self::CHUNK) {
            $characters = [];

            for ($codePoint = $start; $codePoint <= min($last, $start + self::CHUNK - 1); ++$codePoint) {
                $characters[] = mb_chr($codePoint, 'UTF-8');
            }

            $pieces[$start] = implode('', $characters);
        }

        return $pieces;
    }

    private static function bytes(): string
    {
        return self::$bytes ??= implode('', array_map(chr(...), range(0, 255)));
    }
}
