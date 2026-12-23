<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Syntax\GroupTable;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;

use function is_int;
use function is_string;

/**
 * What the groups of a pattern captured in one walk, by number and by name.
 *
 * @internal
 */
final class Captures
{
    /**
     * @var array<int|string, string> kept apart to be put back when a part is made again
     */
    public array $texts = [];

    /**
     * @var array<int|string, int> where each text starts, in bytes
     */
    private array $offsets = [];

    public function __construct(private readonly GroupTable $groups)
    {
    }

    public function set(Group $group, string $text, int $offset): void
    {
        foreach ([$group->number, $group->name] as $key) {
            if ($key !== null) {
                $this->texts[$key] = $text;
                $this->offsets[$key] = $offset;
            }
        }
    }

    public function has(int|string $group): bool
    {
        return isset($this->texts[$group]);
    }

    /**
     * The text a backreference repeats, null when its group is not set.
     */
    public function text(int|string $group): string|null
    {
        return $this->texts[$this->key($group)] ?? null;
    }

    public function offset(int|string $group): int|null
    {
        return $this->offsets[$this->key($group)] ?? null;
    }

    /**
     * Another text in the place of the one captured.
     */
    public function replace(int|string $group, string $text): void
    {
        $key = $this->key($group);
        $name = is_int($key) ? ($this->groups->first[$key] ?? null)?->name : null;
        $this->texts[$key] = $text;

        if ($name !== null) {
            $this->texts[$name] = $text;
        }
    }

    /**
     * After a call: the texts from before it, but for the groups it gives back, (?1(2,3)).
     *
     * @param array<int|string, string> $before
     * @param list<int|string> $returned
     */
    public function restore(array $before, array $returned): void
    {
        $inner = $this->texts;
        $this->texts = $before;

        foreach ($returned as $group) {
            foreach ([$group, ...(is_string($group) ? $this->groups->names[$group] ?? [] : [])] as $key) {
                if (isset($inner[$key])) {
                    $this->texts[$key] = $inner[$key];
                }
            }
        }
    }

    /**
     * With duplicate names, the first group of the name that is set, as in PCRE.
     */
    private function key(int|string $group): int|string
    {
        if (is_string($group)) {
            foreach ($this->groups->names[$group] ?? [] as $number) {
                if (isset($this->texts[$number])) {
                    return $number;
                }
            }
        }

        return $group;
    }
}
