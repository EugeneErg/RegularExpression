<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function array_unique;
use function array_values;
use function count;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function sprintf;
use function str_contains;
use function strlen;
use function strrpos;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const PREG_OFFSET_CAPTURE;

/**
 * What may follow where a pattern is being written: escapes after a backslash, properties in \p{, POSIX
 * classes in [:, groups after (?, names of groups where one is called, modifiers after the delimiter.
 *
 * @internal
 *
 * @phpstan-type Item array{text: string, label: string, detail: string}
 */
final class Completer
{
    private const ESCAPES = [
        '\\d', '\\D', '\\w', '\\W', '\\s', '\\S', '\\h', '\\H', '\\v', '\\V', '\\R', '\\N', '\\X',
        '\\b', '\\B', '\\A', '\\z', '\\Z', '\\G', '\\K', '\\n', '\\r', '\\t', '\\f', '\\e',
    ];

    private const ESCAPES_IN_CLASS = ['\\d', '\\D', '\\w', '\\W', '\\s', '\\S', '\\h', '\\H', '\\v', '\\V', '\\n', '\\r', '\\t', '\\f', '\\e'];

    /**
     * the escapes that go on, with what they are.
     */
    private const OPEN_ESCAPES = ['\\p{' => 'a Unicode property', '\\P{' => 'not a Unicode property', '\\x{' => 'a character by its code point'];

    private const PROPERTIES = [
        'L', 'Lu', 'Ll', 'Lt', 'Lm', 'Lo', 'L&', 'M', 'Mn', 'Mc', 'Me', 'N', 'Nd', 'Nl', 'No', 'P', 'Pc', 'Pd', 'Ps', 'Pe', 'Pi', 'Pf', 'Po',
        'S', 'Sm', 'Sc', 'Sk', 'So', 'Z', 'Zs', 'Zl', 'Zp', 'C', 'Cc', 'Cf', 'Cn', 'Co', 'Any', 'Xan', 'Xps', 'Xsp', 'Xwd',
        'Arabic', 'Armenian', 'Bengali', 'Cherokee', 'Common', 'Cyrillic', 'Devanagari', 'Ethiopic', 'Georgian', 'Greek', 'Gujarati', 'Gurmukhi',
        'Han', 'Hangul', 'Hebrew', 'Hiragana', 'Inherited', 'Kannada', 'Katakana', 'Khmer', 'Lao', 'Latin', 'Malayalam', 'Mongolian', 'Myanmar',
        'Sinhala', 'Syriac', 'Tamil', 'Telugu', 'Thaana', 'Thai', 'Tibetan',
    ];

    private const POSIX = [
        'alnum' => 'letters and digits', 'alpha' => 'letters', 'ascii' => 'characters 0 to 127', 'blank' => 'space and tab', 'cntrl' => 'control characters',
        'digit' => 'digits', 'graph' => 'what is seen, without space', 'lower' => 'lower case letters', 'print' => 'what is seen, and space',
        'punct' => 'punctuation', 'space' => 'white space', 'upper' => 'upper case letters', 'word' => 'letters, digits and _', 'xdigit' => 'hexadecimal digits',
    ];

    private const GROUPS = [
        '(?:' => 'a group that captures nothing',
        '(?<' => 'a group with a name: (?<year>…)',
        '(?=' => 'followed by',
        '(?!' => 'not followed by',
        '(?<=' => 'preceded by',
        '(?<!' => 'not preceded by',
        '(?>' => 'an atomic group: never backtracked into',
        '(?|' => 'alternatives that share group numbers',
        '(?i:' => 'a group in any case',
        '(?(' => 'if a group is set, or something follows: (?(1)…|…)',
        '(?R)' => 'the whole pattern again',
        '(?&' => 'the pattern of a named group again: (?&name)',
        '(?#' => 'a comment: (?#…)',
    ];

    private const VERBS = [
        '(*SKIP)' => 'if the rest fails, start again after this point',
        '(*FAIL)' => 'fail here and backtrack',
        '(*ACCEPT)' => 'end the match successfully here',
        '(*COMMIT)' => 'if the rest fails, the whole match fails',
        '(*PRUNE)' => 'if the rest fails, try the next start position',
        '(*THEN)' => 'if the rest fails, try the next alternative',
    ];

    private const MODIFIERS = [
        'i' => 'letters in any case',
        'u' => 'UTF-8: characters, not bytes; \\d, \\w and \\s are Unicode ones',
        'D' => '$ is the very end, not before a final line break too',
        'm' => '^ and $ at line breaks too',
        's' => 'a dot takes line breaks too',
        'x' => 'white space and # comments are left out',
        'n' => 'plain groups capture nothing; since PHP 8.2',
        'A' => 'a match starts where the search does',
        'U' => 'repeats are lazy, those with ? greedy',
        'J' => 'two groups may have one name',
        'S' => 'nothing since PHP 7.3: patterns are always studied',
    ];

    private const CLOSING = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * @var array<string, string>
     */
    private array $words = [];

