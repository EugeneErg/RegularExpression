<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Text;

use function array_slice;
use function chr;
use function count;
use function function_exists;
use function implode;
use function max;
use function mb_strtolower;
use function mb_strtoupper;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function str_split;
use function strlen;
use function strtolower;
use function strtoupper;

use const PREG_SPLIT_NO_EMPTY;

/**
 * UTF-8 with PCRE alone, so that the library needs no mbstring: only the case of letters beyond
 * ASCII takes mb_strtoupper(), from mbstring or symfony/polyfill-mbstring, where there is one.
 *
 * @internal
 */
final class Utf8
{
    public static function isValid(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    /**
     * The characters of the text; its bytes when it is not UTF-8.
     *
     * @return list<string>
     */
    public static function characters(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $characters = self::isValid($text) ? preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) : false;

        return $characters === false ? str_split($text) : $characters;
    }

    /**
     * The length in characters; in bytes when the text is not UTF-8.
     *
     * @return int<0, max>
     */
    public static function length(string $text): int
    {
        return self::isValid($text) ? max(0, (int) preg_match_all('/./su', $text)) : strlen($text);
    }

    public static function substring(string $text, int $start, int|null $length = null): string
    {
        return implode('', array_slice(self::characters($text), $start, $length));
    }

    /**
     * The code point of the first character: its first byte when it is not UTF-8.
     */
    public static function ord(string $character): int
    {
        $first = $character === '' ? 0 : ord($character[0]);
        [$size, $code] = match (true) {
            $first < 0x80 => [1, $first],
            $first >= 0xF0 => [4, $first&0x07],
            $first >= 0xE0 => [3, $first&0x0F],
            $first >= 0xC0 => [2, $first&0x1F],
            default => [1, $first],
        };

        if ($size > 1 && strlen($character) < $size) {
            return $first;
        }

        for ($i = 1; $i < $size; ++$i) {
            $code = ($code << 6)|(ord($character[$i])&0x3F);
        }

        return $code;
    }

    public static function chr(int $code): string
    {
        return match (true) {
            $code < 0x80 => chr($code),
            $code < 0x800 => chr(0xC0|($code >> 6)) . chr(0x80|($code&0x3F)),
            $code < 0x10000 => chr(0xE0|($code >> 12)) . chr(0x80|(($code >> 6)&0x3F)) . chr(0x80|($code&0x3F)),
            default => chr(0xF0|($code >> 18)) . chr(0x80|(($code >> 12)&0x3F)) . chr(0x80|(($code >> 6)&0x3F)) . chr(0x80|($code&0x3F)),
        };
    }

    /**
     * ISO-8859-1 bytes as UTF-8: each byte is the code point.
     */
    public static function fromLatin1(string $bytes): string
    {
        $text = '';

        foreach (str_split($bytes) as $byte) {
            $text .= self::chr(ord($byte));
        }

        return $text;
    }

    /**
     * The bytes fromLatin1() was given.
     */
    public static function toLatin1(string $text): string
    {
        $bytes = '';

        foreach (self::characters($text) as $character) {
            $bytes .= chr(self::ord($character));
        }

        return $bytes;
    }

    /**
     * A letter of either case, as Unicode says: what a caseless pattern can match in another case.
     */
    public static function isCased(string $character): bool
    {
        return preg_match('/^[\\p{Lu}\\p{Ll}\\p{Lt}]$/u', $character) === 1;
    }

    /**
     * The other case of a character: by mbstring where it is installed, else for ASCII only.
     */
    public static function otherCase(string $character, bool $utf): string
    {
        $mb = $utf && function_exists('mb_strtoupper');
        $upper = $mb ? mb_strtoupper($character, 'UTF-8') : strtoupper($character);

        $other = $upper !== $character ? $upper : ($mb ? mb_strtolower($character, 'UTF-8') : strtolower($character));

        // ß is SS in upper case: two characters, which a caseless ß does not match
        return self::count($other) === 1 ? $other : $character;
    }

    public static function count(string $text): int
    {
        return count(self::characters($text));
    }
}
