<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

/**
 * One step of a Program.
 *
 * @internal
 */
final readonly class Instruction
{
    /**
     * @param int $kind one of Program's
     * @param int $next what comes after it
     * @param int $value the set of CHAR, the slot of SAVE, the kind of ASSERT, the lookaround of LOOK, the body of
     *                   ATOMIC, the loop of ENTER and AGAIN
     * @param int $exit what comes after the loop of AGAIN
     * @param bool $wanted whether the lookaround of LOOK must match
     * @param list<int> $ways the ways of SPLIT, in the order they are tried
     */
    public function __construct(
        public int $kind,
        public int $next = 0,
        public int $value = 0,
        public int $exit = 0,
        public bool $wanted = true,
        public array $ways = [],
    ) {
    }
}