    /**
     * Where the pattern starts and ends in the string, without delimiters.
     *
     * @return array{int, int|null} the end is null when there are no modifiers to write: no delimiter, or not closed yet
     */
    private static function bounds(Occurrence $pattern, string $value): array
    {
        if ($pattern->fragment) {
            return [$pattern->start, null];
        }

        $start = $pattern->start;

        if ($pattern->regex instanceof RegularExpression) {
            if (!$pattern->whole && ($start === 0 || !str_contains('/#~%!@+,;`|({[<', $value[$start - 1]))) {
                return [$start, null];
            }

            --$start;
        } elseif ($pattern->source === '' && preg_match('{^\\s*([/#~%!@]).*\\1[a-zA-Z]*$}s', $value) !== 1) {
            // of new RegularExpression(), which takes the pattern alone
            return [0, null];
        }

        if (preg_match('{\\G\\s*([^\\w\\s\\\\])}', $value, $open, 0, max(0, $start)) !== 1) {
            return [$start, null];
        }

        $start = max(0, $start) + strlen($open[0]);
        $end = strrpos($value, self::CLOSING[$open[1]] ?? $open[1]);

        return $end === false || $end < $start || self::escaped($value, $end) ? [$start, null] : [$start, $end];
    }

    private static function escaped(string $value, int $offset): bool
    {
        return preg_match('{(?<!\\\\)(?:\\\\\\\\)*\\\\$}D', substr($value, 0, $offset)) === 1;
    }

    /**
     * Whether the end of a piece of a pattern is in a class.
     */
    private static function inClass(string $before): bool
    {
        // what is not a class, or a whole one, as far as it goes; a [ that is left opens one
        $rest = preg_replace('{\\G(?:\\\\Q.*?(?:\\\\E|$)|\\\\.|\\[\\^?\\]?(?:\\[:\\^?\\w+:\\]|\\\\Q.*?\\\\E|\\\\.|[^\\]\\\\])*+\\]|[^\\\\\\[])}s', '', $before);

        return $rest !== null && str_starts_with($rest, '[');
    }

    /**
     * @param array<string, string> $texts
     *
     * @return list<Item>
     */
    private static function listed(array $texts, string $end): array
    {
        $items = [];

        foreach ($texts as $text => $detail) {
            $items[] = ['text' => $text . $end, 'label' => $text, 'detail' => $detail];
        }

        return $items;
    }

    /**
     * The modifiers not written yet.
     *
     * @return list<Item>
     */
    private static function modifiers(string $written): array
    {
        return self::listed(array_filter(
            self::MODIFIERS,
            static fn (string $modifier): bool => !str_contains($written, $modifier),
            ARRAY_FILTER_USE_KEY,
        ), '');
    }

    /**
     * @return list<string> the names of the groups, in order
     */
    private static function names(string $pattern): array
    {
        preg_match_all('{\\\\.|\\(\\?(?:P?<|\')([A-Za-z_]\\w*)[>\']}s', $pattern, $found);

        return array_values(array_unique(array_filter($found[1], static fn (string $name): bool => $name !== '')));
    }

    /**
     * @param list<string> $names
     *
     * @return list<Item>
     */
    private static function groups(array $names, string $end): array
    {
        return array_map(static fn (string $name): array => ['text' => $name . $end, 'label' => $name, 'detail' => 'group "' . $name . '"'], $names);
    }

    /**
     * @return list<array<string, mixed>> as the protocol has them
     */
    public function complete(Document $document, int $offset): array
    {
        $source = $document->text->source;
        $backslash = false;

        // a backslash just written makes the quote after it a part of the string: the file is read as if a
        // letter stood there
        if (self::escaped($source, $offset)) {
            $backslash = true;
            $document = new Document($document->uri, substr_replace($source, 'd', $offset - 1, 1), $document->version, $document->calls);
        }

        $pattern = $document->at($offset);
        $cursor = $pattern?->literal?->offset($offset);

        if ($pattern?->literal === null || $cursor === null) {
            return [];
        }

        $value = $pattern->literal->value;

        if ($backslash && $cursor > 0) {
            $value[$cursor - 1] = '\\';
        }

        [$from, $items] = $this->items($pattern, $value, $cursor);
        $found = [];

        foreach ($items as $item) {
            $text = $pattern->literal->write($from, $cursor - $from, $item['text']);

            if ($text !== null) {
                $found[] = [
                    'label' => $item['label'],
                    'kind' => 14,
                    'detail' => $item['detail'],
                    // in the order they are listed
                    'sortText' => sprintf('%03d', count($found)),
                    'filterText' => $item['label'],
                    'textEdit' => ['range' => $document->text->range(...$pattern->literal->place($from, $cursor - $from)), 'newText' => $text],
                ];
            }
        }

        return $found;
    }

