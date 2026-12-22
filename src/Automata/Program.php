<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

/**
 * A pattern as instructions of a backtracking matcher, tried in PCRE's order.
 *
 * @internal
 */
final class Program
{
    /**
     * [CHAR, set, next]: a character of the set.
     */
    public const CHAR = 0;

    /**
     * [SPLIT, [next, …]]: these ways, in order.
     */
    public const SPLIT = 1;

    /**
     * [SAVE, slot, next]: the position into a slot.
     */
    public const SAVE = 2;

    /**
     * [ASSERT, kind, next]: a condition on the characters around.
     */
    public const ASSERT = 3;

    /**
     * [LOOK, id, wanted, next]: a lookaround.
     */
    public const LOOK = 4;

    /**
     * [ATOMIC, body, next]: the first way through the body only.
     */
    public const ATOMIC = 5;

    /**
     * [ENTER, loop, next]: an iteration of a loop whose body may match nothing starts.
     */
    public const ENTER = 6;

    /**
     * [AGAIN, loop, again, exit]: it ends; one that took no character is the last.
     */
    public const AGAIN = 7;

    /**
     * [ACCEPT].
     */
    public const ACCEPT = 8;

    public const START = 0;

    public const LINE_START = 1;

    public const END = 2;

    public const END_OR_LAST_NEWLINE = 3;

    public const LINE_END = 4;

    public const BOUNDARY = 5;

    public const NOT_BOUNDARY = 6;

    public const OFFSET = 7;

    public const WORD_START = 8;

    public const WORD_END = 9;

    /**
     * \w and \b are Unicode ones: the u modifier, not (*UTF) alone.
     */
    public bool $ucp = true;

    /**
     * @var list<Instruction>
     */
    public array $code = [];

    /**
     * @var list<list<array{int, int}>> the sets of characters CHAR refers to
     */
    public array $sets = [];

    /**
     * @var list<array{bool, int}> the lookarounds: whether it looks behind, and where its body starts
     */
    public array $looks = [];

    /**
     * @var array<int, true> the kinds of ASSERT in use
     */
    public array $asserts = [];

    public int $loops = 0;

    /**
     * where matching at one position starts.
     */
    public int $start = 0;

    /**
     * where the search starts: at this position, then at the next ones.
     */
    public int $search = 0;

    /**
     * @var array<int, string|null> the names of the groups by number
     */
    public array $groups = [];

    /**
     * An instruction written before what it goes to was known.
     */
    public function replace(int $at, Instruction $instruction): void
    {
        $this->code = array_values(array_replace($this->code, [$at => $instruction]));
    }
}
