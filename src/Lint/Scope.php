<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;

/**
 * What the rules know of the pattern being linted, the same for all its nodes.
 */
final class Scope
{
    /**
     * @param array<string, list<int>> $names the numbers of the groups of each name
     * @param array<int, true> $opened the groups closed so far in the walk, by number: a reference
     *                                 to a group not among them comes before the group has matched
     * @param list<Finding> $found the findings so far, those of codes left out too
     */
    public function __construct(
        public readonly RegularExpression $regex,
        public readonly Pattern $tree,
        public readonly bool $utf,
        public readonly bool $dollarEndOnly,
        public readonly bool $newlines,
        public readonly bool $conditions,
        public readonly bool $calls,
        public readonly array $names,
        public readonly float $reDoSSeconds,
        public array $opened = [],
        public array $found = [],
    ) {
    }

    /**
     * Whether a finding so far is about this part, or says this.
     */
    public function reported(string $text): bool
    {
        foreach ($this->found as $finding) {
            if ($finding->part === $text || str_contains($finding->message, $text)) {
                return true;
            }
        }

        return false;
    }
}
