<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use function count;
use function in_array;
use function strlen;

/**
 * Follows two programs over every subject at once: the states both can be in together are finite,
 * so all of them are looked at, the shortest subjects first.
 *
 * A program is in a list of threads, in the order PCRE would try them. A thread that reaches the end
 * drops the ones after it; the ones before it may still match and win. Positions kept by the threads
 * are renamed in the order they are met, so states that differ only in how far back a group started
 * are one.
 *
 * What depends on characters still to come (a lookahead; whether an earlier way through an atomic
 * group will succeed) is guessed both ways, and the guess is followed as a promise: a subject that
 * breaks it is dropped. Of every subject exactly one line of guesses is left.
 *
 * @internal
 */
final class Explorer
{
    /**
     * the end of the subject, in place of a kind of character.
     */
    private const LAST = -1;

    // the position being looked at

    private int $kind = self::LAST;

    private bool $atEnd = false;

    private bool $beforeLastNewline = false;

    private bool $beforeNewline = false;

    private bool $beforeWord = false;

    private bool $afterNewline = false;

    private bool $afterWord = false;

    private bool $atStart = false;

    private bool $atOffset = false;

    /**
     * whether a match here is refused, being empty.
     */
    private bool $notEmpty = false;

    private int $position = 0;

    /**
     * where in a subject given this is: positions are kept as they are.
     */
    private int|null $subjectAt = null;

    /**
     * the side being run.
     */
    private int $side = 0;

    // the guesses

    /**
     * @var list<bool> the answers to give, in the order of the questions; false to the ones after them
     */
    private array $script = [];

    /**
     * @var list<bool> the answers given
     */
    private array $answers = [];

    /**
     * @var array<string, bool>
     */
    private array $asked = [];

    /**
     * @var list<Promise> to check from this position
     */
    private array $now = [];

    /**
     * @var array<string, Promise> to check from the next one
     */
    private array $later = [];

    /**
     * @var array<int, array<int, list<Thread>>> the lookbehinds under way, by side
     */
    private array $behind = [];

    /**
     * @var array<int, array<int, array{bool, list<Thread>}>> the lookbehinds already run at this position, by side
     */
    private array $looked = [];

    private int $steps = 0;

    private readonly Alphabet $alphabet;

    /**
     * whether a newline at the end is told from the others.
     */
    private readonly bool $newlines;

    private readonly bool $words;

    private readonly bool $lines;

    /**
     * @param list<Program> $programs one or two
     * @param bool $positions false: only whether there is a match, not where
     */
    public function __construct(private readonly array $programs, bool $utf, private readonly bool $positions, private readonly int $limit)
    {
        $this->alphabet = new Alphabet($programs, $utf);
        $asserts = [];

        foreach ($programs as $program) {
            $asserts += $program->asserts;
        }

        $this->newlines = isset($asserts[Program::END_OR_LAST_NEWLINE]);
        $this->words = isset($asserts[Program::BOUNDARY]) || isset($asserts[Program::NOT_BOUNDARY])
            || isset($asserts[Program::WORD_START]) || isset($asserts[Program::WORD_END]);
        $this->lines = isset($asserts[Program::LINE_START]);
    }

    /**
     * The threads as they matter for what follows: without positions.
     *
     * @param list<Thread> $threads
     */
    private static function places(array $threads): string
    {
        return implode(',', array_map(static fn (Thread $thread): string => $thread->plain()->key(), $threads));
    }

    /**
     * The shortest subject whose results the test is true of, with the offset the search starts at;
     * null when there is none.
     *
     * @param callable(list<array<int, int>|null>): bool $wanted given what each program matches: positions by slot
     * @param bool $anywhere search from any offset, not only from the start; and again after an empty match, as preg_match_all() does
     *
     * @return array{string, int}|null
     *
     * @throws Unsupported it takes more steps than given
     */
    public function find(callable $wanted, bool $anywhere = false): array|null
    {
        $this->steps = 0;
        $this->subjectAt = null;
        $queue = [];

        foreach ($anywhere ? [State::SEARCH, State::AGAIN, State::BEFORE] : [State::SEARCH] as $phase) {
            $queue[] = [new State($this->fresh(), phase: $phase), '', 0];
        }

        $seen = [];

        while ($queue !== []) {
            $longer = [];

            foreach ($queue as [$state, $subject, $offset]) {
                foreach ($this->kinds($state->rule) as [$kind, $rule]) {
                    foreach ($this->step($state, $kind, $rule) as $next) {
                        if (!$next instanceof State) {
                            if ($state->phase !== State::BEFORE && $wanted($next)) {
                                return [$subject, $offset];
                            }

                            continue;
                        }

                        $taken = $subject . $this->alphabet->characters[$kind];

                        foreach ($next->phase === State::BEFORE ? [State::BEFORE, State::SEARCH, State::AGAIN] : [$next->phase] as $phase) {
                            $after = $next->in($phase);
                            $key = $after->key();

                            if (!isset($seen[$key])) {
                                $seen[$key] = true;
                                $longer[] = [$after, $taken, $phase === State::AFTER ? $offset : strlen($taken)];
                            }
                        }
                    }
                }
            }

            $queue = $longer;
        }

        return null;
    }

