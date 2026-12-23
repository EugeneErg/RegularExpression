<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Syntax\Lengths;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Callout;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\ExtendedCharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Randomizer;

use function count;
use function in_array;
use function is_int;
use function strlen;

use const PCRE_VERSION;

/**
 * One walk through a tree, in which every part makes its text: a branch at random, a repeat count at
 * random, a character from those its class allows. A walk is made once; the string may still not match,
 * as lookarounds that need what comes later are not judged here.
 *
 * @internal
 */
final class Walk
{
    private const DEPTH = 16;

    /**
     * how many times a sequence is made again when an assertion in it does not hold.
     */
    private const RETRIES = 20;

    /**
     * the most parts one walk makes.
     */
    private const STEPS = 200_000;

    private Flags $flags;

    /**
     * the text made before the part being made.
     */
    private string $before = '';

    /**
     * the fewest characters still to be made after the part being made: an end anchor cannot be
     * followed by more than a newline.
     */
    private int $following = 0;

    /**
     * the text the last positive lookbehind made.
     */
    private string $behind = '';

    /**
     * the text the last scan substring made: the scanned group must start with it.
     */
    private string $scanned = '';

    /**
     * how deep in sequences the walk is.
     */
    private int $depth = 0;

    /**
     * parts made so far: a walk that goes round in circles is stopped.
     */
    private int $steps = 0;

    /**
     * @var list<int|string> the groups being called, innermost last; 0 is the whole pattern
     */
    private array $calls = [];

    private readonly Captures $captures;

    private readonly Shares $shares;

    /**
     * @param int $maxRepetition how many repeats past the minimum an unlimited quantifier may add
     * @param int $maxLength the longest string to make, in bytes
     * @param bool $simplest the most readable character of each class
     */
    public function __construct(
        private readonly Plan $plan,
        private readonly Randomizer $randomizer,
        private readonly int $maxRepetition,
        private readonly int $maxLength,
        private readonly bool $simplest = false,
    ) {
        $this->flags = $plan->flags;
        $this->captures = new Captures($plan->groups);
        $this->shares = new Shares($randomizer, $maxRepetition);
    }

    private static function version(string $condition): bool
    {
        preg_match('{^VERSION(>?=)(.+)$}', $condition, $match);
        $installed = explode(' ', PCRE_VERSION)[0];
        $wanted = $match[2] ?? '0';

        return ($match[1] ?? '=') === '=' ? version_compare($installed, $wanted, '==') : version_compare($installed, $wanted, '>=');
    }

    private static function checkable(SyntaxNode $item, bool $top): bool
    {
        if ($item instanceof Group) {
            return $item->isAssertion() && $item->kind !== Group::SCAN_SUBSTRING
                && ($top || in_array($item->kind, [Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND], true));
        }

        return $item instanceof Assertion
            && $item->text !== '\\K' && $item->text !== '\\G'
            && ($top || $item->text === '^' || $item->text === '\\A');
    }

    /**
     * Whether a part makes one character: classes, types, properties, the dot.
     */
    private static function isCharacter(SyntaxNode $node): bool
    {
        return $node instanceof CharacterClass || $node instanceof CharacterType || $node instanceof UnicodeProperty || $node instanceof ExtendedCharacterClass;
    }

    /**
     * @param int|null $aim the length to make, in characters; null for any
     *
     * @throws Unsatisfiable
     */
    public function text(int|null $aim = null): string
    {
        try {
            return $this->node($this->plan->body, $aim);
        } catch (Accepted $accepted) {
            // (*ACCEPT) outside a call ends the match
            return $accepted->text;
        }
    }

