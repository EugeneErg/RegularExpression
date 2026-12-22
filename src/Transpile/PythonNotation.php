<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

use EugeneErg\RegularExpression\Ecma262\CodePoints;
use EugeneErg\RegularExpression\Ecma262\Notation;

use function sprintf;

/**
 * Characters as Python's re writes them, for str: \d, \w and \s are Unicode ones, and there is no \p.
 *
 * @internal
 */
final class PythonNotation extends Notation
{
    protected const string SPECIAL = '\\^$.*+?()[]{}|';

    // & ~ and | are kept for set operations: a doubled one warns
    protected const string SPECIAL_IN_CLASS = '\\]^-[&~|';

    /**
     * What Python's \w, \d and \s take: str.isalnum() and _, category Nd, str.isspace().
     *
     * @return array<string, list<array{int, int}>>
     */
    public static function sets(): array
    {
        return [
            '\\w' => CodePoints::of('[\\p{L}\\p{N}_]', true, ''),
            '\\d' => CodePoints::of('\\p{Nd}', true, ''),
            '\\s' => CodePoints::of('[\\p{Z}\\x09-\\x0D\\x1C-\\x1F\\x85]', true, ''),
        ];
    }

    public function escapes(): array
    {
        return $this->members();
    }

    public function members(): array
    {
        $sets = self::sets();

        return [
            '\\D' => CodePoints::complement($sets['\\d']),
            '\\S' => CodePoints::complement($sets['\\s']),
            '\\W' => CodePoints::complement($sets['\\w']),
            ...$sets,
        ];
    }

    public function none(): string
    {
        return '(?!)';
    }

    protected function escape(int $codePoint): string
    {
        return sprintf($codePoint > 0xFFFF ? '\\U%08X' : '\\u%04X', $codePoint);
    }
}
