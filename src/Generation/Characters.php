<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Text\Utf8;

use function count;
use function mb_ord;
use function ord;
use function strlen;

/**
 * The characters strings are made of: those a class, a type or a property allows, and which of them is
 * the plainest. Taken first from printable ASCII and the white space characters, then, when a part allows
 * none of them, from all of Latin-1, in UTF mode from the Basic Multilingual Plane and the planes after it.
 *
 * @internal
 */
final class Characters
{
    /**
     * the most characters kept for one part.
     */
    private const SAMPLE = 256;

    /**
     * the most parts kept.
     */
    private const CACHE = 2000;

    /**
     * @var array<string, list<string>> the characters a part allows, by its regex
     */
    private static array $known = [];

    /**
     * The characters a part allows, from printable ASCII first.
     *
     * @param string $part a class, a type, a property or the dot, as written
     * @param string $flags the modifiers it is under
     *
     * @return list<string>
     */
    public static function allowed(string $part, string $flags): array
    {
        $regex = "\x01\\A(?:" . $part . ")\\z\x01" . $flags;

        if (isset(self::$known[$regex])) {
            return self::$known[$regex];
        }

        if (count(self::$known) >= self::CACHE) {
            self::$known = [];
        }

        $characters = self::filter($regex, self::basic());

        foreach (self::more(str_contains($flags, 'u')) as $range) {
            if ($characters !== []) {
                break;
            }

            $characters = self::filter($regex, $range);
        }

        return self::$known[$regex] = $characters;
    }

    /**
     * Printable ASCII and the white space characters.
     *
     * @return list<string>
     */
    public static function basic(): array
    {
        static $characters = null;

        return $characters ??= array_map(chr(...), [...range(0x09, 0x0D), ...range(0x20, 0x7E)]);
    }

    /**
     * Where to look next: all the bytes; in UTF mode the two-byte characters (Latin, Greek,
     * Cyrillic, Hebrew, Arabic …), then the rest of the Basic Multilingual Plane, then the
     * supplementary planes.
     *
     * @return list<list<string>>
     */
    public static function more(bool $utf): array
    {
        static $bytes = null, $unicode = null;

        if (!$utf) {
            return $bytes ??= [array_map(chr(...), range(0x00, 0xFF))];
        }

        return $unicode ??= [
            self::ofCodes([...range(0x00, 0x08), ...range(0x0E, 0x1F), ...range(0x7F, 0x7FF)]),
            self::ofCodes([...range(0x800, 0xD7FF), ...range(0xE000, 0xFFFD)]),
            // the supplementary planes in use: historic scripts, emoji, CJK extensions, tags
            self::ofCodes([...range(0x10000, 0x3134F), ...range(0xE0000, 0xE01EF)]),
        ];
    }

    /**
     * The character a person reads most easily: a small letter, a capital, a digit, other printable
     * ASCII, a space, then a small letter, a letter and a digit beyond ASCII; the lowest of them.
     *
     * @param non-empty-list<string> $characters
     */
    public static function plainest(array $characters): string
    {
        $best = $characters[0];
        $bestKey = [9, 0];

        foreach ($characters as $character) {
            $single = strlen($character) === 1;
            $rank = match (true) {
                $single && $character >= 'a' && $character <= 'z' => 0,
                $single && $character >= 'A' && $character <= 'Z' => 1,
                $single && $character >= '0' && $character <= '9' => 2,
                $single && $character > ' ' && $character < "\x7F" => 3,
                $character === ' ' => 4,
                preg_match('{^\\p{Ll}$}u', $character) === 1 => 5,
                preg_match('{^\\p{L}$}u', $character) === 1 => 6,
                preg_match('{^\\p{N}$}u', $character) === 1 => 7,
                default => 8,
            };
            // the lowest code point of a rank: the same character whatever order the characters came in
            $key = [$rank, $single ? ord($character) : mb_ord($character, 'UTF-8')];

            if ($key < $bestKey) {
                [$best, $bestKey] = [$character, $key];
            }
        }

        return $best;
    }

    /**
     * The characters the regex matches; when there are many, an even sample of them.
     *
     * @param list<string> $characters
     *
     * @return list<string>
     */
    private static function filter(string $regex, array $characters): array
    {
        $result = array_values(array_filter($characters, static fn (string $char): bool => @preg_match($regex, $char) === 1));
        $count = count($result);

        if ($count <= self::SAMPLE) {
            return $result;
        }

        $sample = [];

        for ($i = 0; $i < self::SAMPLE; ++$i) {
            $sample[] = $result[intdiv($i * $count, self::SAMPLE)];
        }

        return $sample;
    }

    /**
     * @param list<int> $codes
     *
     * @return list<string>
     */
    private static function ofCodes(array $codes): array
    {
        return array_map(static fn (int $code): string => Utf8::chr($code), $codes);
    }
}
