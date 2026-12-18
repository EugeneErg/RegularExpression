<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use function count;
use function intdiv;
use function mb_chr;
use function mb_convert_case;
use function mb_ord;
use function mb_strlen;
use function mb_strtoupper;
use function usort;

use const MB_CASE_FOLD_SIMPLE;

/**
 * The characters ECMA-262 takes as one under the i flag: with u, those of one simple case folding; without
 * u, those of one upper case, where a character beyond ASCII is never taken as an ASCII one.
 *
 * @internal
 */
final class CaseFolding
{
    /**
     * the last code point with a case.
     */
    private const LAST = 0x1FFFF;

    /**
     * @var array<string, list<list<int>>>
     */
    private static array $orbits = [];

    /**
     * The set with every character added that ECMA-262 matches as one of its own under i.
     *
     * @param list<array{int, int}> $set
     *
     * @return list<array{int, int}>
     */
    public static function close(array $set, bool $unicode): array
    {
        $added = [];

        foreach (self::orbits($unicode) as $orbit) {
            foreach ($orbit as $codePoint) {
                if (self::has($set, $codePoint)) {
                    foreach ($orbit as $other) {
                        $added[] = [$other, $other];
                    }

                    break;
                }
            }
        }

        return $added === [] ? $set : CodePoints::union($set, $added);
    }

    /**
     * @param list<array{int, int}> $set
     */
    public static function has(array $set, int $codePoint): bool
    {
        $low = 0;
        $high = count($set) - 1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);

            if ($codePoint < $set[$middle][0]) {
                $high = $middle - 1;
            } elseif ($codePoint > $set[$middle][1]) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * The groups of two or more characters that are one under i.
     *
     * @return list<list<int>>
     */
    private static function orbits(bool $unicode): array
    {
        $key = $unicode ? 'u' : '';

        if (isset(self::$orbits[$key])) {
            return self::$orbits[$key];
        }

        $groups = [];
        $last = $unicode ? self::LAST : 0xFFFF;

        for ($codePoint = 0; $codePoint <= $last; ++$codePoint) {
            if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
                continue;
            }

            $groups[self::canonical($codePoint, $unicode)][] = $codePoint;
        }

        $orbits = [];

        foreach ($groups as $members) {
            if (count($members) > 1) {
                $orbits[] = $members;
            }
        }

        usort($orbits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return self::$orbits[$key] = $orbits;
    }

    /**
     * Canonicalize(ch) of ECMA-262, 22.2.2.7.3.
     */
    private static function canonical(int $codePoint, bool $unicode): int
    {
        $character = mb_chr($codePoint, 'UTF-8');

        if ($unicode) {
            return mb_ord(mb_convert_case($character, MB_CASE_FOLD_SIMPLE, 'UTF-8'), 'UTF-8');
        }

        $upper = mb_strtoupper($character, 'UTF-8');

        if (mb_strlen($upper, 'UTF-8') !== 1) {
            return $codePoint;
        }

        $result = mb_ord($upper, 'UTF-8');

        return $codePoint >= 128 && $result < 128 ? $codePoint : $result;
    }
}