    /**
     * @return array{int, list<Item>} where in the string what is written starts, and what it may become
     */
    private function items(Occurrence $pattern, string $value, int $cursor): array
    {
        [$start, $end] = self::bounds($pattern, $value);

        if ($cursor < $start) {
            return [$cursor, []];
        }

        if ($end !== null && $cursor > $end) {
            return [$cursor, self::modifiers(substr($value, $end + 1))];
        }

        $before = substr($value, $start, $cursor - $start);
        $body = $end === null ? substr($value, $start) : substr($value, $start, $end - $start);
        $after = substr($value, $cursor, 1);
        $names = self::names($body);

        // the last thing being written, when nothing before it escapes it
        $match = static function (string $regex) use ($before): array|null {
            return preg_match($regex, $before, $found, PREG_OFFSET_CAPTURE) === 1 && !self::escaped($before, $found[0][1])
                ? [$found[1][0], $found[1][1]]
                : null;
        };

        if (($found = $match('{\\\\[pP]\\{\\^?([\\w&]*)$}D')) !== null) {
            return [$start + $found[1], $this->properties($after === '}' ? '' : '}')];
        }

        $inClass = self::inClass($before);

        if ($inClass && ($found = $match('{\\[:\\^?([a-z]*)$}D')) !== null) {
            return [$start + $found[1], self::listed(self::POSIX, $after === ':' ? '' : ':]')];
        }

        if (($found = $match('{(\\\\)$}D')) !== null) {
            return [$start + $found[1], $this->escapes($inClass, $body)];
        }

        if ($inClass) {
            return [$cursor, []];
        }

        foreach (['<' => '>', '{' => '}', '\'' => '\''] as $open => $close) {
            if (($found = $match('{\\\\' . ($open === '{' ? '[kg]' : 'k') . preg_quote($open, '{') . '(\\w*)$}D')) !== null) {
                return [$start + $found[1], self::groups($names, $after === $close ? '' : $close)];
            }
        }

        if (($found = $match('{\\((?:\\?(?:&|P>|P=|\\(<)|\\?\\((?=\\w))(\\w*)$}D')) !== null) {
            $close = str_contains($before, '(?(<') && preg_match('{\\(\\?\\(<\\w*$}D', $before) === 1 ? '>)' : ')';

            return [$start + $found[1], self::groups($names, $after === $close[0] ? '' : $close)];
        }

        if (($found = $match('{(\\(\\?[<P]?)$}D')) !== null) {
            return [$start + $found[1], self::listed(self::GROUPS, '')];
        }

        if (($found = $match('{(\\(\\*[A-Z]*)$}D')) !== null) {
            return [$start + $found[1], array_map(
                static fn (array $item): array => $after === ')' ? [...$item, 'text' => substr($item['text'], 0, -1)] : $item,
                self::listed(self::VERBS, ''),
            )];
        }

        return [$cursor, []];
    }

    /**
     * @return list<Item>
     */
    private function escapes(bool $inClass, string $body): array
    {
        $items = [];

        foreach ($inClass ? self::ESCAPES_IN_CLASS : self::ESCAPES as $escape) {
            $items[] = ['text' => $escape, 'label' => $escape, 'detail' => $this->inWords($escape)];
        }

        $items = [...$items, ...self::listed(self::OPEN_ESCAPES, '')];

        if ($inClass) {
            return $items;
        }

        if (self::names($body) !== []) {
            $items[] = ['text' => '\\k<', 'label' => '\\k<', 'detail' => 'the same text as a named group'];
        }

        // the groups by number: a ( that is not escaped, in no class, and no (? or (* but of a name
        $plain = (string) preg_replace('{\\\\.|\\[\\^?\\]?(?:\\\\.|[^\\]\\\\])*+\\]}s', '', $body);
        $count = min(9, (int) preg_match_all('{\\((?![?*])|\\(\\?(?:P?<(?![=!])|\')}', $plain));

        for ($number = 1; $number <= $count; ++$number) {
            $items[] = ['text' => '\\' . $number, 'label' => '\\' . $number, 'detail' => 'the same text as group ' . $number];
        }

        return $items;
    }

    /**
     * @return list<Item>
     */
    private function properties(string $end): array
    {
        $items = [];

        foreach (self::PROPERTIES as $name) {
            $detail = $this->inWords('\\p{' . $name . '}');

            // a property this PCRE has not is not offered
            if ($detail !== '') {
                $items[] = ['text' => $name . $end, 'label' => $name, 'detail' => $detail];
            }
        }

        return $items;
    }

    /**
     * What the explainer says of an escape; nothing for one that does not compile.
     */
    private function inWords(string $escape): string
    {
        if (isset($this->words[$escape])) {
            return $this->words[$escape];
        }

        try {
            $words = substr((new Explainer())->explain(new RegularExpression($escape, 'u')), 2);
        } catch (RegularExpressionException) {
            $words = '';
        }

        // "\n" says nothing more than \n
        $names = ['\\n' => 'a line feed', '\\r' => 'a carriage return', '\\t' => 'a tab', '\\f' => 'a form feed', '\\e' => 'an escape character'];

        return $this->words[$escape] = $names[$escape] ?? $words;
    }
}