    /**
     * @param int|null $aim the length to make, in characters; null for any
     *
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function node(SyntaxNode $node, int|null $aim = null): string
    {
        if (++$this->steps > self::STEPS) {
            throw new Unsatisfiable();
        }

        return match (true) {
            $node instanceof Alternation => $this->alternation($node, $aim),
            $node instanceof Sequence => $this->sequence($node, $aim),
            $node instanceof Literal => $this->literal($node),
            $node instanceof Quantified => $this->quantified($node, $aim),
            $node instanceof Group => $this->group($node, $aim),
            $node instanceof Backreference => $this->captures->text($node->group) ?? throw new Unsatisfiable(),
            $node instanceof Subroutine => $this->call($node->group, $aim, $node->returns),
            $node instanceof Conditional => $this->conditional($node, $aim),
            $node instanceof Verb => match ($node->name) {
                'FAIL', 'F' => throw new Unsatisfiable(),
                'ACCEPT' => throw new Accepted(),
                default => '',
            },
            $node instanceof OptionSetting => $this->switch($node),
            $node instanceof Assertion, $node instanceof Callout => '',
            // classes, types, properties, the dot: one character
            default => $this->character($node),
        };
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function alternation(Alternation $alternation, int|null $aim): string
    {
        $branches = $alternation->branches;

        if (count($branches) === 1) {
            // a choice of one takes a random number too: with the same seed the strings stay as they were
            $this->randomizer->getInt(0, 0);

            return $this->sequence($branches[0], $aim);
        }

        // a branch with an end anchor that more text must follow can never match: (\s|$)x
        $open = array_values(array_filter($branches, fn (Sequence $branch): bool => !$this->plan->hasEnd($branch) || !$this->ended($branch)));
        $branches = $open === [] ? $branches : $open;

        if ($aim !== null) {
            // the branches that can have the length, if any
            $fitting = array_values(array_filter(
                $branches,
                fn (Sequence $branch): bool => $this->plan->lengths->min($branch) <= $aim && ($this->plan->lengths->max($branch) ?? $aim) >= $aim,
            ));
            $branches = $fitting === [] ? $branches : $fitting;
        }

        return $this->node($branches[$this->randomizer->getInt(0, count($branches) - 1)], $aim);
    }

    /**
     * Whether an end anchor of the branch (\z, \Z, $ outside multiline mode) is surely followed by
     * more than a line break (two characters, for \r\n): by the rest of the branch and what follows.
     */
    private function ended(Sequence $branch): bool
    {
        $after = $this->following;

        for ($i = count($branch->items) - 1; $i >= 0; --$i) {
            $item = $branch->items[$i];

            if ($item instanceof OptionSetting) {
                // (?m) changes what $ means: not judged
                return false;
            }

            if ($item instanceof Assertion) {
                $limit = match ($item->text) {
                    '\\z' => 0,
                    '\\Z' => 2,
                    '$' => $this->flags->multiline ? null : 2,
                    default => null,
                };

                if ($limit !== null && $after > $limit) {
                    return true;
                }
            }

            $after = min(Lengths::IMPOSSIBLE, $after + $this->plan->lengths->min($item));
        }

        return false;
    }

