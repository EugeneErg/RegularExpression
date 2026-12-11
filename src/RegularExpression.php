<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegularExpression\Analysis\Finding;
use EugeneErg\RegularExpression\Analysis\Linter;
use EugeneErg\RegularExpression\Analysis\Optimization;
use EugeneErg\RegularExpression\Analysis\Optimizer;
use EugeneErg\RegularExpression\Analysis\ReDoSDetector;
use EugeneErg\RegularExpression\Analysis\Vulnerability;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Grammar\ConversionException;
use EugeneErg\RegularExpression\Grammar\GrammarBuilder;
use EugeneErg\RegularExpression\Grammar\GrammarCheck;
use EugeneErg\RegularExpression\Syntax\Explainer;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\PcreGrammar;
use EugeneErg\RegularExpression\Syntax\SyntaxTreeBuilder;
use EugeneErg\RegularExpression\Syntax\VersionRequirements;
use EugeneErg\RegularExpression\Text\Utf8;
use JsonSerializable;
use Stringable;

use function array_key_exists;
use function is_array;
use function is_string;

use const E_WARNING;
use const PCRE_VERSION;
use const PREG_GREP_INVERT;
use const PREG_NO_ERROR;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;
use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;
use const PREG_SPLIT_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

/**
 * A PCRE pattern with its modifiers: matching, replacing and splitting as preg_* do, but with
 * exceptions for every error, and what the pattern consists of: its groups, its lengths, strings
 * that match it.
 *
 *     $date = RegularExpression::fromPattern('/(?<year>\d{4})-(?<month>\d\d)/');
 *     $date->match('on 2024-05')?->group('year');     // "2024"
 *     $date->replace('2024-05', '$2.$1');              // "05.2024"
 *     $date->groups();                                 // [1 => 'year', 2 => 'month']
 *     $date->generate();                               // "7301-58"
 */
final class RegularExpression implements JsonSerializable, Stringable
{
    private const MIRROR_DELIMITERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * @var array<string, Pattern> syntax trees by PCRE version
     */
    private array $trees = [];

    public readonly string $closeDelimiter;

    /**
     * @param string $pattern the pattern without delimiters: a delimiter in it is escaped when written out
     * @param string $modifiers PHP's letters: "iu", "msx" …
     * @param string $openDelimiter "/", "#", "~", or "{" ("(", "[", "<") closed by its mirror
     *
     * @throws RegularExpressionException the pattern does not compile
     */
    public function __construct(
        public readonly string $pattern,
        public readonly string $modifiers = '',
        public readonly string $openDelimiter = '/',
    ) {
        $this->closeDelimiter = self::MIRROR_DELIMITERS[$openDelimiter] ?? $openDelimiter;
        self::compile((string) $this);
    }

    /**
     * The pattern as preg_* take it: "/a+/i".
     */
    public function __toString(): string
    {
        return $this->openDelimiter . $this->delimitedPattern() . $this->closeDelimiter . $this->modifiers;
    }

    /**
     * @throws RegularExpressionException the pattern does not compile
     */
    public static function fromPattern(string $pattern): self
    {
        self::compile($pattern);
        $open = $pattern[0];
        $close = self::MIRROR_DELIMITERS[$open] ?? $open;
        // \A…\z and "s": the pattern may hold line breaks (x mode comments)
        preg_match('{\\A' . preg_quote($open, '{') . '(?<pattern>.*)' . preg_quote($close, '{') . '(?<modifiers>[a-zA-Z]*)\\z}s', $pattern, $match);
        $body = $match['pattern'] ?? '';

        return new self($open === $close ? str_replace('\\' . $open, $open, $body) : $body, $match['modifiers'] ?? '', $open);
    }

    /**
     * A pattern that matches exactly the text.
     *
     * @throws RegularExpressionException
     */
    public static function literal(string $text, string $modifiers = ''): self
    {
        return new self(self::quote($text), $modifiers);
    }

    /**
     * The text as a pattern that matches exactly it, in every mode: like preg_quote(), and white space
     * escaped too, which the x modifier would otherwise drop. Safe inside a character class as well.
     */
    public static function quote(string $text): string
    {
        return (string) preg_replace('{\\s}', '\\\\$0', preg_quote($text));
    }

