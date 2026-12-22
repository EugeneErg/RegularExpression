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
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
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
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_filter;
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
 * One translation: walks the tree with the options in effect, writes the pattern and gathers what has no
 * equivalent. It writes ECMA-262; the writers of other languages change what they write otherwise.
 *
 * Each step returns its text, whether that text is one atom (a quantifier may follow it as it is),
 * and the groups certainly set once it has matched: a backreference to any other group is refused,
 * as PCRE fails it and ECMA-262 matches it as empty.
 *
 * @internal
 */
abstract class Writer
{
    /**
     * atomic groups and possessive repeats are written as a lookahead and a backreference to a group in it.
     */
    protected const bool EMULATES_ATOMIC = true;

    /**
     * the start options that change nothing ECMA-262 would see.
     */
    protected const HARMLESS = ['UTF', 'UTF8', 'LF', 'BSR_UNICODE', 'NO_AUTO_POSSESS', 'NO_DOTSTAR_ANCHOR', 'NO_JIT', 'NO_START_OPT'];

    /**
     * @var list<Issue>
     */
    public array $issues = [];

    public bool $unicodeOnly = false;

    public bool $needsLookbehind = false;

    /**
     * @var array<int, int> the number of each PCRE group in the translation, where groups are added
     */
    protected array $numbers = [];

    protected int $groups = 0;

    /**
     * @var array<string, true>
     */
    protected array $names = [];

    protected int $lookbehinds = 0;

    /**
     * @var array<int, true> the groups inside a lookbehind
     */
    protected array $behind = [];

    protected bool $anyCrlf = false;

    /**
     * @var array<int, Group> the capturing groups met
     */
    protected array $captures = [];

    protected readonly Pattern $tree;

    protected readonly bool $utf;

    /**
     * \d, \w, \s and \b are Unicode ones: PHP's u, not (*UTF) alone.
     */
    protected readonly bool $ucp;

    public function __construct(
        protected readonly RegularExpression $regex,
        protected readonly bool $modifiers,
        protected readonly Notation $notation = new EcmaNotation(),
    ) {
        $this->tree = $regex->syntaxTree();
        $this->utf = $regex->isUtf();
        $this->ucp = str_contains($regex->modifiers, 'u') || array_filter($this->tree->options, static fn (StartOption $option): bool => $option->name === 'UCP') !== [];
    }

    /**
     * The syntax written, for people.
     */
    abstract protected function language(): string;

    protected static function count(int $min, int|null $max): string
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
    protected static function pair(Literal $literal): bool
    {
        $character = $literal->value();

        return preg_match('{^[a-zA-Z]$}', $character) === 1
            && CodePoints::of($character, true, 'i') === CodePoints::of('[' . strtolower($character) . strtoupper($character) . ']', true, '');
    }

    protected static function caseless(Options $options): bool
    {
        return str_contains($options->current, 'i');
    }

    /**
     * Two texts one after the other: a digit after a backreference would join its number.
     */
    protected static function join(string $text, string $next): string
    {
        if (preg_match('{(?<!\\\\)(?:\\\\\\\\)*\\\\\\d+$}', $text) === 1 && preg_match('{^\\d}', $next) === 1) {
            return $text . '(?:)' . $next;
        }

        return $text . $next;
    }

