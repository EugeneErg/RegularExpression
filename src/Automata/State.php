<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

/**
 * Where all the programs are, between two characters of a subject.
 *
 * @internal
 */
final readonly class State
{
    /**
     * a newline may be any.
     */
    public const FREE = 0;

    /**
     * the newline just taken is the last character.
     */
    public const MUST_END = 1;

    /**
     * it is not.
     */
    public const MUST_GO_ON = 2;

    /**
     * the search has not started.
     */
    public const BEFORE = 0;

    /**
     * it starts here.
     */
    public const SEARCH = 1;

    public const AFTER = 2;

    /**
     * it starts here after an empty match: only here, and not empty.
     */
    public const AGAIN = 3;

    /**
     * @param list<Side> $sides
     * @param array<string, Promise> $promises
     */
    public function __construct(
        public array $sides,
        public array $promises = [],
        public bool $afterNewline = false,
        public bool $afterWord = false,
        public int $rule = self::FREE,
        public int $phase = self::SEARCH,
        public bool $atStart = true,
    ) {
    }

    public function in(int $phase): self
    {
        return new self($this->sides, $this->promises, $this->afterNewline, $this->afterWord, $this->rule, $phase, $this->atStart);
    }

    public function key(): string
    {
        return implode('/', array_map(static fn (Side $side): string => $side->key(), $this->sides))
            . '#' . implode(';', array_keys($this->promises))
            . '#' . (int) $this->afterNewline . (int) $this->afterWord . $this->rule . $this->phase . (int) $this->atStart;
    }
}
