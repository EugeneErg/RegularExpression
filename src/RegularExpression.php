<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use Closure;
use JsonSerializable;
use Stringable;

use function is_array;
use function is_int;
use function strlen;

use const E_WARNING;
use const PREG_GREP_INVERT;
use const PREG_OFFSET_CAPTURE;
use const PREG_SET_ORDER;
use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;
use const PREG_SPLIT_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

readonly class RegularExpression implements JsonSerializable, Stringable
{
    public const PCRE_CASELESS = 1;

    public const PCRE_MULTILINE = 2;

    public const PCRE_DOTALL = 4;

    public const PCRE_EXTENDED = 8;

    public const PCRE_ANCHORED = 16;

    public const PCRE_DOLLAR_ENDONLY = 32;

    public const PCRE_EXTRA = 64;

    public const PCRE_UNGREEDY = 512;

    public const PCRE_UTF8 = 2048;

    public const PCRE_NO_AUTO_CAPTURE = 4096;

    public const PCRE_DUPNAMES = 128;

    public const PCRE_STUDY = 8192;

    public const MODIFIER_MAPPING = [
        'i' => self::PCRE_CASELESS,
        'm' => self::PCRE_MULTILINE,
        's' => self::PCRE_DOTALL,
        'x' => self::PCRE_EXTENDED,
        'u' => self::PCRE_UTF8,
        'U' => self::PCRE_UNGREEDY,
        'D' => self::PCRE_DOLLAR_ENDONLY,
        'S' => self::PCRE_STUDY,
        'A' => self::PCRE_ANCHORED,
        'X' => self::PCRE_EXTRA,
        'J' => self::PCRE_DUPNAMES,
        'n' => self::PCRE_NO_AUTO_CAPTURE,
    ];

    private const MIRROR_DELIMITERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * @throws RegularExpressionException
     */
    public function __construct(
        public string $openDelimiter,
        public string $pattern,
        public string $closeDelimiter,
        public int $modifiers = 0,
    ) {
        self::checkPattern((string) $this);
    }

    public function __toString(): string
    {
        return "{$this->openDelimiter}{$this->delimiterPattern()}{$this->closeDelimiter}{$this->modifiersAsString()}";
    }

    /**
     * @throws RegularExpressionException
     */
    public static function fromPattern(string $pattern): static
    {
        self::checkPattern($pattern);
        $openDelimiter = $pattern[0];
        $closeDelimiter = self::MIRROR_DELIMITERS[$openDelimiter] ?? $openDelimiter;
        $modifiers = preg_quote(implode('', array_keys(self::MODIFIER_MAPPING)));
        $quoteOpenDelimiter = preg_quote($openDelimiter);
        $quoteCloseDelimiter = preg_quote($closeDelimiter);
        // \A…\z and "s": the pattern may hold line breaks (x mode comments)
        $mirrorPattern = "{\\A{$quoteOpenDelimiter}(?<result_pattern>.*){$quoteCloseDelimiter}(?<result_modifiers>[{$modifiers}]*)\\z}s";
        preg_match($mirrorPattern, $pattern, $matches);
        $resultPattern = self::unDelimiterPattern($matches['result_pattern'], $openDelimiter, $closeDelimiter);
        $resultModifiers = $matches['result_modifiers'];

        /** @@phpstan-ignore-next-line */
        return new static($openDelimiter, $resultPattern, $closeDelimiter, static::modifiersFromString($resultModifiers));
    }

    /**
     * @throws RegularExpressionException
     */
    public static function fromString(string $value): static
    {
        /** @@phpstan-ignore-next-line */
        return new static('{', preg_quote($value), '}');
    }

    private static function modifiersFromString(string $flags): int
    {
        $result = 0;
        $length = strlen($flags);

        for ($i = 0; $i < $length; ++$i) {
            $result |= self::MODIFIER_MAPPING[$flags[$i]] ?? 0;
        }

        return $result;
    }

    private static function unDelimiterPattern(string $pattern, string $openDelimiter, string $closeDelimiter): string
    {
        return $openDelimiter === $closeDelimiter
            ? str_replace("\\{$openDelimiter}", $openDelimiter, $pattern)
            : $pattern;
    }

    /**
     * @throws RegularExpressionException
     */
    private static function checkPattern(string $pattern): void
    {
        set_error_handler(
            /**
             * @throws RegularExpressionException
             */
            static function (int $level, string $message, string $file, int $line) {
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

    public function jsonSerialize(): string
    {
        return $this->__toString();
    }

    /**
     * @return array<string>
     */
    public function match(string $subject, int $offset = 0): array
    {
        preg_match((string) $this, $subject, $match, PREG_UNMATCHED_AS_NULL, $offset);

        return $this->prepareMatch($match);
    }

    /**
     * @return array<OffsetCapture>
     */
    public function matchOffsetCapture(string $subject, int $offset = 0): array
    {
        preg_match(
            (string) $this,
            $subject,
            $match,
            PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL,
            $offset,
        );

        return $this->prepareMatchOffsetCapture($match);
    }

    /**
     * @return array<array<string>>
     */
    public function matchAll(string $subject, int $offset = 0, bool $setOrder = false): array
    {
        preg_match_all(
            (string) $this,
            $subject,
            $matches,
            PREG_UNMATCHED_AS_NULL|($setOrder ? PREG_SET_ORDER : 0),
            $offset,
        );
        $result = [];

        foreach ($matches as $key => $match) {
            $result[$key] = $this->prepareMatch($match);
        }

        return $result;
    }

    /**
     * @return array<array<OffsetCapture>>
     */
    public function matchOffsetCaptureAll(string $subject, int $offset = 0, bool $setOrder = false): array
    {
        preg_match_all(
            (string) $this,
            $subject,
            $matches,
            PREG_UNMATCHED_AS_NULL|PREG_OFFSET_CAPTURE|($setOrder ? PREG_SET_ORDER : 0),
            $offset,
        );
        $result = [];

        foreach ($matches as $key => $match) {
            if (is_array($match)) {
                $result[$key] = $this->prepareMatchOffsetCapture($match);
            }
        }

        return $result;
    }

    public function replace(
        string $subject,
        string $replacement,
        int|null $limit = null,
        bool $filter = false,
    ): ResultCount|null {
        $result = $filter
            ? preg_filter((string) $this, $replacement, $subject, $limit ?? -1, $count)
            : preg_replace((string) $this, $replacement, $subject, $limit ?? -1, $count);

        return $result === null ? null : new ResultCount($count, $result);
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string $replacement gets the groups that took part
     *                                                                               in the match, as OffsetCapture with $offsetCapture
     */
    public function replaceCallback(
        string $subject,
        callable $replacement,
        int|null $limit = null,
        bool $offsetCapture = false,
    ): ResultCount {
        $result = preg_replace_callback(
            (string) $this,
            $this->callback($replacement, $offsetCapture),
            $subject,
            $limit ?? -1,
            $count,
            PREG_UNMATCHED_AS_NULL|($offsetCapture ? PREG_OFFSET_CAPTURE : 0),
        );

        return new ResultCount($count, $result ?? throw new RegularExpressionException());
    }

    public function multiReplace(
        Strings $subject,
        string $replacement,
        int|null $limit = null,
        bool $filter = false,
    ): ResultsCount {
        $result = $filter
            ? preg_filter((string) $this, $replacement, $subject->items, $limit ?? -1, $count)
            : preg_replace((string) $this, $replacement, $subject->items, $limit ?? -1, $count);

        return new ResultsCount($count, new Strings(...$result));
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string $replacement
     */
    public function multiReplaceCallback(
        Strings $subject,
        callable $replacement,
        int|null $limit = null,
        bool $offsetCapture = false,
    ): ResultsCount {
        $result = preg_replace_callback(
            (string) $this,
            $this->callback($replacement, $offsetCapture),
            $subject->items,
            $limit ?? -1,
            $count,
            PREG_UNMATCHED_AS_NULL|($offsetCapture ? PREG_OFFSET_CAPTURE : 0),
        );

        return new ResultsCount($count, new Strings(...$result));
    }

    /**
     * @return array<string>
     */
    public function grep(Strings $strings, bool $invert = false): array
    {
        $result = preg_grep((string) $this, $strings->items, $invert ? PREG_GREP_INVERT : 0);

        return $result === false ? throw new RegularExpressionException() : array_filter($result, is_string(...));
    }

    /**
     * @return list<string>
     */
    public function split(
        string $subject,
        int|null $limit = null,
        bool $withoutEmpty = false,
        bool $delimiterCapture = false,
    ): array {
        $result = preg_split(
            (string) $this,
            $subject,
            $limit ?? -1,
            ($withoutEmpty ? PREG_SPLIT_NO_EMPTY : 0)|($delimiterCapture ? PREG_SPLIT_DELIM_CAPTURE : 0),
        );

        return $result === false ? throw new RegularExpressionException() : $result;
    }

    /**
     * @return OffsetCapture[]
     */
    public function splitOffsetCapture(
        string $subject,
        int|null $limit = null,
        bool $withoutEmpty = false,
        bool $delimiterCapture = false,
    ): array {
        $result = preg_split(
            (string) $this,
            $subject,
            $limit ?? -1,
            PREG_SPLIT_OFFSET_CAPTURE
                |($withoutEmpty ? PREG_SPLIT_NO_EMPTY : 0)
                |($delimiterCapture ? PREG_SPLIT_DELIM_CAPTURE : 0),
        );

        if ($result === false) {
            throw new RegularExpressionException();
        }

        return array_map(static fn (array $part): OffsetCapture => new OffsetCapture($part[0], $part[1]), $result);
    }

    private function modifiersAsString(): string
    {
        $result = '';

        foreach (self::MODIFIER_MAPPING as $flagChar => $flagValue) {
            if (($this->modifiers&$flagValue) !== 0) {
                $result .= $flagChar;
            }
        }

        return $result;
    }

    /**
     * Escapes the delimiter where the pattern has it unescaped: after an even number of backslashes.
     * An escaped delimiter ("\/") is already a literal and stays as it is.
     */
    private function delimiterPattern(): string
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

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string $replacement
     *
     * @return Closure(array<int|string, mixed>): string
     */
    private function callback(callable $replacement, bool $offsetCapture): Closure
    {
        return $offsetCapture
            ? fn (array $match): string => $replacement($this->prepareMatchOffsetCapture($match))
            : fn (array $match): string => $replacement($this->prepareMatch($match));
    }

    /**
     * The groups that took part in the match.
     *
     * @param array<int|string, mixed> $match
     *
     * @return array<int|string, string>
     */
    private function prepareMatch(array $match): array
    {
        return array_filter($match, is_string(...));
    }

    /**
     * The groups that took part in the match, with their offsets.
     *
     * @param array<int|string, mixed> $match
     *
     * @return array<int|string, OffsetCapture>
     */
    private function prepareMatchOffsetCapture(array $match): array
    {
        $result = [];

        foreach ($match as $key => $value) {
            if (is_array($value) && \is_string($value[0] ?? null) && is_int($value[1] ?? null)) {
                $result[$key] = new OffsetCapture($value[0], $value[1]);
            }
        }

        return $result;
    }
}
