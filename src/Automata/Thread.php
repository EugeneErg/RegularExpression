<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use function count;

/**
 * One of the ways a match may go on.
 *
 * @internal
 */
final readonly class Thread
{
    /**
     * @param int $at the instruction it is at
     * @param int $loops the loops whose iteration has not taken a character yet, as bits
     * @param array<int, int> $positions by slot: 2n and 2n + 1 are the start and the end of group n, -n where it was
     *                                   entered and not left yet
     * @param list<self>|null $inside the ways inside the atomic group it is at
     */
    public function __construct(public int $at, public int $loops = 0, public array $positions = [], public array|null $inside = null)
    {
    }

    /**
     * @param list<self> $threads
     */
    public static function keys(array $threads): string
    {
        return implode(',', array_map(static fn (self $thread): string => $thread->key(), $threads));
    }

    /**
     * @param array<int, int> $positions
     * @param array<int, int> $names
     *
     * @return array<int, int>
     */
    public static function rename(array $positions, array &$names): array
    {
        foreach ($positions as $slot => $position) {
            $positions[$slot] = $names[$position] ??= count($names);
        }

        return $positions;
    }

    /**
     * The same way without positions: what it matches does not depend on them.
     */
    public function plain(): self
    {
        return new self($this->at, $this->loops, [], $this->inside === null ? null : array_map(static fn (self $thread): self => $thread->plain(), $this->inside));
    }

    public function highest(): int
    {
        return max([-1, ...array_values($this->positions), ...array_map(static fn (self $thread): int => $thread->highest(), $this->inside ?? [])]);
    }

    public function key(): string
    {
        $key = $this->at . ($this->loops === 0 ? '' : '.' . $this->loops);

        foreach ($this->positions as $slot => $position) {
            $key .= ' ' . $slot . '=' . $position;
        }

        return $this->inside === null ? $key : $key . '(' . self::keys($this->inside) . ')';
    }

    /**
     * @param array<int, int> $names
     */
    public function renamed(array &$names): self
    {
        $positions = self::rename($this->positions, $names);

        if ($this->inside === null) {
            return new self($this->at, $this->loops, $positions);
        }

        $inside = [];

        foreach ($this->inside as $thread) {
            $inside[] = $thread->renamed($names);
        }

        return new self($this->at, $this->loops, $positions, $inside);
    }
}
