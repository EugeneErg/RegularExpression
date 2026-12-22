<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use EugeneErg\RegularExpression\Syntax\Names;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Part;
use EugeneErg\RegularExpression\Syntax\Reader;
use EugeneErg\RegularExpression\Syntax\Template;
use EugeneErg\RegularExpression\Syntax\Transformer;
use JsonSerializable;
use Stringable;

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
 *     (new StringGenerator())->generate($date);                               // "7301-58"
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
        // PHP passes over white space before the delimiter, and spaces and line breaks among the modifiers
        $pattern = ltrim($pattern, " \t\n\r\v\f");
        $open = $pattern[0];
        $close = self::MIRROR_DELIMITERS[$open] ?? $open;
        // \A…\z and "s": the pattern may hold line breaks (x mode comments)
        preg_match('{\\A' . preg_quote($open, '{') . '(?<pattern>.*)' . preg_quote($close, '{') . '(?<modifiers>[a-zA-Z \\n\\r]*)\\z}s', $pattern, $match);
        $body = $match['pattern'] ?? '';

        return new self($open === $close ? str_replace('\\' . $open, $open, $body) : $body, str_replace([' ', "\n", "\r"], '', $match['modifiers'] ?? ''), $open);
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
        return Template::quote($text);
    }

    /**
     * A pattern with values put in at {{name}}. Text is matched as it is — for values from users:
     *
     *     RegularExpression::template('^{{user}}@{{domain}}$', ['user' => $input, 'domain' => 'example.com']);
     *     RegularExpression::template('\b{{word}}\b', ['word' => ['cat', 'dog']], 'i');   // one of the words
     *
     * A RegularExpression goes in as a part of the pattern, to build one of others:
     *
     *     $date = RegularExpression::fromPattern('/(\d{4})-(\d\d)-(\d\d)/');
     *     $time = RegularExpression::fromPattern('/(?<hour>\d\d):\d\d/i');
     *     RegularExpression::template('^{{date}}T{{time}}$', ['date' => $date, 'time' => $time]);
     *
     * A part keeps its meaning: it is grouped, so {{part}}+ repeats it whole; its options (i, m, s,
     * x, n, U) hold inside it only, and the template's do not reach in; its group numbers, and those
     * of the template after it, move to where the groups now stand. A part cannot go into a character
     * class or a branch reset, call the whole pattern with (?R) or have start options such as (*UTF);
     * it must agree with the template on u, D and A; a group name given twice throws, unless the
     * template has J — ->prefixed() renames a part's groups.
     *
     * A list stands for any one of its values. A placeholder without a value, or a value without a
     * placeholder, throws: a typo never leaves a hole in the pattern. Write \{{ for literal braces.
     *
     * @param array<string, float|int|list<float|int|RegularExpression|string|Stringable>|RegularExpression|string|Stringable> $values
     *
     * @throws RegularExpressionException
     */
    public static function template(string $pattern, array $values, string $modifiers = '', string $openDelimiter = '/'): self
    {
        $part = static fn (float|int|self|string|Stringable $value): float|int|Part|string|Stringable => $value instanceof self
            ? new Part($value->syntaxTree(), $value->modifiers, (string) $value)
            : $value;
        $given = [];

        foreach ($values as $name => $value) {
            $given[$name] = is_array($value) ? array_map($part, $value) : $part($value);
        }

        return new self(Template::fill($pattern, $given, $modifiers), $modifiers, $openDelimiter);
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
                    throw new InvalidPatternException($message, null, $file, $line);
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

    /**
     * The same pattern with its group names prefixed, the references to them too: to put one part
     * into a template twice.
     *
     *     $time->prefixed('start_');   // (?<start_hour>\d\d):\d\d
     *
     * @throws RegularExpressionException the prefix does not start a name: a letter or an underscore,
     *                                    then letters, digits and underscores
     */
    public function prefixed(string $prefix): self
    {
        if (preg_match('{^[A-Za-z_]\\w*+$}D', $prefix) !== 1) {
            throw new RegularExpressionException('A group name cannot start with "' . $prefix . '".', 0);
        }

        $tree = Transformer::transform($this->syntaxTree(), static fn (SyntaxNode $node): SyntaxNode => Names::prefix($node, $prefix), $this->modifiers);

        return new self((string) $tree, $this->modifiers, $this->openDelimiter);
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

        return $this->trees[$version] = Reader::read($this->pattern, $this->modifiers, $version, (string) $this);
    }

    /**
     * Whether characters are UTF-8 code points: the u modifier or (*UTF) at the start.
     */
    public function isUtf(): bool
    {
        return Reader::isUtf($this->pattern, $this->modifiers);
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
