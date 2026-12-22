<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

/**
 * A guess about characters still to come: these threads of a side will match, or will not.
 *
 * @internal
 */
final readonly class Promise
{
    /**
     * @param list<Thread> $threads
     */
    public function __construct(public bool $matches, public int $side, public array $threads)
    {
    }

    public function key(): string
    {
        return ($this->matches ? '+' : '-') . $this->side . ':' . Thread::keys($this->threads);
    }
}