    /**
     * A pattern with values put in at {{name}}, each matched as plain text — for values from users:
     *
     *     RegularExpression::template('^{{user}}@{{domain}}$', ['user' => $input, 'domain' => 'example.com']);
     *     RegularExpression::template('\b{{word}}\b', ['word' => ['cat', 'dog']], 'i');   // one of the words
     *
     * A list stands for any one of its values. A placeholder without a value, or a value without a
     * placeholder, throws: a typo never leaves a hole in the pattern. Write \{{ for literal braces.
     *
     * @param array<string, float|int|list<float|int|string|Stringable>|string|Stringable> $values
     *
     * @throws RegularExpressionException
     */
    public static function template(string $pattern, array $values, string $modifiers = '', string $openDelimiter = '/'): self
    {
        $used = [];
        $missing = [];
        $result = preg_replace_callback(
            // a placeholder is not preceded by an odd number of backslashes
            '{(?<!\\\\)((?:\\\\\\\\)*+)\\{\\{([A-Za-z_]\\w*+)\\}\\}}',
            static function (array $match) use ($values, &$used, &$missing): string {
                $name = $match[2];

                if (!array_key_exists($name, $values)) {
                    $missing[] = $name;

                    return $match[0];
                }

                $used[$name] = true;
                $value = $values[$name];

                return $match[1] . (is_array($value)
                    // none of no values: nothing matches
                    ? ($value === [] ? '(*FAIL)' : '(?:' . implode('|', array_map(static fn (string|int|float|Stringable $one): string => self::quote((string) $one), $value)) . ')')
                    : self::quote((string) $value));
            },
            $pattern,
        );
        $unused = array_diff(array_keys($values), array_keys($used));

        if ($missing !== [] || $unused !== []) {
            throw new RegularExpressionException(
                trim(($missing === [] ? '' : 'No value for {{' . implode('}}, {{', array_unique($missing)) . '}}. ')
                . ($unused === [] ? '' : 'No placeholder for ' . implode(', ', $unused) . '.')),
                0,
            );
        }

        return new self((string) $result, $modifiers, $openDelimiter);
    }

    /**
     * @throws RegularExpressionException
     */
    private static function compile(string $pattern): void
    {
        set_error_handler(
            /**
             * @throws RegularExpressionException
             */
            static function (int $level, string $message, string $file, int $line): bool {
                if ($level === E_WARNING && str_contains($message, 'preg_match')) {
                    throw new RegularExpressionException($message, null, $file, $line);
                }

                return false;
            },
        );

        try {
            preg_match($pattern, '');
        } finally {
            // set_error_handler() of the old handler would push it again: restore pops this one
            restore_error_handler();
        }
    }

    /**
     * @throws RegularExpressionException the last preg_* call failed (backtrack limit, bad UTF-8 …)
     */
    private static function fail(): never
    {
        throw new RegularExpressionException();
    }

    /**
     * preg_* may report an error without returning false or null.
     *
     * @throws RegularExpressionException
     */
    private static function check(): void
    {
        if (preg_last_error() !== PREG_NO_ERROR) {
            self::fail();
        }
    }

    public function jsonSerialize(): string
    {
        return (string) $this;
    }

    public function withModifiers(string $modifiers): self
    {
        return new self($this->pattern, $modifiers, $this->openDelimiter);
    }

    /**
     * @throws RegularExpressionException
     */
    public function matches(string $subject, int $offset = 0): bool
    {
        $found = preg_match((string) $this, $subject, offset: $offset);
        self::check();

        return $found === 1;
    }

    /**
     * The first match, null if there is none.
     *
     * @throws RegularExpressionException
     */
    public function match(string $subject, int $offset = 0): MatchResult|null
    {
        $found = preg_match((string) $this, $subject, $match, PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL, $offset);
        self::check();

        return $found === 1 ? MatchResult::fromPreg($match) : null;
    }

    /**
     * Every match, one after another.
     *
     * @return list<MatchResult>
     *
     * @throws RegularExpressionException
     */
    public function matchAll(string $subject, int $offset = 0): array
    {
        preg_match_all((string) $this, $subject, $matches, PREG_SET_ORDER|PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL, $offset);
        self::check();

        return array_map(MatchResult::fromPreg(...), $matches);
    }