    /**
     * What the programs match in one subject: how they are checked against PCRE.
     *
     * @param list<string> $characters
     *
     * @return list<list<array<int, int>|null>> the results of each line of guesses kept: one
     *
     * @throws Unsupported
     */
    public function match(array $characters, int $offset, bool $again): array
    {
        $this->steps = 0;
        $kinds = array_map($this->alphabet->kindOf(...), $characters);
        $count = count($characters);
        $states = [new State($this->fresh())];
        $results = [];

        for ($at = 0; $at <= $count; ++$at) {
            $this->subjectAt = $at;
            $kind = $kinds[$at] ?? self::LAST;
            $rule = match (true) {
                !$this->newlines || $kind !== $this->alphabet->newline => State::FREE,
                $at === $count - 1 => State::MUST_END,
                default => State::MUST_GO_ON,
            };
            $phase = match (true) {
                $at === $offset => $again ? State::AGAIN : State::SEARCH,
                $at < $offset => State::BEFORE,
                default => State::AFTER,
            };
            $next = [];

            foreach ($states as $state) {
                foreach ($this->step($state->in($phase), $kind, $rule) as $after) {
                    if ($after instanceof State) {
                        $next[] = $after;
                    } else {
                        $results[] = $after;
                    }
                }
            }

            $states = $next;
        }

        $this->subjectAt = null;

        return $results;
    }

    /**
     * @return list<Side>
     */
    private function fresh(): array
    {
        $fresh = [];

        foreach ($this->programs as $program) {
            $behind = [];

            foreach ($program->looks as $id => [$looksBehind]) {
                if ($looksBehind) {
                    $behind[$id] = [];
                }
            }

            $fresh[] = new Side(behind: $behind);
        }

        return $fresh;
    }

    /**
     * What can come next: the kinds of characters with the rule a newline sets, and the end.
     *
     * @return iterable<array{int, int}>
     */
    private function kinds(int $rule): iterable
    {
        if ($rule !== State::MUST_GO_ON) {
            yield [self::LAST, State::FREE];
        }

        if ($rule === State::MUST_END) {
            return;
        }

        foreach (array_keys($this->alphabet->characters) as $kind) {
            if ($this->newlines && $kind === $this->alphabet->newline) {
                yield [$kind, State::MUST_END];

                yield [$kind, State::MUST_GO_ON];
            } else {
                yield [$kind, State::FREE];
            }
        }
    }

    /**
     * The states after the character, one for each line of guesses it does not break; at the end, what the programs match.
     *
     * @return iterable<list<array<int, int>|null>|State>
     *
     * @throws Unsupported
     */
    private function step(State $state, int $kind, int $rule): iterable
    {
        $this->afterNewline = $state->afterNewline;
        $this->afterWord = $state->afterWord;
        $this->atStart = $state->atStart;
        $this->kind = $kind;
        $this->atEnd = $kind === self::LAST;
        $this->beforeLastNewline = $rule === State::MUST_END;
        $this->beforeNewline = !$this->atEnd && $kind === $this->alphabet->newline;
        $this->beforeWord = !$this->atEnd && $this->alphabet->word[$kind];
        $this->atOffset = $state->phase === State::SEARCH || $state->phase === State::AGAIN;
        $this->position = $this->subjectAt ?? 1 + max([-1, ...array_map(static fn (Side $side): int => $side->highest(), $state->sides)]);
        $script = [];

        do {
            $this->script = $script;
            $this->answers = $this->asked = $this->later = $this->looked = [];
            $this->now = array_values($state->promises);
            $this->behind = array_map(static fn (Side $side): array => $side->behind, $state->sides);
            $sides = $this->sides($state->sides, $state->phase);

            if ($this->kept()) {
                yield $this->atEnd ? array_map(static fn (Side $side): array|null => $side->best, $sides) : $this->after($sides, $state->phase, $rule);
            }

            // the next line of guesses
            $script = $this->answers;

            while ($script !== [] && $script[count($script) - 1]) {
                array_pop($script);
            }

            if ($script !== []) {
                $script[count($script) - 1] = true;
            }
        } while ($script !== []);
    }