    /**
     * The bytes of a pattern without u, those that are no UTF-8 as \xHH.
     */
    protected static function bytes(string $text): string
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
            } elseif (!in_array($name, self::HARMLESS, true) && !($name === 'UCP' && $this->utf) && !str_starts_with($name, 'LIMIT_')) {
                $this->issue($option, IssueKind::StartOption, sprintf(
                    '(*%s) changes what PCRE matches%s',
                    $name,
                    in_array($name, ['CR', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'], true) ? ': ' . $this->language() . ' ends lines at \\n only, as PCRE does by default' : '',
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
    protected function alternation(Alternation $alternation, Options $options, array $set): array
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
    protected function sequence(Sequence $sequence, Options $options, array $set): array
    {
        $text = '';
        $caseless = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof OptionSetting) {
                if (strpbrk($item->on, 'ar') !== false) {
                    $this->issue($item, IssueKind::AsciiOption, $this->language() . ' has no (?a) and (?r)');
                }

                $options->change($item->on, $item->off, $item->reset);

                continue;
            }

            // ES2025: letters under i kept together in one (?i:…), those whose cases are only the two ASCII ones
            if ($this->modifiers && $item instanceof Literal && self::caseless($options) && self::pair($item)) {
                $caseless .= $this->notation->character($item->codePoint, false);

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
    protected function node(SyntaxNode $node, Options $options, array $set): array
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
            $node instanceof Subroutine => [$this->issue($node, IssueKind::Recursion, $this->language() . ' has no recursion or subroutine calls'), true, $set],
            $node instanceof Conditional => $this->conditional($node, $options, $set),
            $node instanceof Callout => [$this->issue($node, IssueKind::Callout, $this->language() . ' has no callouts'), true, $set],
            default => [$this->issue($node, IssueKind::BacktrackingVerb, $this->language() . ' has no equivalent'), true, $set],
        };
    }

    protected function literal(Literal $literal, Options $options): string
    {
        if (!$this->utf && $literal->codePoint > 0x7F) {
            return $this->issue($literal, IssueKind::Bytes, 'without u it is a byte, and ' . $this->language() . ' reads characters: add u, or write the character it is a part of');
        }

        if (!self::caseless($options)) {
            if ($literal->codePoint > 0xFFFF) {
                $this->unicodeOnly = true;
            }

            return $this->notation->character($literal->codePoint, false);
        }

        return $this->characters($literal, (string) $literal, $options);
    }

    protected function type(CharacterType $type, Options $options): string
    {
        return match ($type->type) {
            // \R is atomic: a \r before \n is never taken alone
            'R' => $this->utf || $this->anyCrlf
                ? $this->lineBreak($type, '[' . CodePoints::body($this->anyCrlf ? [[0x0A, 0x0A], [0x0D, 0x0D]] : [[0x0A, 0x0D], [0x85, 0x85], [0x2028, 0x2029]], $this->notation) . ']')
                : $this->issue($type, IssueKind::ByteSemantics, 'without u, \\R takes the byte \\x85, which is a part of letters such as х (D1 85): add u'),
            'X' => $this->issue($type, IssueKind::Grapheme, $this->language() . ' has no grapheme clusters'),
            'C' => $this->issue($type, IssueKind::SingleByte, $this->language() . ' cannot take one byte of a character'),
            default => $this->characters($type, (string) $type, $options),
        };
    }

    /**
     * @param string $breaks the class of the line breaks of one character
     */
    protected function lineBreak(CharacterType $type, string $breaks): string
    {
        return '(?:\\r\\n|(?!\\r\\n)' . $breaks . ')';
    }

    /**
     * A construct of one character: the characters PCRE takes with it, written out.
     */
    protected function characters(SyntaxNode $node, string $construct, Options $options): string
    {
        $flags = (self::caseless($options) ? 'i' : '') . (str_contains($options->current, 's') ? 's' : '');
        $set = CodePoints::of($construct, $this->utf, $flags, $this->ucp);

        if (!$this->utf) {
            if (CodePoints::highest($set) > 0x7F) {
                return $this->issue($node, IssueKind::ByteSemantics, 'without u it can take one byte of a character, and ' . $this->language() . ' takes whole characters: add u');
            }

            return CodePoints::write($set, false, $this->notation);
        }

        if (CodePoints::highest($set) > 0xFFFF) {
            $this->unicodeOnly = true;
        }

        return CodePoints::write($set, true, $this->notation);
    }

    /**
     * A class of characters and ranges, written as its author wrote it: ECMA-262 reads them alike.
     * Not under i, which ECMA-262 would need a flag for; not a class that may take bytes.
     */
    protected function asWritten(CharacterClass $class, Options $options): string|null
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

            $written .= implode('-', array_map(fn (int $codePoint): string => $this->notation->character($codePoint, true), $codePoints));
        }

        return '[' . ($class->negative ? '^' : '') . $written . ']';
    }

    protected function assertion(Assertion $assertion, Options $options): string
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
                return $this->issue($assertion, IssueKind::MatchStart, $this->language() . ' has no \\G; at the start of a pattern \\A says the same');

            case '\\K':
                return $this->issue($assertion, IssueKind::Keep, $this->language() . ' cannot leave the start of a match out');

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
     * \b with u: PCRE's word characters are Unicode ones, ' . $this->language() . ''s are ASCII.
     */
    protected function boundary(bool $positive, Options $options): string
    {
        $word = CodePoints::write(CodePoints::of('\\w', true, self::caseless($options) ? 'i' : '', $this->ucp), true, $this->notation);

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
    protected function group(Group $group, Options $options, array $set): array
    {
        $inner = clone $options;

        switch ($group->kind) {
            case Group::CAPTURING:
                if ($group->name !== null && isset($this->names[$group->name])) {
                    return [$this->issue($group, IssueKind::DuplicateName, sprintf('a second group named %s: ' . $this->language() . ' allows one name once', $group->name)), true, $set];
                }

                $number = $group->number ?? 0;
                $this->numbers[$number] = ++$this->groups;
                $this->captures[$number] = $group;

                if ($group->name !== null) {
                    $this->names[$group->name] = true;
                }

                if ($this->lookbehinds > 0) {
                    $this->behind[$number] = true;
                }

                [$body, $after] = $this->alternation($group->body, $inner, $set);
                $after[$number] = true;

                return [$this->open($group) . $body . ')', true, $after];

            case Group::NON_CAPTURING:
                if (strpbrk($group->on, 'ar') !== false) {
                    return [$this->issue($group, IssueKind::AsciiOption, $this->language() . ' has no (?a:…) and (?r:…)'), true, $set];
                }

                $inner->change($group->on, $group->off, $group->reset);
                [$body, $after] = $this->alternation($group->body, $inner, $set);

                return ['(?:' . $body . ')', true, $after];

            case Group::ATOMIC:
                if (static::EMULATES_ATOMIC && $this->lookbehinds > 0) {
                    return [$this->issue($group, IssueKind::Lookbehind, 'an atomic group inside a lookbehind: ' . $this->language() . ' reads a lookbehind backwards'), true, $set];
                }

                $number = static::EMULATES_ATOMIC ? ++$this->groups : 0;
                [$body, $after] = $this->alternation($group->body, $inner, $set);

                return [...$this->atomic($group, $body, $number), $after];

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
                return [$this->issue($group, IssueKind::BranchReset, $this->language() . ' has no branch reset groups'), true, $set];

            default:
                return [$this->issue($group, IssueKind::BacktrackingVerb, sprintf($this->language() . ' has no %s', $group->kind)), true, $set];
        }
    }

    /**
     * @return array{string, bool} the text and whether it is one atom
     */
    protected function atomic(Group $group, string $body, int $number): array
    {
        // a lookahead is atomic: what it took is taken again by the backreference
        return ['(?=(' . $body . '))\\' . $number, false];
    }

    /**
     * @return array{string, bool} the text and whether it is one atom
     */
    protected function possessive(Quantified $quantified, string $repeat, int $number): array
    {
        return ['(?=(' . $repeat . '))\\' . $number, false];
    }

    /**
     * An assertion that may be left out: it says nothing.
     *
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    protected function maybe(Quantified $quantified, string $assertion, array $set): array
    {
        return ['', true, $set];
    }

    /**
     * How a capturing group opens.
     */
    protected function open(Group $group): string
    {
        return $group->name === null ? '(' : '(?<' . $group->name . '>';
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    protected function quantified(Quantified $quantified, Options $options, array $set): array
    {
        $repeated = $quantified->node;

        // ECMA-262 with u repeats no assertion: once is the same, and none when it may be left out
        if ($repeated instanceof Assertion || $repeated instanceof Group && $repeated->isAssertion()) {
            $result = $this->node($repeated, $options, $set);

            return $quantified->min === 0 ? $this->maybe($quantified, $result[0], $set) : $result;
        }

        $possessive = $quantified->mode === Quantified::POSSESSIVE;

        if ($possessive && static::EMULATES_ATOMIC && $this->lookbehinds > 0) {
            return [$this->issue($quantified, IssueKind::Lookbehind, 'a possessive repeat inside a lookbehind: ' . $this->language() . ' reads a lookbehind backwards'), true, $set];
        }

        // the group that makes the repeat possessive opens before the groups inside it
        $number = $possessive && static::EMULATES_ATOMIC ? ++$this->groups : 0;
        [$text, $atom, $after] = $this->node($repeated, $options, $set);
        $after = $quantified->min > 0 ? $after : $set;

        if ($text === '') {
            return ['', true, $after];
        }

        $base = $atom ? $text : '(?:' . $text . ')';
        $count = static::count($quantified->min, $quantified->max);

        if ($possessive) {
            return [...$this->possessive($quantified, $base . $count, $number), $after];
        }

        $lazy = ($quantified->mode === Quantified::LAZY) !== str_contains($options->current, 'U');

        return [$base . $count . ($lazy ? '?' : ''), false, $after];
    }

    /**
     * @param array<int, true> $set
     */
    protected function backreference(Backreference $backreference, Options $options, array $set): string
    {
        $group = $backreference->group;
        $number = is_int($group) ? $group : array_search($group, $this->tree->groups, true);

        if (self::caseless($options) && !$this->uncased($number)) {
            return $this->issue($backreference, IssueKind::CaselessBackreference, 'under i PCRE matches the group\'s text in any case; ' . $this->language() . ' needs the i flag for that, for the whole pattern');
        }

        if ($number === false || !isset($this->numbers[$number])) {
            return $this->issue($backreference, IssueKind::UnsetBackreference, 'the group comes later or is not set here: PCRE fails, ' . $this->language() . ' matches nothing');
        }

        if ($this->lookbehinds > 0 || isset($this->behind[$number])) {
            return $this->issue($backreference, IssueKind::Lookbehind, 'a backreference inside a lookbehind, or to a group in one: ' . $this->language() . ' reads a lookbehind backwards');
        }

        if (!isset($set[$number])) {
            return $this->issue($backreference, IssueKind::UnsetBackreference, 'the group may not be set here: PCRE fails, ' . $this->language() . ' matches nothing');
        }

        return is_int($group) ? '\\' . $this->numbers[$number] : '\\k<' . $group . '>';
    }

    /**
     * @param array<int, true> $set
     *
     * @return array{string, bool, array<int, true>}
     */
    protected function conditional(Conditional $conditional, Options $options, array $set): array
    {
        return [$this->issue($conditional, IssueKind::Conditional, $this->language() . ' has no such conditional groups'), true, $set];
    }

    /**
     * Whether a group takes only characters without cases, such as quotes and digits: i changes nothing
     * for a backreference to it.
     */
    protected function uncased(int|string|false $number): bool
    {
        if (!is_int($number) || !isset($this->captures[$number])) {
            return false;
        }

        $group = $this->captures[$number];
        $safe = CodePoints::of($this->utf ? '[\\p{Nd}\\p{P}\\p{Z}\\p{Cc}\\p{Sm}\\p{Sc}\\p{Sk}]' : '[^a-zA-Z]', $this->utf, '');

        return !Walker::any($group->body, fn (SyntaxNode|ClassItem $node): bool => match (true) {
            $node instanceof Literal, $node instanceof CharacterClass, $node instanceof UnicodeProperty,
            $node instanceof CharacterType && !in_array($node->type, ['R', 'X', 'C'], true) => !CodePoints::contains(
                $safe,
                CodePoints::of((string) $node, $this->utf, 'is', $this->ucp),
            ),
            default => $node instanceof Backreference || $node instanceof Subroutine || $node instanceof Conditional || $node instanceof Verb
                || $node instanceof Callout || $node instanceof OptionSetting || $node instanceof CharacterType || $node instanceof ExtendedCharacterClass,
        });
    }

    protected function verb(Verb $verb): string
    {
        return in_array($verb->name, ['FAIL', 'F'], true) && $verb->argument === null
            ? '(?!)'
            : $this->issue($verb, IssueKind::BacktrackingVerb, $this->language() . ' has no backtracking control verbs');
    }

    protected function issue(SyntaxNode|StartOption $node, IssueKind $kind, string $reason): string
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
    protected function joinBytes(array $issues): array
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
