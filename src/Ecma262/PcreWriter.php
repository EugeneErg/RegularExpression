<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use function array_map;
use function array_pop;
use function array_slice;
use function count;
use function dechex;
use function implode;
use function in_array;
use function mb_chr;
use function mb_ord;
use function mb_str_split;
use function mb_strlen;
use function preg_match;
use function sprintf;
use function str_contains;
use function strtoupper;

/**
 * Writes the terms of an ECMA-262 pattern as PCRE with u and D: every set of characters written out, with
 * i, \d, \w, \s, \b and . as ECMA-262 has them, and a backreference to a group not set matching nothing,
 * as in ECMA-262.
 *
 * @internal
 */
final class PcreWriter
{
    private const WORD = [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]];

    private const LINE_TERMINATORS = '[\\n\\r\\x{2028}\\x{2029}]';

    /**
     * @var list<Issue>
     */
    public array $issues = [];

    /**
     * @var array<int, list<array{Term, bool}>> the repeats around each group, and whether each repeat
     *                                          always sets it
     */
    private array $repeats = [];

    /**
     * @var array<int, true> the groups inside a lookbehind
     */
    private array $behind = [];

    /**
     * @var list<Term> the repeats around what is being written
     */
    private array $around = [];

    private int $lookbehinds = 0;

    /**
     * @param array<string, list<int>> $names
     * @param list<string> $source the pattern's characters, for the issues
     */
    public function __construct(private readonly array $names, private readonly bool $unicode, private readonly array $source)
    {
    }

    /**
     * A set of characters as PCRE with u writes it: one character, or the shorter of a class and a
     * negated class. The surrogates are no characters of UTF-8 and are left out.
     *
     * @param list<array{int, int}> $set
     */
    private static function set(array $set): string
    {
        $set = CodePoints::minus($set, [[0xD800, 0xDFFF]]);

        if ($set === []) {
            return '(?!)';
        }

        if ($set === [[0, CodePoints::MAX]]) {
            return '(?s:.)';
        }

        if (count($set) === 1 && $set[0][0] === $set[0][1]) {
            return self::character($set[0][0], false);
        }

        $complement = CodePoints::minus(CodePoints::complement($set), [[0xD800, 0xDFFF]]);

        return $complement !== [] && count($complement) < count($set)
            ? '[^' . self::body($complement) . ']'
            : '[' . self::body($set) . ']';
    }

    /**
     * @param list<array{int, int}> $set
     * @param bool $written the ranges as written: a-b stays a range
     */
    private static function body(array $set, bool $written = false): string
    {
        $parts = [];

        foreach ($set as [$first, $last]) {
            $parts[] = match (true) {
                $first === $last => self::character($first, true),
                $first + 1 === $last && !$written => self::character($first, true) . self::character($last, true),
                default => self::character($first, true) . '-' . self::character($last, true),
            };
        }

        return implode('', $parts);
    }

    private static function character(int $codePoint, bool $inClass): string
    {
        $escapes = [0x09 => '\\t', 0x0A => '\\n', 0x0C => '\\f', 0x0D => '\\r'];

        if (isset($escapes[$codePoint])) {
            return $escapes[$codePoint];
        }

        if ($codePoint >= 0x20 && $codePoint < 0x7F) {
            $character = mb_chr($codePoint, 'UTF-8');

            return str_contains($inClass ? '\\]^-[' : '\\^$.|?*+()[]{}', $character) ? '\\' . $character : $character;
        }

        $character = $codePoint >= 0xA0 && ($codePoint < 0xD800 || $codePoint > 0xDFFF) ? mb_chr($codePoint, 'UTF-8') : '';

        return $character !== '' && preg_match('{^[\\p{L}\\p{N}\\p{P}\\p{S}]$}u', $character) === 1
            ? $character
            : '\\x{' . strtoupper(dechex($codePoint)) . '}';
    }

    public function write(Term $root): string
    {
        $this->groups($root, [], false);
        $text = $this->term($root);

        foreach ($this->names as $numbers) {
            if (count($numbers) > 1) {
                // a name in two branches, as ES2025 allows
                return '(?J)' . $text;
            }
        }

        return $text;
    }

    /**
     * Where each group is: the repeats around it, whether each repeat always sets it, and whether it is
     * in a lookbehind.
     *
     * @param list<array{Term, bool}> $repeats
     */
    private function groups(Term $term, array $repeats, bool $behind): void
    {
        $optional = $term->kind === Term::ALTERNATION && count($term->items) > 1
            || $term->kind === Term::REPEAT && $term->min === 0
            || $term->kind === Term::LOOKAROUND && in_array($term->value, ['?!', '?<!'], true);

        if ($optional) {
            $repeats = array_map(static fn (array $repeat): array => [$repeat[0], false], $repeats);
        }

        if ($term->kind === Term::REPEAT && ($term->max === null || $term->max > 1)) {
            $repeats[] = [$term, true];
        }

        if ($term->kind === Term::GROUP && $term->number !== null) {
            $this->repeats[$term->number] = $repeats;

            if ($behind) {
                $this->behind[$term->number] = true;
            }
        }

        $behind = $behind || $term->kind === Term::LOOKAROUND && str_contains($term->value, '<');

        foreach ($term->items as $item) {
            $this->groups($item, $repeats, $behind);
        }
    }

    private function term(Term $term): string
    {
        switch ($term->kind) {
            case Term::ALTERNATION:
                return implode('|', array_map($this->term(...), $term->items));

            case Term::SEQUENCE:
                return implode('', array_map($this->term(...), $term->items));

            case Term::TEXT:
                return implode('', array_map(static fn (string $character): string => self::character(mb_ord($character, 'UTF-8'), false), mb_str_split($term->value, 1, 'UTF-8')));

            case Term::CHARACTERS:
                return $this->characters($term);

            case Term::ASSERTION:
                return $this->assertion($term);

            case Term::GROUP:
                return '(' . ($term->name === null ? '' : '?<' . $term->name . '>') . $this->term($term->items[0]) . ')';

            case Term::NON_CAPTURING:
                return '(?:' . $this->term($term->items[0]) . ')';

            case Term::LOOKAROUND:
                return $this->lookaround($term);

            case Term::REPEAT:
                return $this->repeat($term);

            default:
                return $this->backreference($term);
        }
    }

    private function characters(Term $term): string
    {
        if ($term->value !== '' && !$term->caseless && !$term->negated) {
            return $term->value;
        }

        // a class of characters and ranges, written as its author wrote it
        if ($term->written !== null && !$term->caseless) {
            return '[' . ($term->negated ? '^' : '') . self::body($term->written, true) . ']';
        }

        $set = $term->caseless ? CaseFolding::close($term->set, $this->unicode) : $term->set;

        if ($term->negated) {
            $set = CodePoints::complement($set, $this->unicode ? CodePoints::MAX : 0xFFFF);
        }

        return self::set($set);
    }

    private function assertion(Term $term): string
    {
        switch ($term->value) {
            case '^':
                return $term->multiline ? '(?:^|(?<=' . self::LINE_TERMINATORS . '))' : '^';

            case '$':
                return $term->multiline ? '(?=' . self::LINE_TERMINATORS . '|$)' : '$';

            default:
                // ECMA-262's word characters: ASCII, with the Kelvin sign and the long s under i and u
                $word = self::set($term->caseless ? CaseFolding::close(self::WORD, $this->unicode) : self::WORD);

                return $term->value === '\\b'
                    ? '(?:(?<=' . $word . ')(?!' . $word . ')|(?<!' . $word . ')(?=' . $word . '))'
                    : '(?:(?<=' . $word . ')(?=' . $word . ')|(?<!' . $word . ')(?!' . $word . '))';
        }
    }

    private function lookaround(Term $term): string
    {
        $behind = str_contains($term->value, '<');

        if ($behind) {
            foreach ($term->items[0]->items as $branch) {
                $max = $branch->maxLength();

                // branches of one length each, which every PCRE2 takes: the translation does not hang on the
                // PCRE PHP was built with
                if ($max !== $branch->minLength()) {
                    return $this->issue($term, IssueKind::Lookbehind, sprintf(
                        'a lookbehind of %s length: PCRE takes branches of one length each',
                        $max === null ? 'unlimited' : 'varying',
                    ));
                }
            }

            ++$this->lookbehinds;
        }

        $text = '(' . $term->value . $this->term($term->items[0]) . ')';

        if ($behind) {
            --$this->lookbehinds;
        }

        return $text;
    }

    private function repeat(Term $term): string
    {
        $repeated = $term->items[0];

        // a lookahead repeated, as Annex B allows: once is the same, and none when it may be left out
        if ($repeated->kind === Term::LOOKAROUND) {
            return $term->min === 0 ? '' : $this->term($repeated);
        }

        $this->around[] = $term;
        $text = $this->term($repeated);
        array_pop($this->around);

        $atom = in_array($repeated->kind, [Term::CHARACTERS, Term::GROUP, Term::NON_CAPTURING, Term::BACKREFERENCE], true)
            || $repeated->kind === Term::TEXT && mb_strlen($repeated->value, 'UTF-8') === 1;
        $count = match (true) {
            $term->min === 0 && $term->max === null => '*',
            $term->min === 1 && $term->max === null => '+',
            $term->min === 0 && $term->max === 1 => '?',
            $term->max === null => '{' . $term->min . ',}',
            $term->min === $term->max => '{' . $term->min . '}',
            default => '{' . $term->min . ',' . $term->max . '}',
        };

        return ($atom ? $text : '(?:' . $text . ')') . $count . ($term->lazy ? '?' : '');
    }

    private function backreference(Term $term): string
    {
        $numbers = $term->name === null ? [$term->number ?? 0] : ($this->names[$term->name] ?? [0]);

        if (count($numbers) > 1) {
            return $this->issue($term, IssueKind::DuplicateName, sprintf('%s names two groups: ECMA-262 takes the one that took part, PCRE the first that did', $term->name));
        }

        $number = $numbers[0];

        if ($this->lookbehinds > 0 || isset($this->behind[$number])) {
            return $this->issue($term, IssueKind::Lookbehind, 'a backreference inside a lookbehind, or to a group in one: ECMA-262 reads a lookbehind backwards');
        }

        foreach ($this->repeats[$number] ?? [] as [$repeat, $always]) {
            if (!$always || in_array($repeat, $this->around, true)) {
                return $this->issue($term, IssueKind::RepeatedBackreference, 'the group is in a repeat: ECMA-262 clears it at each round, PCRE keeps what an earlier round took');
            }
        }

        $reference = $term->name === null ? '\\g{' . $number . '}' : '\\k<' . $term->name . '>';

        // a group not set matches nothing in ECMA-262, and fails in PCRE
        return '(?(' . ($term->name === null ? $number : '<' . $term->name . '>') . ')' . ($term->caseless ? '(?i:' . $reference . ')' : $reference) . ')';
    }

    private function issue(Term $term, IssueKind $kind, string $reason): string
    {
        $this->issues[] = new Issue($term->offset, $term->length, implode('', array_slice($this->source, $term->offset, $term->length)), $kind, $reason);

        return '';
    }
}