    /**
     * @param list<Side> $sides
     */
    private function after(array $sides, int $phase, int $rule): State
    {
        ksort($this->later);
        $promised = array_map(static fn (Promise $promise): int => $promise->side, array_values($this->later));
        $kept = [];

        foreach ($sides as $index => $side) {
            // nothing is left to look behind for
            $idle = $side->threads === [] && $phase !== State::BEFORE && !in_array($index, $promised, true);
            $kept[] = $idle ? new Side([], $side->best) : $side;
        }

        return new State(
            $this->positions && $this->subjectAt === null ? Side::renamed($kept) : $kept,
            $this->later,
            $this->lines && $this->beforeNewline,
            $this->words && $this->beforeWord,
            $rule,
            $phase === State::BEFORE ? State::BEFORE : State::AFTER,
            false,
        );
    }

    /**
     * @param list<Side> $sides
     *
     * @return list<Side>
     *
     * @throws Unsupported
     */
    private function sides(array $sides, int $phase): array
    {
        $next = [];

        foreach ($sides as $index => $side) {
            $this->side = $index;
            $program = $this->programs[$index];
            $this->notEmpty = $phase === State::AGAIN;
            [$threads, $match] = $this->run(match ($phase) {
                State::SEARCH => [new Thread($program->search)],
                State::AGAIN => [new Thread($program->start)],
                default => $side->threads,
            });
            $this->notEmpty = false;
            $best = $match ?? $side->best;
            $behind = [];

            foreach (array_keys($side->behind) as $id) {
                $behind[$id] = $this->lookBehind($id)[1];
            }

            // where the match is may not matter, only that there is one
            $next[] = new Side(!$this->positions && $best !== null ? [] : $threads, $best, $behind);
        }

        return $next;
    }

