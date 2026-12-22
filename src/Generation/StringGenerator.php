<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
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
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Text\Utf8;
use LogicException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use WeakMap;

use function count;
use function in_array;
use function is_int;
use function is_string;
use function mb_ord;
use function ord;
use function strlen;

use const PCRE_VERSION;
use const PHP_INT_MAX;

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
    private const DEPTH = 16;

    /**
     * how many times a sequence is made again when an assertion in it does not hold.
     */
    private const RETRIES = 20;

    /**
     * the most parts one attempt makes.
     */
    private const STEPS = 200_000;

    /**
     * the most characters kept for one class.
     */
    private const SAMPLE = 256;

    /**
     * the most classes kept.
     */
    private const CACHE = 2000;

    /**
     * @var array<string, list<string>> characters a single-character part allows, by its regex
     */
    private static array $characters = [];

    private Randomizer $randomizer;

    /**
     * making the simplest string: the most readable character of each class.
     */
    private bool $simplest = false;

    /**
     * @var WeakMap<Pattern, array{bool, list<string>, array<int|string, Group>, array<string, list<int>>, array<int, non-empty-list<Group>>, Plan}>
     *                                                                                                                                               what is worked out once for each pattern seen
     */
    private WeakMap $prepared;

    /**
     * @var WeakMap<RegularExpression, RegularExpression> for each pattern, the one generateContaining() makes whole
     */
    private WeakMap $contexts;

    /**
     * @var WeakMap<Pattern, string> for each pattern, the pattern that matches it as a whole
     */
    private WeakMap $wholes;

    private Plan|null $plan = null;

    // the state of one walk
    private bool $utf = false;

    private bool $caseless = false;

    private bool $dotAll = false;

    private bool $multiline = false;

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
     * @var array<int|string, int> where each captured text starts, in bytes
     */
    private array $offsets = [];

    /**
     * how deep in sequences the walk is.
     */
    private int $depth = 0;

    /**
     * parts made in this attempt: a walk that goes round in circles is stopped.
     */
    private int $steps = 0;

    /**
     * @var array<int|string, string> captured text by group number and name
     */
    private array $captures = [];

    /**
     * @var array<int|string, Group> groups by number and name, for subroutine calls
     */
    private array $groups = [];

    /**
     * @var list<int|string> the groups being called, innermost last; 0 is the whole pattern
     */
    private array $calls = [];

    private Alternation|null $pattern = null;

    /**
     * @var list<string> the characters written in the pattern: changing a string with them makes near misses
     */
    private array $alphabet = [];

    /**
     * @var array<string, list<int>> the numbers of the groups of each name
     */
    private array $names = [];

    /**
     * @var array<int, non-empty-list<Group>> all the groups of each number
     */
    private array $numbered = [];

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
        $this->prepared = new WeakMap();
        $this->contexts = new WeakMap();
        $this->wholes = new WeakMap();
    }

    private static function version(string $condition): bool
    {
        preg_match('{^VERSION(>?=)(.+)$}', $condition, $match);
        $installed = explode(' ', PCRE_VERSION)[0];
        $wanted = $match[2] ?? '0';

        return ($match[1] ?? '=') === '=' ? version_compare($installed, $wanted, '==') : version_compare($installed, $wanted, '>=');
    }

    /**
     * The characters the regex matches; when there are many, an even sample of them.
     *
     * @param list<string> $characters
     *
     * @return list<string>
     */
    private static function filter(string $regex, array $characters): array
    {
        $result = array_values(array_filter($characters, static fn (string $char): bool => @preg_match($regex, $char) === 1));
        $count = count($result);

        if ($count <= self::SAMPLE) {
            return $result;
        }

        $sample = [];

        for ($i = 0; $i < self::SAMPLE; ++$i) {
            $sample[] = $result[intdiv($i * $count, self::SAMPLE)];
        }

        return $sample;
    }

    /**
     * Printable ASCII and the white space characters.
     *
     * @return list<string>
     */
    private static function basicCharacters(): array
    {
        static $characters = null;

        return $characters ??= array_map(chr(...), [...range(0x09, 0x0D), ...range(0x20, 0x7E)]);
    }

    /**
     * Where to look next: all the bytes; in UTF mode the two-byte characters (Latin, Greek,
     * Cyrillic, Hebrew, Arabic …), then the rest of the Basic Multilingual Plane, then the
     * supplementary planes.
     *
     * @return list<list<string>>
     */
    private static function moreCharacters(bool $utf): array
    {
        static $bytes = null, $unicode = null;

        if (!$utf) {
            return $bytes ??= [array_map(chr(...), range(0x00, 0xFF))];
        }

        return $unicode ??= [
            self::characters([...range(0x00, 0x08), ...range(0x0E, 0x1F), ...range(0x7F, 0x7FF)]),
            self::characters([...range(0x800, 0xD7FF), ...range(0xE000, 0xFFFD)]),
            // the supplementary planes in use: historic scripts, emoji, CJK extensions, tags
            self::characters([...range(0x10000, 0x3134F), ...range(0xE0000, 0xE01EF)]),
        ];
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
     * @param list<int> $codes
     *
     * @return list<string>
     */
    private static function characters(array $codes): array
    {
        return array_map(static fn (int $code): string => Utf8::chr($code), $codes);
    }

    /**
     * @throws RegularExpressionException
     */
    private static function checkLengths(int|null $minLength, int|null $maxLength): void
    {
        if (($minLength ?? 0) < 0 || ($maxLength ?? 0) < 0) {
            throw new RegularExpressionException('A length cannot be negative.', 0);
        }
    }

    private static function described(int|null $minLength, int|null $maxLength): string
    {
        return match (true) {
            $minLength === null && $maxLength === null => '',
            $minLength === $maxLength => ' of length ' . $minLength,
            $maxLength === null => ' of length ' . $minLength . ' or more',
            $minLength === null => ' of length ' . $maxLength . ' or less',
            default => ' of length ' . $minLength . ' to ' . $maxLength,
        };
    }

    /**
     * $count × $length, no more than Lengths::IMPOSSIBLE: a length that cannot be is never multiplied
     * into a float.
     */
    private static function multiplied(int $count, int $length): int
    {
        return $length > 0 && $count > intdiv(Lengths::IMPOSSIBLE, $length) ? Lengths::IMPOSSIBLE : $count * $length;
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
     * The character a person reads most easily: a small letter, a capital, a digit, other printable
     * ASCII, a space, then a small letter, a letter and a digit beyond ASCII; the lowest of them.
     *
     * @param non-empty-list<string> $characters
     */
    private static function plainest(array $characters): string
    {
        $best = $characters[0];
        $bestKey = [9, 0];

        foreach ($characters as $character) {
            $single = strlen($character) === 1;
            $rank = match (true) {
                $single && $character >= 'a' && $character <= 'z' => 0,
                $single && $character >= 'A' && $character <= 'Z' => 1,
                $single && $character >= '0' && $character <= '9' => 2,
                $single && $character > ' ' && $character < "\x7F" => 3,
                $character === ' ' => 4,
                preg_match('{^\\p{Ll}$}u', $character) === 1 => 5,
                preg_match('{^\\p{L}$}u', $character) === 1 => 6,
                preg_match('{^\\p{N}$}u', $character) === 1 => 7,
                default => 8,
            };
            // the lowest code point of a rank: the same character whatever order the characters came in
            $key = [$rank, $single ? ord($character) : mb_ord($character, 'UTF-8')];

            if ($key < $bestKey) {
                [$best, $bestKey] = [$character, $key];
            }
        }

        return $best;
    }

    /**
     * Whether a part makes one character: classes, types, properties, the dot.
     */
    private static function isCharacter(SyntaxNode $node): bool
    {
        return $node instanceof CharacterClass || $node instanceof CharacterType || $node instanceof UnicodeProperty || $node instanceof ExtendedCharacterClass;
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
        self::checkLengths($minLength, $maxLength);
        $whole = $this->wholeMatch($regex);
        $body = $regex->syntaxTree()->body;
        $aim = $minLength !== null || $maxLength !== null;
        $this->start($regex);
        [$lowest, $highest] = !$aim && $this->plan()->checked ? [0, 0] : $this->lengths($regex, $minLength, $maxLength);
        $this->plan()->checked = $this->plan()->checked || !$aim;

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            if ($attempt > 0) {
                $this->start($regex);
            }

            try {
                $result = $this->node($body, $aim ? $this->randomizer->getInt($lowest, $highest) : null);
            } catch (Unsatisfiable) {
                continue;
            } catch (Accepted $accepted) {
                // (*ACCEPT) outside a call ends the match
                $result = $accepted->text;
            }

            if ((!$aim || $this->fits($result, $minLength, $maxLength)) && preg_match($whole, $result) === 1) {
                return $result;
            }
        }

        throw new NoStringFoundException(
            'No string matching ' . $regex . self::described($minLength, $maxLength)
            . ' was found in ' . $this->attempts . ' attempts.',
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
            'No string in which ' . $regex . ' finds a match' . self::described($minLength, $maxLength) . ' was found.',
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
        self::checkLengths($minLength, $maxLength);

        if ($minLength !== null && $maxLength !== null && $minLength > $maxLength) {
            throw new RegularExpressionException('The minimum length ' . $minLength . ' is greater than the maximum ' . $maxLength . '.', 0);
        }

        $whole = $this->wholeMatch($regex);
        $lowest = $minLength ?? 0;
        // never longer than the generator makes: (a{1000}){1000} would ask for a million characters
        $highest = $maxLength ?? max($lowest, min($this->maxLength, ($regex->maxLength() ?? $regex->minLength() + $this->maxRepetition) + 2));
        $this->start($regex);

        for ($attempt = 0; $attempt < $this->attempts; ++$attempt) {
            $characters = $this->randomizer->getInt(0, 3) === 0 ? null : $this->nearMatch($regex);
            $characters ??= $this->randomCharacters($this->randomizer->getInt($lowest, $highest));
            $result = implode('', $this->mutate($characters, $lowest, $highest));

            // an error (a broken UTF-8 subject) is not a miss
            if ($this->fits($result, $minLength, $maxLength) && preg_match($whole, $result) === 0) {
                return $result;
            }
        }

        throw new NoStringFoundException(
            'No string that ' . $regex . ' does not match' . self::described($minLength, $maxLength)
            . ' was found in ' . $this->attempts . ' attempts.',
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
                        . $regex . self::described($minLength, $maxLength) . ' were found, '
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

    /**
     * The pattern anchored at both ends: the generated string must be matched as a whole. Built from
     * the tree, which has no comments that could swallow the closing parenthesis in x mode.
     */
    private function wholeMatch(RegularExpression $regex): string
    {
        $tree = $regex->syntaxTree();

        return $this->wholes[$tree] ??= "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $regex->modifiers;
    }

    /**
     * The lengths to aim at: the wanted ones within those the pattern can have.
     *
     * @return array{int<0, max>, int<0, max>}
     *
     * @throws RegularExpressionException no string of the pattern can have a wanted length
     */
    private function lengths(RegularExpression $regex, int|null $minLength, int|null $maxLength): array
    {
        $patternMin = $this->partLengths()->min($regex->syntaxTree()->body);
        // a pattern that never ends is left to the attempts to find out
        $patternMin = $patternMin === Lengths::IMPOSSIBLE ? $regex->minLength() : $patternMin;
        $patternMax = $this->partLengths()->max($regex->syntaxTree()->body);
        $lowest = max($minLength ?? 0, $patternMin);
        $highest = $maxLength ?? max($lowest, ($patternMax ?? $patternMin) + $this->maxRepetition);
        $highest = $patternMax === null ? $highest : min($highest, $patternMax);

        if ($patternMin > $this->maxLength) {
            throw new NoStringFoundException(
                'Every string matching ' . $regex . ' is longer than ' . $this->maxLength . '.',
                0,
            );
        }

        if ($lowest > $highest) {
            throw new NoStringFoundException(
                'No string matching ' . $regex . self::described($minLength, $maxLength)
                . ' can exist: its strings have ' . $patternMin . ' to ' . ($patternMax ?? 'any number of') . ' characters.',
                0,
            );
        }

        return [$lowest, $highest];
    }

    private function plan(): Plan
    {
        return $this->plan ?? throw new LogicException('The generator has not started on a pattern.');
    }

    private function partLengths(): Lengths
    {
        return $this->plan()->lengths;
    }

    private function fits(string $string, int|null $minLength, int|null $maxLength): bool
    {
        $length = $this->length($string);

        return $length >= ($minLength ?? 0) && ($maxLength === null || $length <= $maxLength);
    }

    /**
     * Characters, not bytes, in UTF mode.
     *
     * @return int<0, max>
     */
    private function length(string $string): int
    {
        return $this->utf ? Utf8::length($string) : strlen($string);
    }

    /**
     * @return list<string>
     */
    private function split(string $string): array
    {
        // a string of bytes that is valid UTF-8 is changed a character at a time, so it stays valid
        return $this->utf || Utf8::isValid($string) ? Utf8::characters($string) : str_split($string);
    }

    /**
     * The characters of a string the pattern matches, or null if none was found quickly.
     *
     * @return list<string>|null
     */
    private function nearMatch(RegularExpression $regex): array|null
    {
        $whole = $this->wholeMatch($regex);

        for ($try = 0; $try < 5; ++$try) {
            $this->start($regex);

            try {
                $result = $this->node($regex->syntaxTree()->body);
            } catch (Unsatisfiable) {
                continue;
            } catch (Accepted $accepted) {
                $result = $accepted->text;
            }

            if (preg_match($whole, $result) === 1) {
                return $this->split($result);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function randomCharacters(int $length): array
    {
        $result = [];

        for ($i = 0; $i < $length; ++$i) {
            $result[] = $this->randomCharacter();
        }

        return $result;
    }

    /**
     * A character written in the pattern, a printable ASCII or white space one, in UTF mode now and
     * then one beyond ASCII. Without UTF mode no byte beyond ASCII is made up: the string stays valid
     * UTF-8 if the pattern is.
     */
    private function randomCharacter(): string
    {
        $kind = $this->randomizer->getInt(0, 9);

        if ($kind < 3 && $this->alphabet !== []) {
            return $this->alphabet[$this->randomizer->getInt(0, count($this->alphabet) - 1)];
        }

        if ($kind === 9 && $this->utf) {
            $more = self::moreCharacters($this->utf)[0];

            return $more[$this->randomizer->getInt(0, count($more) - 1)];
        }

        $basic = self::basicCharacters();

        return $basic[$this->randomizer->getInt(0, count($basic) - 1)];
    }

    /**
     * One small change, sometimes two or three: a character taken out, put in, changed, or two swapped; then the
     * length brought within the bounds.
     *
     * @param list<string> $characters
     *
     * @return list<string>
     */
    private function mutate(array $characters, int $lowest, int $highest): array
    {
        // mostly one change: the string misses the pattern only just
        $roll = $this->randomizer->getInt(0, 9);

        for ($i = $roll < 6 ? 1 : ($roll < 9 ? 2 : 3); $i > 0; --$i) {
            $count = count($characters);
            $at = $this->randomizer->getInt(0, $count);
            $kind = $count === 0 ? 1 : $this->randomizer->getInt(0, 3);

            if ($kind === 0 || $kind === 2 || $kind === 3) {
                $at = min($at, $count - 1);
            }

            match ($kind) {
                0 => array_splice($characters, $at, 1),
                1 => array_splice($characters, $at, 0, [$this->randomCharacter()]),
                2 => $characters[$at] = $this->randomCharacter(),
                default => $at + 1 < $count
                    ? [$characters[$at], $characters[$at + 1]] = [$characters[$at + 1], $characters[$at]]
                    : $characters[$at] = $this->randomCharacter(),
            };
        }

        while (count($characters) > $highest) {
            array_splice($characters, $this->randomizer->getInt(0, count($characters) - 1), 1);
        }

        while (count($characters) < $lowest) {
            array_splice($characters, $this->randomizer->getInt(0, count($characters)), 0, [$this->randomCharacter()]);
        }

        return array_values($characters);
    }

    private function start(RegularExpression $regex): void
    {
        $tree = $regex->syntaxTree();
        // what depends on the pattern only is worked out once for it
        $prepared = $this->prepared[$tree] ??= $this->prepare($regex);
        [$this->utf, $this->alphabet, $this->groups, $this->names, $this->numbered, $this->plan] = $prepared;
        $modifiers = $regex->modifiers;
        $this->caseless = str_contains($modifiers, 'i');
        $this->dotAll = str_contains($modifiers, 's');
        $this->multiline = str_contains($modifiers, 'm');
        $this->before = '';
        $this->following = 0;
        $this->behind = '';
        $this->scanned = '';
        $this->offsets = [];
        $this->depth = 0;
        $this->steps = 0;
        $this->captures = [];
        $this->calls = [];
        $this->pattern = $tree->body;
    }

    /**
     * @return array{bool, list<string>, array<int|string, Group>, array<string, list<int>>, array<int, non-empty-list<Group>>, Plan}
     */
    private function prepare(RegularExpression $regex): array
    {
        $this->groups = [];
        $this->names = [];
        $this->numbered = [];
        $this->collectGroups($regex->syntaxTree()->body);

        return [
            $regex->isUtf(),
            // the characters of the pattern, whole: é is one even without UTF mode
            array_values(array_unique(
                Utf8::characters($regex->pattern),
            )),
            $this->groups,
            $this->names,
            $this->numbered,
            new Plan(new Lengths($regex->syntaxTree()->body, $this->groups, $this->names, $this->numbered)),
        ];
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
            $node instanceof Backreference => $this->captures[$this->captured($node->group)] ?? throw new Unsatisfiable(),
            $node instanceof Subroutine => $this->call($node->group, $aim, $node->returns),
            $node instanceof Conditional => $this->conditional($node, $aim),
            $node instanceof Verb => match ($node->name) {
                'FAIL', 'F' => throw new Unsatisfiable(),
                'ACCEPT' => throw new Accepted(),
                default => '',
            },
            $node instanceof OptionSetting => $this->setOptions($node->on, $node->off, $node->reset),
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
        $open = array_values(array_filter($branches, fn (Sequence $branch): bool => !$this->plan()->hasEnd($branch) || !$this->ended($branch)));
        $branches = $open === [] ? $branches : $open;

        if ($aim !== null) {
            // the branches that can have the length, if any
            $fitting = array_values(array_filter(
                $branches,
                fn (Sequence $branch): bool => $this->partLengths()->min($branch) <= $aim && ($this->partLengths()->max($branch) ?? $aim) >= $aim,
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
                    '$' => $this->multiline ? null : 2,
                    default => null,
                };

                if ($limit !== null && $after > $limit) {
                    return true;
                }
            }

            $after = min(Lengths::IMPOSSIBLE, $after + $this->partLengths()->min($item));
        }

        return false;
    }

    /**
     * A length for one part among others: within what the part can have, leaving the rest what
     * they need. Out of reach, the nearest.
     *
     * @param int|null $max null for no limit
     * @param int|null $restMax null for no limit
     */
    private function share(int $aim, int $min, int|null $max, int $restMin, int|null $restMax): int
    {
        $low = max($min, $restMax === null ? $min : $aim - $restMax);
        $high = min($max ?? PHP_INT_MAX, $aim - $restMin);

        if ($low > $high) {
            return max($min, min($max ?? PHP_INT_MAX, $aim - $restMin));
        }

        return $this->randomizer->getInt($low, $high);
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
        $captures = $this->captures;
        $options = [$this->caseless, $this->dotAll, $this->multiline];
        $items = $sequence->items;
        [$restMin, $restMax, $plain] = $this->plan()->sequence($sequence);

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
                        $checks[] = [strlen($outer . $result), $item, $this->flags()];
                    }

                    $this->before = $outer . $result;
                    $this->following = min(Lengths::IMPOSSIBLE, $following + $restMin[$i]);

                    try {
                        $part = $this->node(
                            $item,
                            $aim === null ? null : $this->share($aim - $made, $this->partLengths()->min($item), $this->partLengths()->max($item), $restMin[$i], $restMax[$i]),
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

                    $made = $aim === null ? 0 : $this->length($result);
                }

                if ($this->holds($outer . $result, $checks)) {
                    return $result;
                }

                if ($try >= self::RETRIES) {
                    throw new Unsatisfiable();
                }

                $this->captures = $captures;
                [$this->caseless, $this->dotAll, $this->multiline] = $options;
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
            $key = $this->captured($group);
            $text = $this->captures[$key] ?? null;
            $start = $this->offsets[$key] ?? null;

            if ($text === null || $start === null) {
                continue;
            }

            $whole = $outer . $result;

            if (str_starts_with($text, $scanned) || $start < strlen($outer) || $start + strlen($text) > strlen($whole)
                || $this->randomizer->getInt(0, 1) === 0) {
                return $result;
            }

            $rest = $this->length($text) - $this->length($scanned);
            $tail = $rest <= 0 ? '' : ($this->utf ? Utf8::substring($text, -$rest) : substr($text, -$rest));
            $replaced = $scanned . $tail;
            $whole = substr($whole, 0, $start) . $replaced . substr($whole, $start + strlen($text));
            $this->captures[$key] = $replaced;
            $name = is_int($key) ? ($this->groups[$key] ?? null)?->name : null;

            if ($name !== null) {
                $this->captures[$name] = $replaced;
            }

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

        $keep = max(0, $this->length($result) - $this->length($behind));

        return ($this->utf ? Utf8::substring($result, 0, $keep) : substr($result, 0, $keep)) . $behind;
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

    private function flags(): string
    {
        return ($this->utf ? 'u' : '') . ($this->caseless ? 'i' : '') . ($this->dotAll ? 's' : '') . ($this->multiline ? 'm' : '');
    }

    private function literal(Literal $literal): string
    {
        $value = $literal->value();

        if (!$this->caseless || $this->randomizer->getInt(0, 1) === 0) {
            return $value;
        }

        return Utf8::otherCase($value, $this->utf);
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function quantified(Quantified $quantified, int|null $aim): string
    {
        $node = $quantified->node;
        $min = $this->partLengths()->min($node);
        $max = $this->partLengths()->max($node);

        if ($aim === null || $max === 0) {
            $aim = null;
            $times = $this->randomizer->getInt($quantified->min, max($quantified->min, $quantified->max ?? $quantified->min + $this->maxRepetition));
        } else {
            $times = $this->times($quantified, $aim, $min, $max);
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
                $this->following = min(Lengths::IMPOSSIBLE, $following + self::multiplied($left, $min));

                try {
                    $part = $this->node(
                        $node,
                        $aim === null ? null : $this->share($aim - $made, $min, $max, self::multiplied($left, $min), $max === null ? null : self::multiplied($left, $max)),
                    );
                } catch (Accepted $accepted) {
                    $accepted->text = $result . $accepted->text;

                    throw $accepted;
                }

                $result .= $part;
                $made += $aim === null ? 0 : $this->length($part);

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
     * A repeat count with which the repeats can add up to the length; out of reach, the nearest.
     */
    private function times(Quantified $quantified, int $aim, int $min, int|null $max): int
    {
        $low = max($quantified->min, $max === null ? ($aim > 0 ? 1 : 0) : intdiv($aim + $max - 1, $max));
        $high = $min > 0 ? intdiv($aim, $min) : $low + $this->maxRepetition;
        $high = min($high, $quantified->max ?? PHP_INT_MAX);

        if ($low <= $high) {
            return $this->randomizer->getInt($low, $high);
        }

        return max($quantified->min, min($quantified->max ?? PHP_INT_MAX, $low));
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    private function group(Group $group, int|null $aim): string
    {
        if ($group->isAssertion()) {
            // a lookaround consumes nothing; whether it holds is checked by the sequence and at the end.
            // A positive one is made all the same, without its text, so that its groups are set:
            // (?=(\w+))\1 then repeats what the lookahead captured.
            if (in_array($group->kind, [Group::LOOKAHEAD, Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKAHEAD, Group::NON_ATOMIC_LOOKBEHIND], true)) {
                $following = $this->following;
                // what follows a lookaround's text is not known: no end anchor is ruled out
                $this->following = 0;

                try {
                    $this->behind = $this->node($group->body);
                } catch (Accepted $accepted) {
                    $this->behind = $accepted->text;
                } finally {
                    $this->following = $following;
                }
            }

            if ($group->kind === Group::SCAN_SUBSTRING) {
                // made like a lookahead; the sequence then makes the scanned group start with it
                $following = $this->following;
                $this->following = 0;

                try {
                    $this->scanned = $this->node($group->body);
                } catch (Accepted $accepted) {
                    $this->scanned = $accepted->text;
                } finally {
                    $this->following = $following;
                }
            }

            return '';
        }

        $start = strlen($this->before);

        $options = [$this->caseless, $this->dotAll, $this->multiline];

        if ($group->kind === Group::NON_CAPTURING) {
            $this->setOptions($group->on, $group->off, $group->reset);
        }

        try {
            $result = $this->node($group->body, $aim);
        } catch (Accepted $accepted) {
            // the groups open at (*ACCEPT) capture what they made
            $this->capture($group, $accepted->text, $start);

            throw $accepted;
        } finally {
            [$this->caseless, $this->dotAll, $this->multiline] = $options;
        }

        $this->capture($group, $result, $start);

        return $result;
    }

    private function capture(Group $group, string $text, int $start): void
    {
        foreach ([$group->number, $group->name] as $key) {
            if ($key !== null) {
                $this->captures[$key] = $text;
                $this->offsets[$key] = $start;
            }
        }
    }

    /**
     * @throws Accepted (*ACCEPT) was reached
     * @throws Unsatisfiable
     */
    /**
     * @param list<int|string> $returns the groups whose values the call gives back (?1(2,3))
     */
    private function call(int|string $target, int|null $aim, array $returns = []): string
    {
        if (count($this->calls) >= self::DEPTH) {
            throw new Unsatisfiable();
        }

        $node = $target === 0 ? $this->pattern : ($this->groups[$target] ?? null);

        if ($node === null) {
            throw new Unsatisfiable();
        }

        $this->calls[] = $target;
        // a called group is matched again, its captures stay as they were
        $captures = $this->captures;
        $options = [$this->caseless, $this->dotAll, $this->multiline];

        try {
            return $this->node($node instanceof Group ? $node->body : $node, $aim);
        } catch (Accepted $accepted) {
            // (*ACCEPT) ends the call, with what it made so far
            return $accepted->text;
        } finally {
            array_pop($this->calls);
            $inner = $this->captures;
            $this->captures = $captures;

            foreach ($returns as $returned) {
                foreach ([$returned, ...(is_string($returned) ? $this->names[$returned] ?? [] : [])] as $key) {
                    if (isset($inner[$key])) {
                        $this->captures[$key] = $inner[$key];
                    }
                }
            }

            [$this->caseless, $this->dotAll, $this->multiline] = $options;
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
            is_int($condition) => isset($this->captures[$condition]),
            $condition === 'R' => $this->calls !== [],
            str_starts_with($condition, 'R&') => $this->recursingInto(substr($condition, 2)),
            preg_match('{^R(\\d++)$}', $condition, $match) === 1 => end($this->calls) === (int) $match[1],
            str_starts_with($condition, 'VERSION') => self::version($condition),
            default => isset($this->captures[$condition]),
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

        return $this->simplest ? self::plainest($characters) : $characters[$this->randomizer->getInt(0, count($characters) - 1)];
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
        $flags = $this->flags();
        $known = $this->plan()->characters[spl_object_id($node)][$flags] ?? null;

        if ($known !== null) {
            return $known;
        }

        $regex = "\x01\\A(?:" . $node . ")\\z\x01" . $flags;

        if (!isset(self::$characters[$regex])) {
            if (count(self::$characters) >= self::CACHE) {
                self::$characters = [];
            }

            self::$characters[$regex] = self::filter($regex, self::basicCharacters());

            foreach (self::moreCharacters($this->utf) as $range) {
                if (self::$characters[$regex] !== []) {
                    break;
                }

                self::$characters[$regex] = self::filter($regex, $range);
            }
        }

        $characters = self::$characters[$regex];

        if ($characters === []) {
            throw new Unsatisfiable();
        }

        return $this->plan()->characters[spl_object_id($node)][$flags] = $characters;
    }

    private function setOptions(string $on, string $off, bool $reset): string
    {
        if ($reset) {
            $this->caseless = false;
            $this->dotAll = false;
            $this->multiline = false;
        }

        $this->caseless = (str_contains($on, 'i') || $this->caseless) && !str_contains($off, 'i');
        $this->dotAll = (str_contains($on, 's') || $this->dotAll) && !str_contains($off, 's');
        $this->multiline = (str_contains($on, 'm') || $this->multiline) && !str_contains($off, 'm');

        return '';
    }

    /**
     * Whether the innermost call is to a group of the name: (?4) calls a group named A as well.
     */
    private function recursingInto(string $name): bool
    {
        $last = end($this->calls);

        return $last === $name || (is_int($last) && in_array($last, $this->names[$name] ?? [], true));
    }

    /**
     * The capture a backreference repeats: with duplicate names, the first group of the name that
     * is set, as in PCRE.
     */
    private function captured(int|string $group): int|string
    {
        if (is_int($group)) {
            return $group;
        }

        foreach ($this->names[$group] ?? [] as $number) {
            if (isset($this->captures[$number])) {
                return $number;
            }
        }

        return $group;
    }

    private function collectGroups(SyntaxNode $node): void
    {
        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => [$node->body],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };

        if ($node instanceof Group && $node->number !== null) {
            $this->groups[$node->number] ??= $node;
            $this->numbered[$node->number][] = $node;

            if ($node->name !== null) {
                // with duplicate names (J), a call goes to the first group of the name
                $this->groups[$node->name] ??= $node;
                $this->names[$node->name][] = $node->number;
            }
        }

        foreach ($children as $child) {
            $this->collectGroups($child);
        }
    }
}