    /**
     * The items one after another. Assertions are checked here, where the text around them is
     * known, and a sequence that breaks one is made again: in the whole pattern every assertion,
     * inside a group only those that look back (lookbehinds, ^, \A), since what follows the group
     * is not made yet.
     *
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function sequence(Sequence $sequence, int|null $aim): string
    {
        $outer = $this->before;
        $following = $this->following;
        $top = $this->depth === 0 && $this->calls === [];
        $captures = $this->captures->texts;
        $flags = $this->flags;
        $items = $sequence->items;
        [$restMin, $restMax, $plain] = $this->plan->sequence($sequence);

        if ($plain && $aim === null) {
            return $this->plain($items, $restMin);
        }

        ++$this->depth;

        try {
            for ($try = 0;; ++$try) {
                $result = '';
                $made = 0;
                $checks = [];

                foreach ($items as $i => $item) {
                    if (self::checkable($item, $top)) {
                        $checks[] = [strlen($outer . $result), $item, $this->flags->text];
                    }

                    $this->before = $outer . $result;
                    $this->following = min(Lengths::IMPOSSIBLE, $following + $restMin[$i]);

                    try {
                        $part = $this->node(
                            $item,
                            $aim === null ? null : $this->shares->part($aim - $made, $this->plan->lengths->min($item), $this->plan->lengths->max($item), $restMin[$i], $restMax[$i]),
                        );
                    } catch (Accepted $accepted) {
                        $accepted->text = $result . $accepted->text;

                        throw $accepted;
                    }

                    $result .= $part;

                    if ($item instanceof Group && in_array($item->kind, [Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKBEHIND], true)) {
                        $result = $this->plant($outer, $result);
                    }

                    if ($item instanceof Group && $item->kind === Group::SCAN_SUBSTRING) {
                        $result = $this->scan($outer, $result, $item->groups);
                    }

                    $made = $aim === null ? 0 : $this->plan->length($result);
                }

                if ($this->holds($outer . $result, $checks)) {
                    return $result;
                }

                if ($try >= self::RETRIES) {
                    throw new Unsatisfiable();
                }

                $this->captures->texts = $captures;
                $this->flags = $flags;
            }
        } finally {
            --$this->depth;
            $this->before = $outer;
            $this->following = $following;
        }
    }

    /**
     * Parts that only follow one another, with no length to aim at: there is nothing to check between them.
     *
     * @param list<SyntaxNode> $items
     * @param list<int> $restMin the fewest characters after each
     *
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function plain(array $items, array $restMin): string
    {
        $outer = $this->before;
        $following = $this->following;
        $result = '';
        ++$this->depth;

        try {
            foreach ($items as $i => $item) {
                if ($item instanceof Literal) {
                    $result .= $this->literal($item);

                    continue;
                }

                $this->before = $outer . $result;
                $this->following = min(Lengths::IMPOSSIBLE, $following + $restMin[$i]);
                $result .= $this->node($item);
            }
        } catch (Accepted $accepted) {
            $accepted->text = $result . $accepted->text;

            throw $accepted;
        } finally {
            --$this->depth;
            $this->before = $outer;
            $this->following = $following;
        }

        return $result;
    }

    /**
     * Half the time, makes the group a scan substring looks at start with what the scan made, when
     * the group's text is in this sequence's text: ([a-z]++)(#+)(*scs:(1)ab.) gets "abx…#".
     *
     * @param list<int|string> $groups
     */
    private function scan(string $outer, string $result, array $groups): string
    {
        $scanned = $this->scanned;

        foreach ($groups as $group) {
            $text = $this->captures->text($group);
            $start = $this->captures->offset($group);

            if ($text === null || $start === null) {
                continue;
            }

            $whole = $outer . $result;

            if (str_starts_with($text, $scanned) || $start < strlen($outer) || $start + strlen($text) > strlen($whole)
                || $this->randomizer->getInt(0, 1) === 0) {
                return $result;
            }

            $rest = $this->plan->length($text) - $this->plan->length($scanned);
            $tail = $rest <= 0 ? '' : ($this->plan->utf ? Utf8::substring($text, -$rest) : substr($text, -$rest));
            $replaced = $scanned . $tail;
            $whole = substr($whole, 0, $start) . $replaced . substr($whole, $start + strlen($text));
            $this->captures->replace($group, $replaced);

            return substr($whole, strlen($outer));
        }

        return $result;
    }

    /**
     * Half the time, makes the text before a positive lookbehind end with what the lookbehind made:
     * the end of this sequence's text is written over. (?>.*)(?<=abcd) is then met at once.
     */
    private function plant(string $outer, string $result): string
    {
        $behind = $this->behind;

        if ($behind === '' || str_ends_with($outer . $result, $behind) || $this->randomizer->getInt(0, 1) === 0) {
            return $result;
        }

        $keep = max(0, $this->plan->length($result) - $this->plan->length($behind));

        return ($this->plan->utf ? Utf8::substring($result, 0, $keep) : substr($result, 0, $keep)) . $behind;
    }

