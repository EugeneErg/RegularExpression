<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use function chr;
use function dechex;
use function mb_chr;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtoupper;

/**
 * How a syntax writes characters and sets of them: each syntax says what it has otherwise than ECMA-262.
 *
 * @internal
 */
abstract class Notation
{
    protected const string SPECIAL = '\\^$.*+?()[]{}|/';

    protected const string SPECIAL_IN_CLASS = '\\]^-[';

    /**
     * The sets a class may name, the widest first; null: the general categories, as \p{Lu}.
     *
     * @return array<string, list<array{int, int}>>|null
     */
    abstract public function members(): array|null;

    /**
     * One code point, escaped where the syntax needs it or where it is not seen.
     */
    public function character(int $codePoint, bool $inClass): string
    {
        $escapes = [0x09 => '\\t', 0x0A => '\\n', 0x0B => '\\v', 0x0C => '\\f', 0x0D => '\\r'];

        if (isset($escapes[$codePoint])) {
            return $escapes[$codePoint];
        }

        if ($codePoint < 0x20 || $codePoint === 0x7F) {
            return sprintf('\\x%02X', $codePoint);
        }

        if ($codePoint < 0x7F) {
            $character = chr($codePoint);

            return str_contains($inClass ? static::SPECIAL_IN_CLASS : static::SPECIAL, $character) ? '\\' . $character : $character;
        }

        if ($codePoint > 0xFFFF || $codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
            return $this->escape($codePoint);
        }

        $character = mb_chr($codePoint, 'UTF-8');

        // letters, digits, punctuation and symbols as they are; spaces, marks and the invisible escaped
        return preg_match('{^[\\p{L}\\p{N}\\p{P}\\p{S}]$}u', $character) === 1 ? $character : $this->escape($codePoint);
    }

    /**
     * The escapes that are a set of their own.
     *
     * @return array<string, list<array{int, int}>>
     */
    public function escapes(): array
    {
        $digits = [[0x30, 0x39]];
        $word = [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]];

        return ['\\d' => $digits, '\\w' => $word, '\\D' => CodePoints::complement($digits), '\\W' => CodePoints::complement($word)];
    }

    /**
     * What matches no character.
     */
    public function none(): string
    {
        return '[]';
    }

    protected function escape(int $codePoint): string
    {
        return $codePoint > 0xFFFF ? '\\u{' . strtoupper(dechex($codePoint)) . '}' : sprintf('\\u%04X', $codePoint);
    }
}