    /**
     * Replaces the matches: with a string, where $1 or ${name} stand for groups, or with what a
     * callback makes of each match.
     *
     * @template S of string|array<array-key, string>
     *
     * @param S $subject one string, or several: their keys are kept
     * @param callable(MatchResult): string|string $replacement
     * @param int $limit the most replacements in each subject, -1 for all
     *
     * @param-out int $count how many were made
     *
     * @return (S is string ? string : array<array-key, string>)
     *
     * @throws RegularExpressionException
     */
    public function replace(string|array $subject, string|callable $replacement, int $limit = -1, int|null &$count = null): string|array
    {
        $count = 0;

        $result = is_string($replacement)
            ? preg_replace((string) $this, $replacement, $subject, $limit, $count)
            : preg_replace_callback(
                (string) $this,
                static fn (array $match): string => $replacement(MatchResult::fromPreg($match)),
                $subject,
                $limit,
                $count,
                PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL,
            );
        self::check();

        return $result ?? self::fail();
    }

    /**
     * The subjects the pattern matches, or with $invert those it does not; keys are kept.
     *
     * @param array<array-key, string> $subjects
     *
     * @return array<array-key, string>
     *
     * @throws RegularExpressionException
     */
    public function filter(array $subjects, bool $invert = false): array
    {
        $result = preg_grep((string) $this, $subjects, $invert ? PREG_GREP_INVERT : 0);
        self::check();

        return array_filter($result === false ? self::fail() : $result, is_string(...));
    }

    /**
     * The parts between the matches.
     *
     * @param int $limit the most parts, -1 for all
     * @param bool $withoutEmpty leave out empty parts
     * @param bool $withDelimiters put the groups of the matches between the parts
     *
     * @return list<string>
     *
     * @throws RegularExpressionException
     */
    public function split(string $subject, int $limit = -1, bool $withoutEmpty = false, bool $withDelimiters = false): array
    {
        $parts = preg_split(
            (string) $this,
            $subject,
            $limit,
            ($withoutEmpty ? PREG_SPLIT_NO_EMPTY : 0)|($withDelimiters ? PREG_SPLIT_DELIM_CAPTURE : 0),
        );
        self::check();

        return $parts === false ? self::fail() : $parts;
    }

    /**
     * The parts between the matches, with where they start.
     *
     * @return list<Capture>
     *
     * @throws RegularExpressionException
     */
    public function splitWithOffsets(string $subject, int $limit = -1, bool $withoutEmpty = false, bool $withDelimiters = false): array
    {
        $parts = preg_split(
            (string) $this,
            $subject,
            $limit,
            PREG_SPLIT_OFFSET_CAPTURE|($withoutEmpty ? PREG_SPLIT_NO_EMPTY : 0)|($withDelimiters ? PREG_SPLIT_DELIM_CAPTURE : 0),
        );
        self::check();
        $result = [];

        foreach ($parts === false ? self::fail() : $parts as [$text, $offset]) {
            $result[] = new Capture($text, $offset);
        }

        return $result;
    }

    /**
     * The syntax tree of the pattern, read once.
     *
     * @param string|null $pcreVersion read the pattern as this PCRE2 version does, such as "10.43"; the
     *                                 installed one by default. It matters for {,3} and spaces in braces:
     *                                 quantifiers since 10.43, text before.
     *
     * @throws RegularExpressionException the pattern could not be read
     */
    public function syntaxTree(string|null $pcreVersion = null): Pattern
    {
        $version = $pcreVersion ?? explode(' ', PCRE_VERSION)[0];

        if (isset($this->trees[$version])) {
            return $this->trees[$version];
        }

        $utf = $this->isUtf();
        $mode = str_contains($this->modifiers, 'x') ? PcreGrammar::MODE_EXTENDED : PcreGrammar::MODE_NORMAL;
        // the grammar reads UTF-8: a pattern of bytes is read as Latin-1, one character per byte
        $source = $utf ? $this->pattern : Utf8::fromLatin1($this->pattern);

        try {
            $root = (new Parser(PcreGrammar::grammar($mode, version_compare($version, '10.43', '>='))))->parse($source);
        } catch (ParseException $exception) {
            throw new RegularExpressionException('Cannot read the pattern ' . $this . ': ' . $exception->getMessage(), 0, previous: $exception);
        }

        return $this->trees[$version] = (new SyntaxTreeBuilder($utf, str_contains($this->modifiers, 'n')))->build($root);
    }

