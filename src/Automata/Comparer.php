<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use EugeneErg\RegularExpression\RegularExpression;

use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;
use const PREG_UNMATCHED_AS_NULL;

/**
 * Proves what holds of two patterns for every subject there is, or finds the shortest that refutes it:
 *
 *     $comparer = new Comparer();
 *     $comparer->same($old, $new)->holds;          // true: a rewrite that changes nothing
 *     $comparer->includes($wide, $narrow)->holds;  // true: what $narrow matches, $wide does
 *     $comparer->disjoint($a, $b)->subject;        // a subject both match
 *
 * Both patterns are followed over all subjects at once, in the order PCRE tries things, groups
 * included. Backreferences, recursion, conditions on groups, \X, \K and verbs other than (*FAIL) are
 * beyond it, and so are patterns that take more steps than given: the answer is then unknown.
 *
 * The proof is of what the patterns mean. It does not say PCRE gets there within pcre.backtrack_limit.
 */
final readonly class Comparer
{
    /**
     * @param int $steps the most work before the answer is "unknown"
     */
    public function __construct(private int $steps = 200_000)
    {
    }

    /**
     * Whether both give the same $matches for every subject: preg_match(), preg_match_all(), preg_replace()
     * and preg_split() do the same with either.
     *
     * @param bool $groups false: only the whole match must be the same, not the groups
     */
    public function same(RegularExpression $first, RegularExpression $second, bool $groups = true): Comparison
    {
        $numbered = $groups && $first->syntaxTree()->groups !== $second->syntaxTree()->groups;

        return $this->ask(
            $first,
            $second,
            $groups,
            // groups numbered or named otherwise show in any match
            static fn (array|null $a, array|null $b): bool => $a !== $b || $numbered && $a !== null,
            true,
        );
    }

    /**
     * Whether both find a match in the same subjects, wherever it is.
     */
    public function matchSame(RegularExpression $first, RegularExpression $second): Comparison
    {
        return $this->ask($first, $second, null, static fn (array|null $a, array|null $b): bool => ($a === null) !== ($b === null));
    }

    /**
     * Whether the first finds a match in every subject the second does.
     */
    public function includes(RegularExpression $wide, RegularExpression $narrow): Comparison
    {
        return $this->ask($wide, $narrow, null, static fn (array|null $a, array|null $b): bool => $a === null && $b !== null);
    }

    /**
     * Whether there is no subject that both find a match in.
     */
    public function disjoint(RegularExpression $first, RegularExpression $second): Comparison
    {
        return $this->ask($first, $second, null, static fn (array|null $a, array|null $b): bool => $a !== null && $b !== null);
    }

    /**
     * @param bool|null $groups null: only whether there is a match
     * @param callable(array<int, int>|null, array<int, int>|null): bool $refutes
     */
    private function ask(RegularExpression $first, RegularExpression $second, bool|null $groups, callable $refutes, bool $anywhere = false): Comparison
    {
        if ($first->isUtf() !== $second->isUtf()) {
            return new Comparison(null, reason: 'one pattern reads characters, the other bytes: only one has the u modifier');
        }

        try {
            $programs = [Compiler::compile($first, $groups === true), Compiler::compile($second, $groups === true)];
            $found = (new Explorer($programs, $first->isUtf(), $groups !== null, $this->steps))->find(
                static fn (array $results): bool => $refutes($results[0], $results[1] ?? null),
                $anywhere,
            );
        } catch (Unsupported $exception) {
            return new Comparison(null, reason: 'it cannot be proven with ' . $exception->getMessage());
        }

        if ($found === null) {
            return new Comparison(true);
        }

        [$subject, $offset] = $found;

        // the last word is PCRE's; where it stops at a limit, there is nothing to say
        if (!$this->confirmed($first, $second, $groups, $refutes, $subject, $offset)) {
            return new Comparison(null, reason: 'PCRE does not confirm the subject found');
        }

        return new Comparison(false, $subject, $offset);
    }

    /**
     * @param callable(array<int, int>|null, array<int, int>|null): bool $refutes
     */
    private function confirmed(RegularExpression $first, RegularExpression $second, bool|null $groups, callable $refutes, string $subject, int $offset): bool
    {
        $results = [];

        foreach ([$first, $second] as $regex) {
            // all matches from the offset: a difference may be in the search again after an empty one
            $count = @preg_match_all((string) $regex, $subject, $matches, PREG_SET_ORDER|PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL, $offset);

            if ($count === false) {
                return false;
            }

            $results[] = $groups === false ? array_map(static fn (array $match): array => [$match[0]], $matches) : $matches;
        }

        return $groups === null
            ? $refutes($results[0] === [] ? null : [], $results[1] === [] ? null : [])
            : $results[0] !== $results[1];
    }
}
