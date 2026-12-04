<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Analysis;

use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function in_array;

/**
 * What one character of a pattern surely matches. "Surely" is the point: where the mode, the
 * locale or Unicode could change the answer, the answer is no.
 *
 * @internal
 */
final class CharacterSets
{
    /**
     * the ASCII characters each character type matches in every mode and locale.
     */
    private const TYPES = [
        'd' => [[0x30, 0x39]],
        'w' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        's' => [[0x09, 0x0D], [0x20, 0x20]],
        'h' => [[0x09, 0x09], [0x20, 0x20]],
        'v' => [[0x0A, 0x0D]],
    ];

    /**
     * Whether the part, one character, matches the code point whatever the mode.
     *
     * @param bool $dotAll the s mode: the dot matches a line break
     */
    public static function surelyMatches(SyntaxNode|ClassItem $node, int $codePoint, bool $caseless, bool $dotAll): bool
    {
        foreach (self::cases($codePoint, $caseless) as $case) {
            if (!self::matchesExactly($node, $case, $dotAll, $caseless)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the part, one character, cannot match the code point whatever the mode.
     */
    public static function surelyMisses(SyntaxNode|ClassItem $node, int $codePoint, bool $caseless): bool
    {
        if ($node instanceof Literal) {
            foreach (self::cases($codePoint, $caseless) as $case) {
                if ($node->codePoint === $case) {
                    return false;
                }
            }

            // a letter beyond ASCII may have cases we do not know of
            return !$caseless || ($node->codePoint < 0x80 && $codePoint < 0x80);
        }

        return false;
    }

    /**
     * The code point and, in a caseless mode, its other ASCII case.
     *
     * @return list<int>
     */
    public static function cases(int $codePoint, bool $caseless): array
    {
        if (!$caseless) {
            return [$codePoint];
        }

        return match (true) {
            $codePoint >= 0x41 && $codePoint <= 0x5A => [$codePoint, $codePoint + 0x20],
            $codePoint >= 0x61 && $codePoint <= 0x7A => [$codePoint, $codePoint - 0x20],
            default => [$codePoint],
        };
    }

    public static function isWord(int $codePoint): bool
    {
        return self::in(self::TYPES['w'], $codePoint);
    }

    /**
     * An ASCII character that is surely not a word character.
     */
    public static function isNonWord(int $codePoint): bool
    {
        return $codePoint < 0x80 && !self::isWord($codePoint);
    }

    public static function isLineBreak(int $codePoint): bool
    {
        return in_array($codePoint, [0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x2028, 0x2029], true);
    }

    private static function matchesExactly(SyntaxNode|ClassItem $node, int $codePoint, bool $dotAll, bool $caseless): bool
    {
        return match (true) {
            $node instanceof Literal => $node->codePoint === $codePoint
                || ($caseless && in_array($node->codePoint, self::cases($codePoint, true), true)),
            $node instanceof Range => self::rangeMatches($node, $codePoint, $caseless),
            $node instanceof CharacterType => self::typeMatches($node->type, $codePoint, $dotAll),
            $node instanceof CharacterClass => self::classMatches($node, $codePoint, $dotAll, $caseless),
            default => false,
        };
    }

    private static function rangeMatches(Range $range, int $codePoint, bool $caseless): bool
    {
        foreach (self::cases($codePoint, $caseless) as $case) {
            if ($range->from->codePoint <= $case && $range->to->codePoint >= $case) {
                return true;
            }
        }

        return false;
    }

    private static function classMatches(CharacterClass $class, int $codePoint, bool $dotAll, bool $caseless): bool
    {
        if (!$class->negative) {
            foreach ($class->items as $item) {
                if (self::matchesExactly($item, $codePoint, $dotAll, $caseless)) {
                    return true;
                }
            }

            return false;
        }

        // [^…]: only when every member surely misses it
        foreach ($class->items as $item) {
            $misses = match (true) {
                $item instanceof Literal => self::surelyMisses($item, $codePoint, $caseless),
                $item instanceof Range => !$caseless && ($item->from->codePoint > $codePoint || $item->to->codePoint < $codePoint),
                $item instanceof CharacterType => $codePoint < 0x80 && isset(self::TYPES[$item->type]) && !self::in(self::TYPES[$item->type], $codePoint),
                default => false,
            };

            if (!$misses) {
                return false;
            }
        }

        return true;
    }

    private static function typeMatches(string $type, int $codePoint, bool $dotAll): bool
    {
        if ($type === CharacterType::DOT) {
            return $dotAll || !self::isLineBreak($codePoint);
        }

        if ($type === 'N') {
            return !self::isLineBreak($codePoint);
        }

        if (isset(self::TYPES[$type])) {
            return self::in(self::TYPES[$type], $codePoint);
        }

        $lower = strtolower($type);

        // \D, \W, \S, \H, \V: an ASCII character outside what the lower case one matches anywhere
        return $lower !== $type && isset(self::TYPES[$lower]) && $codePoint < 0x80 && !self::in(self::TYPES[$lower], $codePoint);
    }

    /**
     * @param list<array{int, int}> $intervals
     */
    private static function in(array $intervals, int $codePoint): bool
    {
        foreach ($intervals as [$from, $to]) {
            if ($codePoint >= $from && $codePoint <= $to) {
                return true;
            }
        }

        return false;
    }
}
