<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\PosixClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Text\Utf8;

use function array_slice;
use function chr;
use function in_array;
use function max;
use function min;
use function preg_match;
use function str_contains;

/**
 * What can be told of nodes by themselves, for the linter's rules and the optimizer: whether a node is
 * one character, captures, can be empty, has case; the characters it starts and ends with; the
 * intervals of a class.
 *
 * @internal
 */
final class Facts
{
    /**
     * the characters that cannot be seen: spaces, controls and format characters, and the Hangul
     * fillers; the linter reports them, the optimizer writes them escaped.
     */
    public const INVISIBLE = '\\p{Z}\\p{Cc}\\p{Cf}\\x{115F}\\x{1160}\\x{3164}\\x{FFA0}';

    public const TYPE_ASCII = [
        'd' => [[0x30, 0x39]],
        'w' => [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]],
        's' => [[0x09, 0x0D], [0x20, 0x20]],
        'h' => [[0x09, 0x09], [0x20, 0x20]],
        'v' => [[0x0A, 0x0D]],
    ];

    /**
     * character types that are one character and can stand in a class.
     */
    public const CLASS_TYPES = ['d', 'D', 's', 'S', 'w', 'W', 'h', 'H', 'v', 'V'];

    /**
     * What a part of a run is made of, or null if it cannot be in a run.
     */
    public static function runKey(SyntaxNode $node): string|null
    {
        if ($node instanceof Quantified) {
            $exact = $node->min === $node->max;

            return ($node->mode === Quantified::GREEDY || $exact) && self::isCharacter($node->node) ? (string) $node->node : null;
        }

        return self::isCharacter($node) ? (string) $node : null;
    }

    /**
     * @param list<SyntaxNode> $run
     *
     * @return array{SyntaxNode, int<0, max>, int<0, max>|null}
     */
    public static function merge(array $run): array
    {
        $min = 0;
        $max = 0;
        $atom = $run[0] instanceof Quantified ? $run[0]->node : $run[0];

        foreach ($run as $item) {
            [$low, $high] = $item instanceof Quantified ? [$item->min, $item->max] : [1, 1];
            $min += $low;
            $max = $max === null || $high === null ? null : $max + $high;
        }

        return [$atom, $min, $max];
    }

    public static function captures(SyntaxNode $node): bool
    {
        return Walker::any($node, static fn (SyntaxNode|ClassItem $item): bool => $item instanceof Group && $item->kind === Group::CAPTURING);
    }

    /**
     * One character, whatever matches it: a, \d, [a-z], \p{L}, the dot.
     */
    public static function isCharacter(SyntaxNode $node): bool
    {
        return $node instanceof Literal || $node instanceof CharacterClass || $node instanceof UnicodeProperty
            || ($node instanceof CharacterType && (in_array($node->type, self::CLASS_TYPES, true) || $node->type === CharacterType::DOT || $node->type === 'N'));
    }

    /**
     * A part that a quantifier can follow without a group.
     */
    public static function isAtom(SyntaxNode $node): bool
    {
        return self::isCharacter($node) || $node instanceof Group || $node instanceof Backreference || $node instanceof Subroutine
            || ($node instanceof CharacterType && $node->type !== 'C');
    }

    /**
     * The class without the members its other members already match, and those members.
     *
     * @return array{CharacterClass, list<string>}
     */
    public static function withoutDuplicates(CharacterClass $class, bool $caseless): array
    {
        $kept = $class->items;
        $removed = [];

        // from the last: of two equal members, the first one stays
        foreach (array_reverse($class->items, true) as $index => $item) {
            $others = $kept;
            unset($others[$index]);

            if (self::covered($item, $others, $caseless)) {
                unset($kept[$index]);
                array_unshift($removed, $item->toClassString());
            }
        }

        return [$removed === [] ? $class : new CharacterClass($class->negative, ...$kept), $removed];
    }

    public static function hasMultibyte(string $bytes, bool $atEnd = false): bool
    {
        return preg_match(
            '{(?:[\\xC2-\\xDF][\\x80-\\xBF]|[\\xE0-\\xEF][\\x80-\\xBF]{2}|[\\xF0-\\xF4][\\x80-\\xBF]{3})' . ($atEnd ? '\\z' : '') . '}',
            $bytes,
        ) === 1;
    }

    /**
     * @param list<array{int, int}> $intervals
     */
    public static function contains(array $intervals, int $from, int $to): bool
    {
        // grow the covered part from $from while some interval goes on from it
        $next = $from;

        do {
            $grown = false;

            foreach ($intervals as [$low, $high]) {
                if ($low <= $next && $high >= $next) {
                    $next = $high + 1;
                    $grown = true;
                }
            }
        } while ($grown && $next <= $to);

        return $next > $to;
    }

    public static function hasCase(Alternation $body, bool $utf): bool
    {
        return Walker::any($body, static function (SyntaxNode|ClassItem $node) use ($utf): bool {
            return match (true) {
                $node instanceof Literal => self::isCased($node->codePoint, $utf),
                $node instanceof Range => $node->from->codePoint <= 0x7A && $node->to->codePoint >= 0x41
                    || ($utf && $node->to->codePoint >= 0xAA),
                $node instanceof Backreference, $node instanceof UnicodeProperty, $node instanceof PosixClass => true,
                default => false,
            };
        });
    }

    public static function isCased(int $codePoint, bool $utf): bool
    {
        if ($codePoint < 0x80 || !$utf) {
            return $codePoint >= 0x41 && $codePoint <= 0x5A || $codePoint >= 0x61 && $codePoint <= 0x7A;
        }

        $char = Utf8::chr($codePoint);

        return Utf8::isCased($char);
    }

    public static function calls(Alternation $body): bool
    {
        return Walker::any($body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Subroutine
            || ($node instanceof Group && $node->kind === Group::BRANCH_RESET)
            || ($node instanceof Conditional && $node->condition === 'DEFINE')
            || ($node instanceof OptionSetting && str_contains($node->on, 'J'))
            || ($node instanceof Group && str_contains($node->on, 'J')));
    }

    /**
     * Whether the part can match without taking a character, as its own structure says.
     */
    public static function canBeEmpty(SyntaxNode $node): bool
    {
        if (Walker::any($node, static fn (SyntaxNode|ClassItem $item): bool => $item instanceof Backreference || $item instanceof Subroutine
            || $item instanceof Assertion || ($item instanceof Group && $item->isAssertion()) || $item instanceof Conditional)) {
            return false;
        }

        return $node->getMinLength() === 0;
    }

    /**
     * @param list<array{Sequence, int}> $path
     */
    public static function consumesBefore(array $path): bool
    {
        foreach ($path as [$sequence, $index]) {
            foreach (array_slice($sequence->items, 0, $index) as $item) {
                if ($item->getMinLength() > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{Sequence, int}> $path
     */
    public static function consumesAfter(array $path): bool
    {
        foreach ($path as [$sequence, $index]) {
            foreach (array_slice($sequence->items, $index + 1) as $item) {
                if ($item->getMinLength() > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function isAlphanumeric(int $codePoint): bool
    {
        return $codePoint >= 0x30 && $codePoint <= 0x39 || $codePoint >= 0x41 && $codePoint <= 0x5A || $codePoint >= 0x61 && $codePoint <= 0x7A;
    }

    public static function range(int $from, int $to): string
    {
        return $from === $to ? chr($from) : chr($from) . '-' . chr($to);
    }

    /**
     * @param array<int, ClassItem> $others
     */
    public static function covered(ClassItem $item, array $others, bool $caseless): bool
    {
        if (!$item instanceof Literal && !$item instanceof Range) {
            foreach ($others as $other) {
                if ($other === $item) {
                    return true;
                }
            }

            return false;
        }

        $intervals = [];

        foreach ($others as $other) {
            foreach (self::intervals($other, $caseless) as $interval) {
                $intervals[] = $interval;
            }
        }

        [$from, $to] = $item instanceof Literal ? [$item->codePoint, $item->codePoint] : [$item->from->codePoint, $item->to->codePoint];

        return self::contains($intervals, $from, $to);
    }

    /**
     * The characters a member surely matches, as ranges of code points; letters in both cases
     * in a caseless class.
     *
     * @return list<array{int, int}>
     */
    public static function intervals(ClassItem $item, bool $caseless): array
    {
        $intervals = match (true) {
            $item instanceof Literal => [[$item->codePoint, $item->codePoint]],
            $item instanceof Range => [[$item->from->codePoint, $item->to->codePoint]],
            $item instanceof CharacterType => self::TYPE_ASCII[$item->type] ?? [],
            default => [],
        };

        if (!$caseless) {
            return $intervals;
        }

        foreach ($intervals as [$from, $to]) {
            foreach ([[0x41, 0x5A, 0x20], [0x61, 0x7A, -0x20]] as [$low, $high, $shift]) {
                if ($from <= $high && $to >= $low) {
                    $intervals[] = [max($from, $low) + $shift, min($to, $high) + $shift];
                }
            }
        }

        return $intervals;
    }

    /**
     * The one character a part surely starts with, when it is a plain character: a, a+, a{2}.
     */
    public static function firstCharacter(SyntaxNode|null $node): SyntaxNode|null
    {
        if ($node instanceof Quantified && $node->min > 0) {
            $node = $node->node;
        }

        return $node instanceof Literal ? $node : null;
    }

    public static function lastCharacter(SyntaxNode|null $node): SyntaxNode|null
    {
        return self::firstCharacter($node);
    }
}
