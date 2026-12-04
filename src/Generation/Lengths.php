<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use WeakMap;

use function array_key_exists;
use function count;
use function in_array;
use function is_int;

use const PHP_INT_MAX;

/**
 * The fewest and the most characters each part of one pattern can make, closer than the parts
 * say themselves: a subroutine call or a backreference has the lengths of its group, where the
 * parts alone know nothing (0 to no limit).
 *
 * @internal
 */
final class Lengths
{
    /**
     * a length that cannot be made: (a(?1)b) never ends.
     */
    public const IMPOSSIBLE = PHP_INT_MAX >> 2;

    /**
     * @var array<int|string, int> the fewest characters of each group, 0 being the whole pattern
     */
    private array $groupMin = [];

    /**
     * @var array<int, int> the fewest characters any group of each number captures
     */
    private array $capturedMin = [];

    /**
     * @var array<int|string, int<0, max>|null> the most characters of each group worked out so far
     */
    private array $groupMax = [];

    /**
     * @var array<int, int<0, max>|null> the most characters any group of each number captures
     */
    private array $capturedMax = [];

    /**
     * @var WeakMap<SyntaxNode, int<0, max>>
     */
    private WeakMap $minimums;

    /**
     * @var WeakMap<SyntaxNode, int<0, max>|null>
     */
    private WeakMap $maximums;

    /**
     * whether the pattern has (*ACCEPT).
     */
    private bool $accepts;

    /**
     * @var list<int|string> the groups whose most characters are being worked out
     */
    private array $active = [];

    /**
     * @param array<int|string, Group> $groups groups by number and name
     * @param array<string, list<int>> $names the numbers of the groups of each name
     * @param array<int, non-empty-list<Group>> $numbered all the groups of each number: (?|(a)|(bb)) has two
     */
    public function __construct(
        private readonly Alternation $pattern,
        private readonly array $groups,
        private readonly array $names,
        private readonly array $numbered,
    ) {
        $this->minimums = new WeakMap();
        $this->maximums = new WeakMap();
        $this->accepts = self::hasAccept($pattern);
        $targets = [0, ...array_keys($groups)];
        $this->groupMin = array_fill_keys($targets, self::IMPOSSIBLE);
        $this->capturedMin = array_fill_keys(array_keys($numbered), self::IMPOSSIBLE);

        // calls can be recursive: lower the guesses until they hold, each round settles a group at least
        for ($round = 0; $round <= count($targets) + count($numbered); ++$round) {
            $changed = false;
            $this->minimums = new WeakMap();

            foreach ($targets as $target) {
                $length = $this->min($this->body($target));

                if ($length < $this->groupMin[$target]) {
                    $this->groupMin[$target] = $length;
                    $changed = true;
                }
            }

            foreach ($numbered as $number => $list) {
                $length = min(array_map(fn (Group $group): int => $this->min($group->body), $list));

                if ($length < $this->capturedMin[$number]) {
                    $this->capturedMin[$number] = $length;
                    $changed = true;
                }
            }

            if (!$changed) {
                break;
            }
        }

        $this->minimums = new WeakMap();
    }

    /**
     * The lengths of the parts of a pattern, its groups found in it.
     */
    public static function of(Pattern $pattern): self
    {
        $groups = [];
        $names = [];
        $numbered = [];
        $collect = static function (SyntaxNode $node) use (&$collect, &$groups, &$names, &$numbered): void {
            if ($node instanceof Group && $node->number !== null) {
                $groups[$node->number] ??= $node;
                $numbered[$node->number][] = $node;

                if ($node->name !== null) {
                    $groups[$node->name] ??= $node;
                    $names[$node->name][] = $node->number;
                }
            }

            $children = match (true) {
                $node instanceof Alternation => $node->branches,
                $node instanceof Sequence => $node->items,
                $node instanceof Quantified => [$node->node],
                $node instanceof Group => [$node->body],
                $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
                default => [],
            };

            foreach ($children as $child) {
                $collect($child);
            }
        };
        $collect($pattern->body);

        return new self($pattern->body, $groups, $names, $numbered);
    }