    /**
     * Whether characters are UTF-8 code points: the u modifier or (*UTF) at the start.
     */
    public function isUtf(): bool
    {
        return str_contains($this->modifiers, 'u')
            || preg_match('{^(?:\\(\\*[A-Z_0-9=]++\\))*?\\(\\*UTF8?\\)}', $this->pattern) === 1;
    }

    /**
     * The same pattern written back from its syntax tree, in a canonical form.
     *
     * @throws RegularExpressionException
     */
    public function normalize(): self
    {
        return new self((string) $this->syntaxTree(), $this->modifiers, $this->openDelimiter);
    }

    /**
     * The syntax the pattern uses that not every PCRE2 release has, with the release that brought each:
     *
     *     RegularExpression::fromPattern('/(*pla:a)(?1(2))/')->pcreRequirements();
     *     // ['calls that return groups: (?1(2,3))' => '10.47', 'alphabetic assertion names: …' => '10.33']
     *
     * @return array<string, string> feature => PCRE2 version, the newest first
     *
     * @throws RegularExpressionException
     */
    public function pcreRequirements(): array
    {
        return (new VersionRequirements())->of($this);
    }

    /**
     * The oldest PCRE2 release that reads the pattern as the installed one does: "10.30" for a pattern
     * that needs nothing newer.
     *
     * @throws RegularExpressionException
     */
    public function minimumPcreVersion(): string
    {
        return array_values($this->pcreRequirements())[0] ?? '10.30';
    }

    /**
     * The pattern as a parser: a parsing expression grammar whose named groups are the nodes of the
     * tree, which PCRE cannot give, since it keeps nothing of what a recursion matched.
     *
     *     $regex = RegularExpression::fromPattern('/(?(DEFINE)(?<sum>(?&value)(?:\+(?&value))*)(?<value>\d+|\((?&sum)\)))(?&sum)/');
     *     (new Parser($regex->toGrammar()))->parse('1+(2+3)');   // pattern > sum > value, value > sum > …
     *
     * (?&name), (?1) and (?R) become references to rules, and the parts between them stay patterns
     * that PCRE matches with its backtracking. The grammar reads the whole subject, from its start.
     * Where calls meet a choice or a repeat it does not backtrack, as a PEG never does: a branch
     * that matches is taken for good, a repeat repeats as often as it can. grammarMismatches()
     * finds where this parts it from the pattern.
     *
     * @throws ConversionException for what a grammar cannot say: a backreference, a condition other
     *                             than DEFINE, a lazy repeat or a lookbehind around calls
     * @throws RegularExpressionException
     */
    public function toGrammar(): Grammar
    {
        return (new GrammarBuilder())->build($this);
    }

    /**
     * Subjects the grammar of toGrammar() and the pattern, matched whole, read differently: from
     * strings the pattern matches and near misses, shortest first. [] when none was found, which is
     * a good sign but not a proof.
     *
     * @return list<string>
     *
     * @throws ConversionException
     * @throws RegularExpressionException
     */
    public function grammarMismatches(int $samples = 200, int $seed = 1): array
    {
        return GrammarCheck::mismatches($this, $this->toGrammar(), $samples, $seed);
    }

    /**
     * The repeats that make PCRE backtrack without end (ReDoS), each with an input that proves it:
     *
     *     RegularExpression::fromPattern('/^(\w+\s?)*$/')->findReDoS()[0]->attack;   // "axaxax…ax!"
     *
     * A repeat is reported only when PCRE itself exhausts the backtrack limit on the input built for
     * it, so there are no false alarms; an empty list is not a proof of safety.
     *
     * @param float $seconds the search stops after this time: a pattern with very many repeats may not be searched through
     *
     * @return list<Vulnerability>
     *
     * @throws RegularExpressionException
     */
    public function findReDoS(float $seconds = 5.0): array
    {
        return (new ReDoSDetector())->find($this, $seconds);
    }

    /**
     * The parts of the pattern that are most likely mistakes, and those that can be written plainer:
     *
     *     RegularExpression::fromPattern('/^a|b$/')->lint()[0]->fix;   // "^(?:a|b)$"
     *
     * @param float $reDoSSeconds time for the ReDoS search; 0 leaves it out
     *
     * @return list<Finding>
     *
     * @throws RegularExpressionException
     */
    public function lint(float $reDoSSeconds = 1.0): array
    {
        return (new Linter())->lint($this, $reDoSSeconds);
    }

