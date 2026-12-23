<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Lengths;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Engine\Mt19937;
use Random\Randomizer;
use WeakMap;

use function count;
use function in_array;

/**
 * Random strings a pattern matches as a whole.
 *
 *     $generator = new StringGenerator();
 *     $generator->generate(RegularExpression::fromPattern('/[A-Z]\d{2,4}/'));   // "K738"
 *
 * The tree is walked and every part produces text: a branch at random, a repeat count at random
 * (unlimited repeats up to $maxRepetition more than the minimum), a character from those its class
 * allows. What a walk cannot see (lookarounds, word boundaries, verbs) is checked at the end: every
 * string is matched against the whole pattern, and a string that fails is made again, up to
 * $attempts times.
 *
 * Characters are taken first from printable ASCII and the white space characters, then, when a
 * class allows none of them, from all of Latin-1 (and in UTF mode from the Basic Multilingual Plane).
 */
final class StringGenerator
{
    /**
     * @var WeakMap<Pattern, Plan> what is worked out once for each pattern seen
     */
    private WeakMap $plans;

    /**
     * @var WeakMap<RegularExpression, RegularExpression> for each pattern, the one generateContaining() makes whole
     */
    private WeakMap $contexts;

    /**
     * making the simplest string: the most readable character of each class.
     */
    private bool $simplest = false;

    private readonly Randomizer $randomizer;

    private readonly NearMisses $misses;

    /**
     * @param int<0, max> $maxRepetition how many repeats past the minimum an unlimited quantifier may add
     * @param int<1, max> $attempts how many strings to make before giving up
     * @param int<0, max> $maxLength the longest string to make, in bytes: (a{1000}){1000} is given up
     * @param Randomizer|null $randomizer the source of randomness; give one with a seeded engine for
     *                                    repeatable strings
     */
    public function __construct(
        private readonly int $maxRepetition = 8,
        private readonly int $attempts = 100,
        Randomizer|null $randomizer = null,
        private readonly int $maxLength = 100_000,
    ) {
        $this->randomizer = $randomizer ?? new Randomizer();
        $this->misses = new NearMisses($this->randomizer);
        $this->plans = new WeakMap();
        $this->contexts = new WeakMap();
    }

    /**
     * A branch with the positive lookbehinds it starts with and the positive lookaheads it ends with
     * made into text: (?<=x)a(?=y) becomes (?:x)a(?:y).
     */
    private static function withContext(Sequence $branch): string
    {
        $items = array_map(strval(...), $branch->items);
        $count = count($items);
        // a group of one of the kinds, as text
        $text = static fn (SyntaxNode $item, string ...$kinds): string|null => $item instanceof Group && in_array($item->kind, $kinds, true)
            ? '(?:' . $item->body . ')'
            : null;

        for ($i = 0; $i < $count && ($made = $text($branch->items[$i], Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKBEHIND)) !== null; ++$i) {
            $items[$i] = $made;
        }

        for ($i = $count - 1; $i >= 0 && ($made = $text($branch->items[$i], Group::LOOKAHEAD, Group::NON_ATOMIC_LOOKAHEAD)) !== null; --$i) {
            $items[$i] = $made;
        }

        return implode('', $items);
    }

    /**
     * A string the whole pattern matches.
     *
     *     $generator->generate(RegularExpression::fromPattern('/\w+/'), minLength: 8, maxLength: 12);
     *
     * With a length the walk aims at it: a length is chosen between the bounds, and branches and
     * repeat counts are chosen so that the parts add up to it. Where the length of a part is not
     * known beforehand (backreferences, recursion) the aim may be missed, and the string is made again.
     *
     * @param int<0, max>|null $minLength the fewest characters (code points in UTF mode, bytes otherwise)
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no string was found in $attempts tries, or none can have that length
     */
    public function generate(RegularExpression $regex, int|null $minLength = null, int|null $maxLength = null): string
    {
        $bounds = new Bounds($minLength, $maxLength);
        $plan = $this->plan($regex);
        [$lowest, $highest] = !$bounds->areSet() && $plan->checked ? [0, 0] : $this->reach($regex, $plan, $bounds);
        $plan->checked = $plan->checked || !$bounds->areSet();

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            $result = $this->attempt($plan, $bounds->areSet() ? $this->randomizer->getInt($lowest, $highest) : null);

            if ($result !== null && (!$bounds->areSet() || $bounds->fit($plan->length($result)))) {
                return $result;
            }
        }

