<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use function is_int;

/**
 * A call of a group's pattern: (?R) for the whole pattern, (?1), (?&name), and since PCRE2 10.47
 * (?1(2,<name>)), which gives back the values of the listed groups.
 * Relative calls are resolved to numbers. Its length is not worked out: 0 to unlimited.
 */
final readonly class Subroutine implements SyntaxNode
{
    /**
     * @param int|string $group 0 for the whole pattern, a number or a name
     * @param list<int|string> $returns the groups whose values the call gives back
     */
    public function __construct(public int|string $group, public array $returns = [])
    {
    }

    public function __toString(): string
    {
        $returns = $this->returns === [] ? '' : '(' . self::groupList($this->returns) . ')';

        return match (true) {
            $this->group === 0 => '(?R' . $returns . ')',
            is_int($this->group) => '(?' . $this->group . $returns . ')',
            default => '(?&' . $this->group . $returns . ')',
        };
    }

    /**
     * Groups as in a list: 1,<name>.
     *
     * @param list<int|string> $groups
     */
    public static function groupList(array $groups): string
    {
        return implode(',', array_map(
            static fn (int|string $group): string => is_int($group) ? (string) $group : '<' . $group . '>',
            $groups,
        ));
    }

    public function getMinLength(): int
    {
        return 0;
    }

    public function getMaxLength(): int|null
    {
        return null;
    }
}
