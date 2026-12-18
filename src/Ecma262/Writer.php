<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\RegularExpression;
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
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\StartOption;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Syntax\Options;

use function array_intersect_key;
use function array_map;
use function array_search;
use function count;
use function implode;
use function in_array;
use function is_int;
use function max;
use function ord;
use function preg_match;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;
use function usort;

/**
 * One translation: walks the tree with the options in effect, writes ECMA-262 and gathers what has
 * no equivalent.
 *
 * Each step returns its text, whether that text is one atom (a quantifier may follow it as it is),
 * and the groups certainly set once it has matched: a backreference to any other group is refused,
 * as PCRE fails it and ECMA-262 matches it as empty.
 *
 * @internal
 */
final class Writer
{
    /**
     * the start options that change nothing ECMA-262 would see.
     */
    private const HARMLESS = ['UTF', 'UTF8', 'LF', 'BSR_UNICODE', 'NO_AUTO_POSSESS', 'NO_DOTSTAR_ANCHOR', 'NO_JIT', 'NO_START_OPT'];

    /**
     * @var list<Issue>
     */
    public array $issues = [];

    public bool $unicodeOnly = false;

    public bool $needsLookbehind = false;

    /**
     * @var array<int, int> the number of each PCRE group in the translation, where groups are added
     */
    private array $numbers = [];

    private int $groups = 0;

    /**
     * @var array<string, true>
     */
    private array $names = [];

    private int $lookbehinds = 0;

    /**
     * @var array<int, true> the groups inside a lookbehind
     */
    private array $behind = [];

    private bool $anyCrlf = false;

    private readonly Pattern $tree;

    private readonly bool $utf;

    public function __construct(private readonly RegularExpression $regex, private readonly bool $modifiers)
    {
        $this->tree = $regex->syntaxTree();
        $this->utf = $regex->isUtf();
    }

    private static function count(int $min, int|null $max): string
    {
        return match (true) {
            $min === 0 && $max === null => '*',
            $min === 1 && $max === null => '+',
            $min === 0 && $max === 1 => '?',
            $max === null => '{' . $min . ',}',
            $min === $max => '{' . $min . '}',
            default => '{' . $min . ',' . $max . '}',
        };
    }

    /**
     * An ASCII letter PCRE matches under i as itself and its other ASCII case only: not k (the Kelvin
     * sign K) or s (the long s ſ), which ECMA-262 engines do not all match alike.
     */
    private static function pair(Literal $literal): bool
    {
        $character = $literal->value();

        return preg_match('{^[a-zA-Z]$}', $character) === 1
            && CodePoints::of($character, true, 'i') === CodePoints::of('[' . strtolower($character) . strtoupper($character) . ']', true, '');
    }

    private static function caseless(Options $options): bool
    {
        return str_contains($options->current, 'i');
    }

    /**
     * Two texts one after the other: a digit after a backreference would join its number.
     */
    private static function join(string $text, string $next): string
    {
        if (preg_match('{(?<!\\\\)(?:\\\\\\\\)*\\\\\\d+$}', $text) === 1 && preg_match('{^\\d}', $next) === 1) {
            return $text . '(?:)' . $next;
        }

        return $text . $next;
    }

    /**
     * The bytes of a pattern without u, those that are no UTF-8 as \xHH.
     */
    private static function bytes(string $text): string
    {
        return preg_match('//u', $text) === 1
            ? $text
            : (string) preg_replace_callback('{[\\x80-\\xFF]}', static fn (array $byte): string => sprintf('\\x%02X', ord($byte[0])), $text);
    }