    private static function hasAccept(SyntaxNode $node): bool
    {
        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => [$node->body],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::hasAccept($child)) {
                return true;
            }
        }

        return $node instanceof Verb && $node->name === 'ACCEPT';
    }

    private static function add(int $a, int $b): int
    {
        return min(self::IMPOSSIBLE, $a + $b);
    }

    /**
     * @return int<0, max> self::IMPOSSIBLE if no string can be made
     */
    public function min(SyntaxNode $node): int
    {
        if ($this->accepts) {
            // (*ACCEPT) can end a match or a call anywhere: nothing more is sure
            return 0;
        }

        if (isset($this->minimums[$node])) {
            return $this->minimums[$node];
        }

        $result = match (true) {
            $node instanceof Alternation => min(array_map($this->min(...), $node->branches)),
            $node instanceof Sequence => array_reduce($node->items, fn (int $sum, SyntaxNode $item): int => self::add($sum, $this->min($item)), 0),
            $node instanceof Quantified => $this->repeatedMin($node),
            $node instanceof Group => $node->isAssertion() ? 0 : $this->min($node->body),
            $node instanceof Conditional => $node->condition === 'DEFINE' || count($node->body->branches) === 1 ? 0 : $this->min($node->body),
            $node instanceof Subroutine => $this->groupMin[$node->group] ?? 0,
            // an unset group fails the backreference; with several groups of the name, the shortest
            $node instanceof Backreference => min([self::IMPOSSIBLE, ...array_map(fn (int $number): int => $this->capturedMin[$number] ?? 0, $this->numbers($node->group))]),
            default => $node->getMinLength(),
        };
        $length = max(0, $result);
        $this->minimums[$node] = $length;

        return $length;
    }

    /**
     * @return int<0, max>|null null if there is no limit or it is not known
     */
    public function max(SyntaxNode $node): int|null
    {
        if ($this->maximums->offsetExists($node)) {
            return $this->maximums[$node];
        }

        $result = match (true) {
            $node instanceof Alternation => $this->most(array_map($this->max(...), $node->branches)),
            $node instanceof Sequence => $this->sum(array_map($this->max(...), $node->items)),
            $node instanceof Quantified => $this->repeated($node),
            $node instanceof Group => $node->isAssertion() ? 0 : $this->max($node->body),
            $node instanceof Conditional => $node->condition === 'DEFINE' ? 0 : $this->max($node->body),
            $node instanceof Subroutine => $this->groupMax($node->group),
            $node instanceof Backreference => $this->numbers($node->group) === [] ? null : $this->most(array_map($this->capturedMax(...), $this->numbers($node->group))),
            default => $node->getMaxLength(),
        };

        if ($this->active === []) {
            // inside a call the result may stand for a cycle through a group being worked out
            $this->maximums[$node] = $result;
        }

        return $result;
    }

    private function body(int|string $target): SyntaxNode
    {
        return $target === 0 ? $this->pattern : $this->groups[$target]->body;
    }

    /**
     * @return list<int>
     */
    private function numbers(int|string $group): array
    {
        return is_int($group) ? [$group] : ($this->names[$group] ?? []);
    }

    /**
     * @return int<0, max>|null
     */
    private function capturedMax(int $number): int|null
    {
        if (!isset($this->numbered[$number])) {
            return null;
        }

        if (array_key_exists($number, $this->capturedMax)) {
            return $this->capturedMax[$number];
        }

        $key = '#' . $number;

        if (in_array($key, $this->active, true)) {
            return null;
        }

        $this->active[] = $key;
        $result = $this->most(array_map(fn (Group $group): int|null => $this->max($group->body), $this->numbered[$number]));
        array_pop($this->active);
        $this->capturedMax[$number] = $result;

        return $result;
    }

    /**
     * @return int<0, max>|null
     */
    private function groupMax(int|string $target): int|null
    {
        if ($target !== 0 && !isset($this->groups[$target])) {
            return null;
        }

        if (array_key_exists($target, $this->groupMax)) {
            return $this->groupMax[$target];
        }

        if (in_array($target, $this->active, true)) {
            // a group that calls itself has no limit
            return null;
        }

        $this->active[] = $target;
        $result = $this->max($this->body($target));
        array_pop($this->active);
        $this->groupMax[$target] = $result;

        return $result;
    }

    /**
     * @param list<int<0, max>|null> $lengths
     *
     * @return int<0, max>|null
     */
    private function most(array $lengths): int|null
    {
        return in_array(null, $lengths, true) ? null : max([0, ...$lengths]);
    }

    /**
     * @param list<int<0, max>|null> $lengths
     *
     * @return int<0, max>|null
     */
    private function sum(array $lengths): int|null
    {
        if (in_array(null, $lengths, true)) {
            return null;
        }

        $sum = 0;

        foreach ($lengths as $length) {
            $sum += $length;
        }

        return $sum;
    }

    private function repeatedMin(Quantified $quantified): int
    {
        if ($quantified->min === 0) {
            return 0;
        }

        $length = $this->min($quantified->node);

        // no overflow: a{99999}{99999}… is just too long
        return $length > intdiv(self::IMPOSSIBLE, $quantified->min) ? self::IMPOSSIBLE : $quantified->min * $length;
    }

    /**
     * @return int<0, max>|null
     */
    private function repeated(Quantified $quantified): int|null
    {
        $length = $this->max($quantified->node);

        if ($length === 0 || $quantified->max === 0) {
            return 0;
        }

        return $length === null || $quantified->max === null ? null : $length * $quantified->max;
    }
}