    /**
     * @param list<array{int, SyntaxNode, string}> $checks offset, assertion, flags
     */
    private function holds(string $text, array $checks): bool
    {
        foreach ($checks as [$offset, $assertion, $flags]) {
            // an assertion that refers to a group (\1, (?1)) does not compile alone: the end decides
            if (@preg_match("\x01\\G(?:" . $assertion . ")\x01" . $flags, $text, $match, 0, $offset) === 0) {
                return false;
            }
        }

        return true;
    }

    private function literal(Literal $literal): string
    {
        $value = $literal->value();

        if (!$this->flags->caseless || $this->randomizer->getInt(0, 1) === 0) {
            return $value;
        }

        return Utf8::otherCase($value, $this->plan->utf);
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function quantified(Quantified $quantified, int|null $aim): string
    {
        $node = $quantified->node;
        $min = $this->plan->lengths->min($node);
        $max = $this->plan->lengths->max($node);

        if ($aim === null || $max === 0) {
            $aim = null;
            $times = $this->randomizer->getInt($quantified->min, max($quantified->min, $quantified->max ?? $quantified->min + $this->maxRepetition));
        } else {
            $times = $this->shares->times($quantified, $aim, $min, $max);
        }

        if ($aim === null && !$this->simplest && self::isCharacter($node)) {
            return $times === 0 ? '' : $this->several($node, $times);
        }

        $result = '';
        $made = 0;
        $following = $this->following;
        $before = $this->before;

        try {
            for ($i = 0; $i < $times; ++$i) {
                $left = $times - $i - 1;
                $this->before = $before . $result;
                $this->following = min(Lengths::IMPOSSIBLE, $following + Shares::multiplied($left, $min));

                try {
                    $part = $this->node(
                        $node,
                        $aim === null ? null : $this->shares->part($aim - $made, $min, $max, Shares::multiplied($left, $min), $max === null ? null : Shares::multiplied($left, $max)),
                    );
                } catch (Accepted $accepted) {
                    $accepted->text = $result . $accepted->text;

                    throw $accepted;
                }

                $result .= $part;
                $made += $aim === null ? 0 : $this->plan->length($part);

                if (strlen($result) > $this->maxLength) {
                    throw new Unsatisfiable();
                }
            }
        } finally {
            $this->following = $following;
            $this->before = $before;
        }

        return $result;
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function group(Group $group, int|null $aim): string
    {
        if ($group->isAssertion()) {
            $this->lookaround($group);

            return '';
        }

        $start = strlen($this->before);
        $flags = $this->flags;

        if ($group->kind === Group::NON_CAPTURING) {
            $this->flags = $this->flags->changed($group->on, $group->off, $group->reset);
        }

        try {
            $result = $this->node($group->body, $aim);
        } catch (Accepted $accepted) {
            // the groups open at (*ACCEPT) capture what they made
            $this->captures->set($group, $accepted->text, $start);

            throw $accepted;
        } finally {
            $this->flags = $flags;
        }

        $this->captures->set($group, $result, $start);

        return $result;
    }

    /**
     * A lookaround consumes nothing; whether it holds is checked by the sequence and at the end. A positive
     * one is made all the same, without its text, so that its groups are set: (?=(\w+))\1 then repeats
     * what the lookahead captured. A scan substring is made like a lookahead; the sequence then makes the
     * scanned group start with it.
     *
     * @throws Unsatisfiable
     */
    private function lookaround(Group $group): void
    {
        match ($group->kind) {
            Group::LOOKAHEAD, Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKAHEAD, Group::NON_ATOMIC_LOOKBEHIND => $this->behind = $this->apart($group->body),
            Group::SCAN_SUBSTRING => $this->scanned = $this->apart($group->body),
            default => null,
        };
    }

    /**
     * The text of a part that is not in its place: what follows it is not known, so no end anchor is ruled out.
     *
     * @throws Unsatisfiable
     */
    private function apart(SyntaxNode $node): string
    {
        $following = $this->following;
        $this->following = 0;

        try {
            return $this->node($node);
        } catch (Accepted $accepted) {
            return $accepted->text;
        } finally {
            $this->following = $following;
        }
    }

    private function switch(OptionSetting $setting): string
    {
        $this->flags = $this->flags->changed($setting->on, $setting->off, $setting->reset);

        return '';
    }

    /**
     * @param list<int|string> $returns the groups whose values the call gives back (?1(2,3))
     *
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function call(int|string $target, int|null $aim, array $returns = []): string
    {
        if (count($this->calls) >= self::DEPTH) {
            throw new Unsatisfiable();
        }

        $node = $target === 0 ? $this->plan->body : ($this->plan->groups->first[$target] ?? null);

        if ($node === null) {
            throw new Unsatisfiable();
        }

        $this->calls[] = $target;
        // a called group is matched again, its captures stay as they were
        $captures = $this->captures->texts;
        $flags = $this->flags;

        try {
            return $this->node($node instanceof Group ? $node->body : $node, $aim);
        } catch (Accepted $accepted) {
            // (*ACCEPT) ends the call, with what it made so far
            return $accepted->text;
        } finally {
            array_pop($this->calls);
            $this->captures->restore($captures, $returns);
            $this->flags = $flags;
        }
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function conditional(Conditional $conditional, int|null $aim): string
    {
        $condition = $conditional->condition;
        $branches = $conditional->body->branches;

        if ($condition === 'DEFINE') {
            return '';
        }

        $holds = match (true) {
            // an assertion: either branch, the final check decides
            $condition instanceof Group => $this->randomizer->getInt(0, 1) === 0,
            is_int($condition) => $this->captures->has($condition),
            $condition === 'R' => $this->calls !== [],
            str_starts_with($condition, 'R&') => $this->recursingInto(substr($condition, 2)),
            preg_match('{^R(\\d++)$}', $condition, $match) === 1 => end($this->calls) === (int) $match[1],
            str_starts_with($condition, 'VERSION') => self::version($condition),
            default => $this->captures->has($condition),
        };

        if ($holds) {
            return $this->node($branches[0], $aim);
        }

        return isset($branches[1]) ? $this->node($branches[1], $aim) : '';
    }

    /**
     * One character the part allows.
     *
     * @throws Unsatisfiable
     */
    private function character(SyntaxNode $node): string
    {
        $characters = $this->allowed($node);

        return $this->simplest ? Characters::plainest($characters) : $characters[$this->randomizer->getInt(0, count($characters) - 1)];
    }

    /**
     * Several characters the part allows.
     *
     * @throws Unsatisfiable
     */
    private function several(SyntaxNode $node, int $times): string
    {
        $this->steps += $times;

        if ($this->steps > self::STEPS || $times > $this->maxLength) {
            throw new Unsatisfiable();
        }

        $characters = $this->allowed($node);
        $last = count($characters) - 1;
        $result = '';

        while (--$times >= 0) {
            $result .= $characters[$this->randomizer->getInt(0, $last)];
        }

        if (strlen($result) > $this->maxLength) {
            throw new Unsatisfiable();
        }

        return $result;
    }

    /**
     * The characters the part allows, from printable ASCII first.
     *
     * @return non-empty-list<string>
     *
     * @throws Unsatisfiable there are none
     */
    private function allowed(SyntaxNode $node): array
    {
        $flags = $this->flags->text;
        $known = $this->plan->characters[spl_object_id($node)][$flags] ?? null;

        if ($known !== null) {
            return $known;
        }

        $characters = Characters::allowed((string) $node, $flags);

        if ($characters === []) {
            throw new Unsatisfiable();
        }

        return $this->plan->characters[spl_object_id($node)][$flags] = $characters;
    }

    /**
     * Whether the innermost call is to a group of the name: (?4) calls a group named A as well.
     */
    private function recursingInto(string $name): bool
    {
        $last = end($this->calls);

        return $last === $name || (is_int($last) && in_array($last, $this->plan->groups->names[$name] ?? [], true));
    }
}
