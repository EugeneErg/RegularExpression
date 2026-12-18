<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use function array_map;
use function array_sum;
use function in_array;
use function max;
use function mb_strlen;
use function min;

/**
 * A piece of an ECMA-262 pattern as read: what the reader knows of it, for the writer of PCRE.
 *
 * @internal
 */
final class Term
{
    public const ALTERNATION = 'alternation';

    public const SEQUENCE = 'sequence';

    /**
     * one character of a set.
     */
    public const CHARACTERS = 'characters';

    /**
     * a run of characters as written, matched as they are.
     */
    public const TEXT = 'text';

    public const ASSERTION = 'assertion';

    public const GROUP = 'group';

    public const NON_CAPTURING = 'non-capturing';

    public const LOOKAROUND = 'lookaround';

    public const REPEAT = 'repeat';

    public const BACKREFERENCE = 'backreference';

    /**
     * @var list<array{int, int}>|null a class of characters and ranges, as written
     */
    public array|null $written = null;

    /**
     * @param list<Term> $items
     * @param list<array{int, int}> $set the characters, before i
     * @param string $value the text; the assertion (^ $ \b \B); the lookaround (= ! <= <!); a property as PCRE writes it
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $offset,
        public int $length = 0,
        public array $items = [],
        public array $set = [],
        public bool $negated = false,
        public bool $caseless = false,
        public bool $multiline = false,
        public string $value = '',
        public int $min = 1,
        public int|null $max = 1,
        public bool $lazy = false,
        public int|null $number = null,
        public string|null $name = null,
    ) {
    }

    /**
     * The fewest characters it takes.
     */
    public function minLength(): int
    {
        return match ($this->kind) {
            self::ALTERNATION => $this->items === [] ? 0 : min(array_map(static fn (Term $item): int => $item->minLength(), $this->items)),
            self::SEQUENCE => array_sum(array_map(static fn (Term $item): int => $item->minLength(), $this->items)),
            self::CHARACTERS => 1,
            self::TEXT => mb_strlen($this->value, 'UTF-8'),
            self::GROUP, self::NON_CAPTURING => $this->items[0]->minLength(),
            self::REPEAT => $this->min * $this->items[0]->minLength(),
            default => 0,
        };
    }

    /**
     * The most characters it takes, null when there is no end.
     */
    public function maxLength(): int|null
    {
        switch ($this->kind) {
            case self::ALTERNATION:
            case self::SEQUENCE:
                $lengths = array_map(static fn (Term $item): int|null => $item->maxLength(), $this->items);

                if (in_array(null, $lengths, true)) {
                    return null;
                }

                /** @var list<int> $lengths */
                return $lengths === [] ? 0 : ($this->kind === self::ALTERNATION ? max($lengths) : array_sum($lengths));

            case self::CHARACTERS:
                return 1;

            case self::TEXT:
                return mb_strlen($this->value, 'UTF-8');

            case self::GROUP:
            case self::NON_CAPTURING:
                return $this->items[0]->maxLength();

            case self::REPEAT:
                $one = $this->items[0]->maxLength();

                return $one === null || $this->max === null ? ($one === 0 ? 0 : null) : $one * $this->max;

            case self::BACKREFERENCE:
                return null;

            default:
                return 0;
        }
    }
}