    /**
     * The same pattern written shorter, with what was changed:
     *
     *     RegularExpression::fromPattern('/(?:[0-9][0-9][0-9][0-9])|(?:a|b)/')->optimize()->optimized;   // /\d{4}|[ab]/
     *
     * Only rewrites that keep every match the same are made, groups and offsets included; PCRE
     * checks it on strings made from both patterns, and a rewrite it disagrees with is dropped.
     *
     * @throws RegularExpressionException
     */
    public function optimize(): Optimization
    {
        return (new Optimizer())->optimize($this);
    }

    /**
     * The pattern in plain English, one part per line:
     *
     *     RegularExpression::fromPattern('/(?<year>\d{4})-(\d\d)?/')->explain();
     *     // - group 1 "year":
     *     //   - a digit, 4 times
     *     // - "-"
     *     // - optional group 2:
     *     //   - a digit, 2 times
     *
     * @throws RegularExpressionException
     */
    public function explain(): string
    {
        return (new Explainer())->explain($this->syntaxTree(), $this->modifiers);
    }

    /**
     * The capturing groups: number => name, or null for a group without a name.
     *
     * @return array<int, string|null>
     *
     * @throws RegularExpressionException
     */
    public function groups(): array
    {
        return $this->syntaxTree()->groups;
    }

    /**
     * The fewest characters a match can have.
     *
     * @return int<0, max>
     *
     * @throws RegularExpressionException
     */
    public function minLength(): int
    {
        return $this->syntaxTree()->getMinLength();
    }

    /**
     * The most characters a match can have, null if there is no limit or it is not known.
     *
     * @return int<0, max>|null
     *
     * @throws RegularExpressionException
     */
    public function maxLength(): int|null
    {
        return $this->syntaxTree()->getMaxLength();
    }

    /**
     * A random string the whole pattern matches; see StringGenerator for how and its limits.
     *
     *     $re->generate(minLength: 8, maxLength: 12);
     *
     * @param int<0, max>|null $minLength the fewest characters (code points in UTF mode, bytes otherwise)
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found
     */
    public function generate(int|null $minLength = null, int|null $maxLength = null, StringGenerator|null $generator = null): string
    {
        return ($generator ?? new StringGenerator())->generate($this, $minLength, $maxLength);
    }

    /**
     * A random string in which the pattern finds a match, as preg_match() searches: for patterns that
     * look for something in a text, such as (And|Or)(?=[A-Z]), which no string matches as a whole.
     *
     * @param int<0, max>|null $minLength the fewest characters of the whole string
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found
     */
    public function generateContaining(int|null $minLength = null, int|null $maxLength = null, StringGenerator|null $generator = null): string
    {
        return ($generator ?? new StringGenerator())->generateContaining($this, $minLength, $maxLength);
    }

    /**
     * A random string the whole pattern does not match, most often one that misses it only just.
     *
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found
     */
    public function generateNonMatching(int|null $minLength = null, int|null $maxLength = null, StringGenerator|null $generator = null): string
    {
        return ($generator ?? new StringGenerator())->generateNonMatching($this, $minLength, $maxLength);
    }

    /**
     * Different random strings, all matching the whole pattern, or with $matching false all not.
     *
     *     $re->generateMany(10, minLength: 4);
     *
     * @param int $count how many, at least one
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @return non-empty-list<string>
     *
     * @throws RegularExpressionException fewer were found
     */
    public function generateMany(
        int $count,
        int|null $minLength = null,
        int|null $maxLength = null,
        bool $matching = true,
        StringGenerator|null $generator = null,
    ): array {
        return ($generator ?? new StringGenerator())->generateMany($this, $count, $minLength, $maxLength, $matching);
    }

    /**
     * Escapes the delimiter where the pattern has it unescaped: after an even number of backslashes.
     * An escaped delimiter ("\/") is already a literal and stays as it is.
     */
    private function delimitedPattern(): string
    {
        if ($this->openDelimiter !== $this->closeDelimiter) {
            return $this->pattern;
        }

        return (string) preg_replace(
            '{(?<!\\\\)((?:\\\\\\\\)*+)' . preg_quote($this->openDelimiter, '{') . '}',
            '$1\\\\' . $this->openDelimiter,
            $this->pattern,
        );
    }
}
