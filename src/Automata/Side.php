<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use const JSON_FORCE_OBJECT;
use const JSON_THROW_ON_ERROR;

/**
 * Where one of the programs is.
 *
 * @internal
 */
final readonly class Side
{
    /**
     * @param list<Thread> $threads in the order PCRE would try them
     * @param array<int, int>|null $best the positions of the match found, unless a thread left matches too
     * @param array<int, list<Thread>> $behind the lookbehinds under way
     */
    public function __construct(public array $threads = [], public array|null $best = null, public array $behind = [])
    {
    }

    /**
     * The positions numbered in the order they are met: only which of them are the same matters.
     *
     * @param list<self> $sides
     *
     * @return list<self>
     */
    public static function renamed(array $sides): array
    {
        $names = [];
        $renamed = [];

        foreach ($sides as $side) {
            $threads = array_map(static function (Thread $thread) use (&$names): Thread {
                return $thread->renamed($names);
            }, $side->threads);
            $renamed[] = new self($threads, $side->best === null ? null : Thread::rename($side->best, $names), $side->behind);
        }

        return $renamed;
    }

    public function key(): string
    {
        $key = Thread::keys($this->threads) . '|' . ($this->best === null ? '-' : json_encode($this->best, JSON_THROW_ON_ERROR|JSON_FORCE_OBJECT));

        foreach ($this->behind as $id => $threads) {
            $key .= '|' . $id . ':' . Thread::keys($threads);
        }

        return $key;
    }

    /**
     * the last position in use, -1 for none.
     */
    public function highest(): int
    {
        return max([-1, ...array_values($this->best ?? []), ...array_map(static fn (Thread $thread): int => $thread->highest(), $this->threads)]);
    }
}