        throw new NoStringFoundException(
            'No string matching ' . $regex . $bounds->described() . ' was found in ' . $this->attempts . ' attempts.',
            0,
        );
    }

    /**
     * The simplest string the whole pattern matches, for people to read: the first branch, the fewest
     * repeats, the plainest character of each class (a small letter, a capital, a digit …), the case
     * as written.
     *
     *     $generator->simplest(RegularExpression::fromPattern('/^[A-Z]{3}-\d{4}$/'));   // AAA-0000
     *
     * Where a lookaround or a backreference refuses that string, the search goes on with a fixed seed and
     * any characters.
     * No randomness: the same pattern gives the same string every time, and in every 3.x release.
     *
     * @throws NoStringFoundException the pattern cannot match, or no string was found
     */
    public function simplest(RegularExpression $regex): string
    {
        $first = new self($this->maxRepetition, 1, new Randomizer(new FirstChoices()), $this->maxLength);
        $first->simplest = true;

        try {
            return $first->generate($regex);
        } catch (NoStringFoundException) {
            // the plainest characters may be what the lookaround refuses: any character now
            return (new self($this->maxRepetition, $this->attempts, new Randomizer(new Mt19937(0)), $this->maxLength))->generate($regex);
        }
    }

    /**
     * A string in which the pattern finds a match, as preg_match() searches — for patterns that look
     * for something in a text rather than check a whole value. A pattern like (And|Or)(?=[A-Z]) matches
     * no string as a whole, since what its lookahead wants comes after the match; here the lookaheads at
     * the end and the lookbehinds at the start are made as text around the match: "OrB".
     *
     * @param int<0, max>|null $minLength the fewest characters of the whole string
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found in $attempts tries
     */
    public function generateContaining(RegularExpression $regex, int|null $minLength = null, int|null $maxLength = null): string
    {
        $tree = $regex->syntaxTree();
        $around = $this->contexts[$regex] ??= new RegularExpression(
            implode('', array_map(strval(...), $tree->options)) . implode('|', array_map(self::withContext(...), $tree->body->branches)),
            $regex->modifiers,
            $regex->openDelimiter,
        );
        $search = (string) $regex;

        // the string made around the match is searched with the pattern itself: a few rounds, each with
        // $attempts tries of its own
        for ($round = 0; $round < 5; ++$round) {
            $string = $this->generate($around, $minLength, $maxLength);

            if (preg_match($search, $string) === 1) {
                return $string;
            }
        }

        throw new NoStringFoundException(
            'No string in which ' . $regex . ' finds a match' . (new Bounds($minLength, $maxLength))->described() . ' was found.',
            0,
        );
    }

    /**
     * A string the whole pattern does not match: most often a matching string with a character
     * taken out, put in, changed or moved, so it misses the pattern only just; sometimes a random one.
     *
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found in $attempts tries (/.*\/s matches every string)
     */
    public function generateNonMatching(RegularExpression $regex, int|null $minLength = null, int|null $maxLength = null): string
    {
        $bounds = new Bounds($minLength, $maxLength);

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new RegularExpressionException('The minimum length ' . $minLength . ' is greater than the maximum ' . $maxLength . '.', 0);
        }

        $plan = $this->plan($regex);
        $lowest = $minLength ?? 0;
        // never longer than the generator makes: (a{1000}){1000} would ask for a million characters
        $highest = $maxLength ?? max($lowest, min($this->maxLength, ($regex->maxLength() ?? $regex->minLength() + $this->maxRepetition) + 2));

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            $characters = $this->randomizer->getInt(0, 3) === 0 ? null : $this->matching($plan);
            $characters ??= $this->misses->random($plan, $this->randomizer->getInt($lowest, $highest));
            $result = implode('', $this->misses->changed($characters, $plan, $lowest, $highest));

            // an error (a broken UTF-8 subject) is not a miss
            if ($bounds->fit($plan->length($result)) && preg_match($plan->whole, $result) === 0) {
                return $result;
            }
        }

        throw new NoStringFoundException(
            'No string that ' . $regex . ' does not match' . $bounds->described() . ' was found in ' . $this->attempts . ' attempts.',
            0,
        );
    }

    /**
     * Different strings, all matching the pattern, or all not matching it.
     *
     * @param int $count how many, at least one
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @return non-empty-list<string>
     *
     * @throws RegularExpressionException fewer were found: $attempts strings in a row were ones found before
     *                                    (/a|b/ has only two strings)
     */
    public function generateMany(
        RegularExpression $regex,
        int $count,
        int|null $minLength = null,
        int|null $maxLength = null,
        bool $matching = true,
    ): array {
        if ($count < 1) {
            throw new RegularExpressionException('At least one string must be wanted.', 0);
        }

        $found = [];
        $repeats = 0;

        while (count($found) < $count) {
            $string = $matching
                ? $this->generate($regex, $minLength, $maxLength)
                : $this->generateNonMatching($regex, $minLength, $maxLength);

            if (isset($found[$string])) {
                if (++$repeats >= $this->attempts) {
                    throw new NoStringFoundException(
                        'Only ' . count($found) . ' different strings ' . ($matching ? 'matching' : 'not matching') . ' '
                        . $regex . (new Bounds($minLength, $maxLength))->described() . ' were found, '
                        . $count . ' were wanted.',
                        0,
                    );
                }

                continue;
            }

            $found[$string] = true;
            $repeats = 0;
        }

        return array_map(strval(...), array_keys($found));
    }

    private function plan(RegularExpression $regex): Plan
    {
        return $this->plans[$regex->syntaxTree()] ??= new Plan($regex);
    }

    /**
     * A string of one walk, if the whole pattern matches it.
     *
     * @param int|null $aim the length to make, in characters; null for any
     */
    private function attempt(Plan $plan, int|null $aim = null): string|null
    {
        try {
            $text = (new Walk($plan, $this->randomizer, $this->maxRepetition, $this->maxLength, $this->simplest))->text($aim);
        } catch (Unsatisfiable) {
            return null;
        }

        return preg_match($plan->whole, $text) === 1 ? $text : null;
    }

    /**
     * The characters of a string the pattern matches, or null if none was found quickly.
     *
     * @return list<string>|null
     */
    private function matching(Plan $plan): array|null
    {
        for ($try = 0; $try < 5; ++$try) {
            $text = $this->attempt($plan);

            if ($text !== null) {
                // a string of bytes that is valid UTF-8 is changed a character at a time, so it stays valid
                return $plan->utf || Utf8::isValid($text) ? Utf8::characters($text) : str_split($text);
            }
        }

        return null;
    }

    /**
     * The lengths to aim at: the wanted ones within those the pattern can have.
     *
     * @return array{int<0, max>, int<0, max>}
     *
     * @throws RegularExpressionException no string of the pattern can have a wanted length
     */
    private function reach(RegularExpression $regex, Plan $plan, Bounds $bounds): array
    {
        $patternMin = $plan->lengths->min($plan->body);
        // a pattern that never ends is left to the attempts to find out
        $patternMin = $patternMin === Lengths::IMPOSSIBLE ? $regex->minLength() : $patternMin;
        $patternMax = $plan->lengths->max($plan->body);
        $lowest = max($bounds->min ?? 0, $patternMin);
        $highest = $bounds->max ?? max($lowest, ($patternMax ?? $patternMin) + $this->maxRepetition);
        $highest = $patternMax === null ? $highest : min($highest, $patternMax);

        if ($patternMin > $this->maxLength) {
            throw new NoStringFoundException('Every string matching ' . $regex . ' is longer than ' . $this->maxLength . '.', 0);
        }

        if ($lowest > $highest) {
            throw new NoStringFoundException(
                'No string matching ' . $regex . $bounds->described()
                . ' can exist: its strings have ' . $patternMin . ' to ' . ($patternMax ?? 'any number of') . ' characters.',
                0,
            );
        }

        return [$lowest, $highest];
    }
}