    /**
     * Whether no promise is broken here; those still open are left for the next position.
     *
     * @throws Unsupported
     */
    private function kept(): bool
    {
        // a promise checked may make others
        for ($at = 0; $at < count($this->now); ++$at) {
            $promise = $this->now[$at];
            $this->side = $promise->side;
            [$threads, $match] = $this->run($promise->threads);

            if ($match === null && $threads !== []) {
                $this->promise($promise->matches, $threads);
            } elseif (($match !== null) !== $promise->matches) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Thread> $threads
     */
    private function promise(bool $matches, array $threads): void
    {
        $promise = new Promise($matches, $this->side, array_map(static fn (Thread $thread): Thread => $thread->plain(), $threads));
        $this->later[$promise->key()] = $promise;
    }

    private function guess(string $question): bool
    {
        if (!isset($this->asked[$question])) {
            $this->asked[$question] = $this->script[count($this->answers)] ?? false;
            $this->answers[] = $this->asked[$question];
        }

        return $this->asked[$question];
    }

    /**
     * The threads over the character: those left after it, and the positions of the match found here.
     *
     * @param list<Thread> $threads
     * @param bool $all go on after a match: each is one of a lookbehind of its own
     *
     * @return array{list<Thread>, array<int, int>|null}
     *
     * @throws Unsupported
     */
    private function run(array $threads, bool $all = false): array
    {
        $next = [];
        $visited = [];
        $match = null;

        foreach ($threads as $thread) {
            $match = $this->follow($thread, $next, $visited, $all) ?? $match;

            if ($match !== null && !$all) {
                break;
            }
        }

        return [array_values($next), $match];
    }

    /**
     * @param array<string, Thread> $next
     * @param array<string, true> $visited
     *
     * @return array<int, int>|null the positions of a match
     *
     * @throws Unsupported
     */
    private function follow(Thread $thread, array &$next, array &$visited, bool $all): array|null
    {
        if (++$this->steps > $this->limit) {
            throw new Unsupported('this many states');
        }

        $loops = $thread->loops;
        $positions = $thread->positions;

        if ($thread->inside === null) {
            $key = $thread->at . '.' . $loops;

            // the same place at the same position: what failed, or matched, does it again
            if (isset($visited[$key])) {
                return null;
            }

            $visited[$key] = true;
        }

        $step = $this->programs[$this->side]->code[$thread->at];

        switch ($step->kind) {
            case Program::CHAR:
                if (!$this->atEnd && isset($this->alphabet->sets[$this->kind][$this->side][$step->value])) {
                    $next['@' . $step->next] ??= new Thread($step->next, 0, $positions);
                }

                return null;

            case Program::SPLIT:
                $match = null;

                foreach ($step->ways as $way) {
                    $match = $this->follow(new Thread($way, $loops, $positions), $next, $visited, $all) ?? $match;

                    if ($match !== null && !$all) {
                        return $match;
                    }
                }

                return $match;

            case Program::ATOMIC:
                return $this->atomic($thread, $step, $next, $visited, $all);

            case Program::ACCEPT:
                return $this->notEmpty ? null : $positions;

            case Program::ASSERT:
                if (!$this->holds($step->value)) {
                    return null;
                }

                break;

            case Program::LOOK:
                if ($this->looks($step->value) !== $step->wanted) {
                    return null;
                }

                break;

            case Program::SAVE:
                $positions = $this->positions ? $this->saved($positions, $step->value) : [];

                break;

            case Program::ENTER:
                $loops |= 1 << $step->value;

                break;

            default:
                $empty = ($loops&1 << $step->value) !== 0;

                return $this->follow(new Thread($empty ? $step->exit : $step->next, $loops&~(1 << $step->value), $positions), $next, $visited, $all);
        }

        return $this->follow(new Thread($step->next, $loops, $positions), $next, $visited, $all);
    }

    /**
     * @param array<string, Thread> $next
     * @param array<string, true> $visited
     *
     * @return array<int, int>|null
     *
     * @throws Unsupported
     */
    private function atomic(Thread $thread, Instruction $step, array &$next, array &$visited, bool $all): array|null
    {
        $notEmpty = $this->notEmpty;
        $this->notEmpty = false;
        [$left, $match] = $this->run($thread->inside ?? [new Thread($step->value, 0, $thread->positions)]);
        $this->notEmpty = $notEmpty;

        // a way tried earlier is still under way: whether it succeeds decides if this one was ever taken
        if ($match !== null && $left !== []) {
            if ($this->guess('atomic ' . $this->side . ' ' . self::places($left))) {
                $this->promise(true, $left);
                $match = null;
            } else {
                $this->promise(false, $left);
                $left = [];
            }
        }

        if ($left !== []) {
            $next[$thread->at . '(' . self::places($left) . ')'] ??= new Thread($thread->at, inside: $left);
        }

        return $match === null ? null : $this->follow(new Thread($step->next, $thread->loops, $match), $next, $visited, $all);
    }

    /**
     * @param array<int, int> $positions
     *
     * @return array<int, int>
     */
    private function saved(array $positions, int $slot): array
    {
        $positions[$slot] = $this->position;
        $open = -intdiv($slot, 2);

        // a group gets its text when it ends; a promise keeps no positions
        if ($slot > 1 && isset($positions[$open])) {
            $positions[$slot - 1] = $positions[$open];
            unset($positions[$open]);
        }

        ksort($positions);

        return $positions;
    }

    private function holds(int $kind): bool
    {
        return match ($kind) {
            Program::START => $this->atStart,
            Program::LINE_START => $this->atStart || $this->afterNewline && !$this->atEnd,
            Program::END => $this->atEnd,
            Program::END_OR_LAST_NEWLINE => $this->atEnd || $this->beforeLastNewline,
            Program::LINE_END => $this->atEnd || $this->beforeNewline,
            Program::BOUNDARY => $this->afterWord !== $this->beforeWord,
            Program::NOT_BOUNDARY => $this->afterWord === $this->beforeWord,
            Program::WORD_START => !$this->afterWord && $this->beforeWord,
            Program::WORD_END => $this->afterWord && !$this->beforeWord,
            default => $this->atOffset,
        };
    }

    /**
     * Whether what a lookaround looks for is there.
     *
     * @throws Unsupported
     */
    private function looks(int $id): bool
    {
        [$behind, $body] = $this->programs[$this->side]->looks[$id];

        if ($behind) {
            return $this->lookBehind($id)[0];
        }

        $question = 'ahead ' . $this->side . ' ' . $id;
        $known = isset($this->asked[$question]);
        $there = $this->guess($question);

        if (!$known) {
            $this->now[] = new Promise($there, $this->side, [new Thread($body)]);
        }

        return $there;
    }

    /**
     * @return array{bool, list<Thread>} whether it is there, and the threads under way after this position
     *
     * @throws Unsupported
     */
    private function lookBehind(int $id): array
    {
        if (!isset($this->looked[$this->side][$id])) {
            $empty = $this->notEmpty;
            $this->notEmpty = false;
            // it may have started at any position up to this one
            [$threads, $match] = $this->run([...$this->behind[$this->side][$id] ?? [], new Thread($this->programs[$this->side]->looks[$id][1])], true);
            usort($threads, static fn (Thread $a, Thread $b): int => $a->at <=> $b->at);
            $this->notEmpty = $empty;
            $this->looked[$this->side][$id] = [$match !== null, $threads];
        }

        return $this->looked[$this->side][$id];
    }
}