    public function write(): string
    {
        foreach ($this->tree->options as $option) {
            $name = $option->name;

            if ($name === 'BSR_ANYCRLF') {
                $this->anyCrlf = true;
            } elseif (!in_array($name, self::HARMLESS, true) && !str_starts_with($name, 'LIMIT_')) {
                $this->issue($option, IssueKind::StartOption, sprintf(
                    '(*%s) changes what PCRE matches%s',
                    $name,
                    in_array($name, ['CR', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'], true) ? ': ECMA-262 ends lines at \\n only, as PCRE does by default' : '',
                ));
            }
        }

        [$text] = $this->alternation($this->tree->body, new Options($this->regex->modifiers), []);

        usort($this->issues, static fn (Issue $a, Issue $b): int => $a->offset <=> $b->offset);
        $this->issues = $this->joinBytes($this->issues);

        return str_contains($this->regex->modifiers, 'A') ? '^(?:' . $text . ')' : $text;
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, array<int, true>}
     */
    private function alternation(Alternation $alternation, Options $options, array $set): array
    {
        $texts = [];
        $after = null;

        // (?i) in a branch holds for the later branches of its group too
        foreach ($alternation->branches as $branch) {
            [$text, $branchSet] = $this->sequence($branch, $options, $set);
            $texts[] = $text;
            $after = $after === null ? $branchSet : array_intersect_key($after, $branchSet);
        }

        return [implode('|', $texts), $after];
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, array<int, true>}
     */
    private function sequence(Sequence $sequence, Options $options, array $set): array
    {
        $text = '';
        $caseless = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof OptionSetting) {
                $options->change($item->on, $item->off, $item->reset);

                continue;
            }

            // ES2025: letters under i kept together in one (?i:…), those whose cases are only the two ASCII ones
            if ($this->modifiers && $item instanceof Literal && self::caseless($options) && self::pair($item)) {
                $caseless .= CodePoints::character($item->codePoint, false);

                continue;
            }

            if ($caseless !== '') {
                $text = self::join($text, '(?i:' . $caseless . ')');
                $caseless = '';
            }

            [$part, , $set] = $this->node($item, $options, $set);
            $text = self::join($text, $part);
        }

        if ($caseless !== '') {
            $text = self::join($text, '(?i:' . $caseless . ')');
        }

        return [$text, $set];
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    private function node(SyntaxNode $node, Options $options, array $set): array
    {
        return match (true) {
            $node instanceof Literal => [$this->literal($node, $options), true, $set],
            $node instanceof CharacterType => [$this->type($node, $options), true, $set],
            $node instanceof CharacterClass => [$this->asWritten($node, $options) ?? $this->characters($node, (string) $node, $options), true, $set],
            $node instanceof ExtendedCharacterClass, $node instanceof UnicodeProperty => [$this->characters($node, (string) $node, $options), true, $set],
            $node instanceof Assertion => [$this->assertion($node, $options), true, $set],
            $node instanceof Group => $this->group($node, $options, $set),
            $node instanceof Quantified => $this->quantified($node, $options, $set),
            $node instanceof Backreference => [$this->backreference($node, $options, $set), true, $set],
            $node instanceof Alternation => (function () use ($node, $options, $set): array {
                [$text, $after] = $this->alternation($node, $options, $set);

                return [count($node->branches) > 1 ? '(?:' . $text . ')' : $text, count($node->branches) > 1, $after];
            })(),
            $node instanceof Sequence => (function () use ($node, $options, $set): array {
                [$text, $after] = $this->sequence($node, $options, $set);

                return [$text, false, $after];
            })(),
            $node instanceof Verb => [$this->verb($node), true, $set],
            $node instanceof Subroutine => [$this->issue($node, IssueKind::Recursion, 'ECMA-262 has no recursion or subroutine calls'), true, $set],
            $node instanceof Conditional => [$this->issue($node, IssueKind::Conditional, 'ECMA-262 has no conditional groups'), true, $set],
            $node instanceof Callout => [$this->issue($node, IssueKind::Callout, 'ECMA-262 has no callouts'), true, $set],
            default => [$this->issue($node, IssueKind::BacktrackingVerb, 'ECMA-262 has no equivalent'), true, $set],
        };
    }

    private function literal(Literal $literal, Options $options): string
    {
        if (!$this->utf && $literal->codePoint > 0x7F) {
            return $this->issue($literal, IssueKind::Bytes, 'without u it is a byte, and ECMA-262 reads characters: add u, or write the character it is a part of');
        }

        if (!self::caseless($options)) {
            if ($literal->codePoint > 0xFFFF) {
                $this->unicodeOnly = true;
            }

            return CodePoints::character($literal->codePoint, false);
        }

        return $this->characters($literal, (string) $literal, $options);
    }

    private function type(CharacterType $type, Options $options): string
    {
        return match ($type->type) {
            // \R is atomic: a \r before \n is never taken alone
            'R' => $this->utf || $this->anyCrlf
                ? '(?:\\r\\n|(?!\\r\\n)' . ($this->anyCrlf ? '[\\n\\r]' : '[\\n-\\r\\u0085\\u2028\\u2029]') . ')'
                : $this->issue($type, IssueKind::ByteSemantics, 'without u, \\R takes the byte \\x85, which is a part of letters such as х (D1 85): add u'),
            'X' => $this->issue($type, IssueKind::Grapheme, 'ECMA-262 has no grapheme clusters'),
            'C' => $this->issue($type, IssueKind::SingleByte, 'ECMA-262 cannot take one byte of a character'),
            default => $this->characters($type, (string) $type, $options),
        };
    }

    /**
     * A construct of one character: the characters PCRE takes with it, written out.
     */
    private function characters(SyntaxNode $node, string $construct, Options $options): string
    {
        $flags = (self::caseless($options) ? 'i' : '') . (str_contains($options->current, 's') ? 's' : '');
        $set = CodePoints::of($construct, $this->utf, $flags);

        if (!$this->utf) {
            if (CodePoints::highest($set) > 0x7F) {
                return $this->issue($node, IssueKind::ByteSemantics, 'without u it can take one byte of a character, and ECMA-262 takes whole characters: add u');
            }

            return CodePoints::write($set, false);
        }

        if (CodePoints::highest($set) > 0xFFFF) {
            $this->unicodeOnly = true;
        }

        return CodePoints::write($set);
    }

    /**
     * A class of characters and ranges, written as its author wrote it: ECMA-262 reads them alike.
     * Not under i, which ECMA-262 would need a flag for; not a class that may take bytes.
     */
    private function asWritten(CharacterClass $class, Options $options): string|null
    {
        if (self::caseless($options) || $class->items === []) {
            return null;
        }

        $written = '';

        foreach ($class->items as $item) {
            $codePoints = match (true) {
                $item instanceof Literal => [$item->codePoint],
                $item instanceof Range => [$item->from->codePoint, $item->to->codePoint],
                default => null,
            };

            if ($codePoints === null || !$this->utf && ($class->negative || max($codePoints) > 0x7F)) {
                return null;
            }

            if (max($codePoints) > 0xFFFF) {
                $this->unicodeOnly = true;
            }

            $written .= implode('-', array_map(static fn (int $codePoint): string => CodePoints::character($codePoint, true), $codePoints));
        }

        return '[' . ($class->negative ? '^' : '') . $written . ']';
    }

    private function assertion(Assertion $assertion, Options $options): string
    {
        $multiline = str_contains($options->current, 'm');
        $endOnly = str_contains($this->regex->modifiers, 'D');

        switch ($assertion->text) {
            case '^':
                if (!$multiline) {
                    return '^';
                }

                $this->needsLookbehind = true;

                // after a line break, but not after the one that ends the subject
                return '(?:^|(?<=\\n)(?!$))';

            case '$':
                return match (true) {
                    $multiline => '(?=\\n|$)',
                    $endOnly => '$',
                    default => '(?=\\n?$)',
                };

            case '\\A':
                return '^';

            case '\\z':
                return '$';

            case '\\Z':
                return '(?=\\n?$)';

            case '\\b':
            case '\\B':
                return $this->utf ? $this->boundary($assertion->text === '\\b', $options) : $assertion->text;

            case '\\G':
                return $this->issue($assertion, IssueKind::MatchStart, 'ECMA-262 has no \\G; at the start of a pattern \\A says the same');

            case '\\K':
                return $this->issue($assertion, IssueKind::Keep, 'ECMA-262 cannot leave the start of a match out');

            default:
                // [[:<:]] and [[:>:]]: the start and the end of a word
                $this->needsLookbehind = true;
                $word = $this->characters($assertion, '\\w', $options);

                return str_contains($assertion->text, '<')
                    ? '(?<!' . $word . ')(?=' . $word . ')'
                    : '(?<=' . $word . ')(?!' . $word . ')';
        }
    }

    /**
     * \b with u: PCRE's word characters are Unicode ones, ECMA-262's are ASCII.
     */
    private function boundary(bool $positive, Options $options): string
    {
        $word = CodePoints::write(CodePoints::of('\\w', true, self::caseless($options) ? 'i' : ''));

        if ($word === '\\w') {
            return $positive ? '\\b' : '\\B';
        }

        $this->needsLookbehind = true;

        return $positive
            ? '(?:(?<=' . $word . ')(?!' . $word . ')|(?<!' . $word . ')(?=' . $word . '))'
            : '(?:(?<=' . $word . ')(?=' . $word . ')|(?<!' . $word . ')(?!' . $word . '))';
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    private function group(Group $group, Options $options, array $set): array
    {
        $inner = clone $options;

        switch ($group->kind) {
            case Group::CAPTURING:
                if ($group->name !== null && isset($this->names[$group->name])) {
                    return [$this->issue($group, IssueKind::DuplicateName, sprintf('a second group named %s: ECMA-262 allows one name once', $group->name)), true, $set];
                }

                $number = $group->number ?? 0;
                $this->numbers[$number] = ++$this->groups;

                if ($group->name !== null) {
                    $this->names[$group->name] = true;
                }

                if ($this->lookbehinds > 0) {
                    $this->behind[$number] = true;
                }

                [$body, $after] = $this->alternation($group->body, $inner, $set);
                $after[$number] = true;

                return [($group->name === null ? '(' : '(?<' . $group->name . '>') . $body . ')', true, $after];

            case Group::NON_CAPTURING:
                $inner->change($group->on, $group->off, $group->reset);
                [$body, $after] = $this->alternation($group->body, $inner, $set);

                return ['(?:' . $body . ')', true, $after];

            case Group::ATOMIC:
                if ($this->lookbehinds > 0) {
                    return [$this->issue($group, IssueKind::Lookbehind, 'an atomic group inside a lookbehind: ECMA-262 reads a lookbehind backwards'), true, $set];
                }

                $number = ++$this->groups;
                [$body, $after] = $this->alternation($group->body, $inner, $set);

                // a lookahead is atomic: what it took is taken again by the backreference
                return ['(?=(' . $body . '))\\' . $number, false, $after];

            case Group::LOOKAHEAD:
                [$body, $after] = $this->alternation($group->body, $inner, $set);

                return ['(?=' . $body . ')', true, $after];

            case Group::NEGATIVE_LOOKAHEAD:
                [$body] = $this->alternation($group->body, $inner, $set);

                return ['(?!' . $body . ')', true, $set];

            case Group::LOOKBEHIND:
            case Group::NEGATIVE_LOOKBEHIND:
                $this->needsLookbehind = true;
                ++$this->lookbehinds;
                [$body, $after] = $this->alternation($group->body, $inner, $set);
                --$this->lookbehinds;

                return $group->kind === Group::LOOKBEHIND ? ['(?<=' . $body . ')', true, $after] : ['(?<!' . $body . ')', true, $set];

            case Group::BRANCH_RESET:
                return [$this->issue($group, IssueKind::BranchReset, 'ECMA-262 has no branch reset groups'), true, $set];

            default:
                return [$this->issue($group, IssueKind::BacktrackingVerb, sprintf('ECMA-262 has no %s', $group->kind)), true, $set];
        }
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    private function quantified(Quantified $quantified, Options $options, array $set): array
    {
        $repeated = $quantified->node;

        // ECMA-262 with u repeats no assertion: once is the same, and none when it may be left out
        if ($repeated instanceof Assertion || $repeated instanceof Group && $repeated->isAssertion()) {
            $result = $this->node($repeated, $options, $set);

            return $quantified->min === 0 ? ['', true, $set] : $result;
        }

        $possessive = $quantified->mode === Quantified::POSSESSIVE;

        if ($possessive && $this->lookbehinds > 0) {
            return [$this->issue($quantified, IssueKind::Lookbehind, 'a possessive repeat inside a lookbehind: ECMA-262 reads a lookbehind backwards'), true, $set];
        }

        // the group that makes the repeat possessive opens before the groups inside it
        $number = $possessive ? ++$this->groups : 0;
        [$text, $atom, $after] = $this->node($repeated, $options, $set);
        $after = $quantified->min > 0 ? $after : $set;

        if ($text === '') {
            return ['', true, $after];
        }

        $base = $atom ? $text : '(?:' . $text . ')';
        $count = self::count($quantified->min, $quantified->max);

        if ($possessive) {
            return ['(?=(' . $base . $count . '))\\' . $number, false, $after];
        }

        $lazy = ($quantified->mode === Quantified::LAZY) !== str_contains($options->current, 'U');

        return [$base . $count . ($lazy ? '?' : ''), false, $after];
    }

    /**
     * @param array<int, true> $set
     */
    private function backreference(Backreference $backreference, Options $options, array $set): string
    {
        $group = $backreference->group;
        $number = is_int($group) ? $group : array_search($group, $this->tree->groups, true);

        if (self::caseless($options)) {
            return $this->issue($backreference, IssueKind::CaselessBackreference, 'under i PCRE matches the group\'s text in any case; ECMA-262 needs the i flag for that, for the whole pattern');
        }

        if ($number === false || !isset($this->numbers[$number])) {
            return $this->issue($backreference, IssueKind::UnsetBackreference, 'the group comes later or is not set here: PCRE fails, ECMA-262 matches nothing');
        }

        if ($this->lookbehinds > 0 || isset($this->behind[$number])) {
            return $this->issue($backreference, IssueKind::Lookbehind, 'a backreference inside a lookbehind, or to a group in one: ECMA-262 reads a lookbehind backwards');
        }

        if (!isset($set[$number])) {
            return $this->issue($backreference, IssueKind::UnsetBackreference, 'the group may not be set here: PCRE fails, ECMA-262 matches nothing');
        }

        return is_int($group) ? '\\' . $this->numbers[$number] : '\\k<' . $group . '>';
    }

    private function verb(Verb $verb): string
    {
        return in_array($verb->name, ['FAIL', 'F'], true) && $verb->argument === null
            ? '(?!)'
            : $this->issue($verb, IssueKind::BacktrackingVerb, 'ECMA-262 has no backtracking control verbs');
    }

    private function issue(SyntaxNode|StartOption $node, IssueKind $kind, string $reason): string
    {
        $position = $this->tree->positions->of($node);
        $offset = $position === null ? 0 : $position->offset;
        $length = $position === null ? 0 : $position->length;

        $this->issues[] = new Issue(
            $offset,
            $length,
            // without u the tree is read from the bytes as Latin-1: the construct is given as the bytes
            match (true) {
                $position === null => (string) $node,
                $this->utf => $position->text,
                default => self::bytes(substr($this->regex->pattern, $offset, $length)),
            },
            $kind,
            $reason,
        );

        return '';
    }

    /**
     * The bytes of one character written in a pattern without u, one issue.
     *
     * @param list<Issue> $issues
     *
     * @return list<Issue>
     */
    private function joinBytes(array $issues): array
    {
        $joined = [];

        foreach ($issues as $issue) {
            $last = $joined === [] ? null : $joined[count($joined) - 1];

            if ($last !== null && $issue->kind === IssueKind::Bytes && $last->kind === IssueKind::Bytes && $last->offset + $last->length === $issue->offset) {
                $length = $last->length + $issue->length;
                $joined[count($joined) - 1] = new Issue($last->offset, $length, self::bytes(substr($this->regex->pattern, $last->offset, $length)), IssueKind::Bytes, $last->reason);

                continue;
            }

            $joined[] = $issue;
        }

        return $joined;
    }
}
