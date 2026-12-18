<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\InvalidPatternException;

use function array_pop;
use function array_slice;
use function count;
use function ctype_digit;
use function ctype_xdigit;
use function explode;
use function hexdec;
use function implode;
use function in_array;
use function mb_chr;
use function mb_ord;
use function mb_str_split;
use function mb_strlen;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function substr;

/**
 * Reads an ECMA-262 pattern, as RegExp does with its flags, into terms: what each character construct
 * takes, before the i flag, and where everything is. A pattern RegExp would refuse throws; what this
 * library cannot write in PCRE is gathered as issues.
 *
 * @internal
 */
final class Reader
{
    private const SYNTAX = '^$\\.*+?()[]{}|';

    private const LINE_TERMINATORS = [[0x0A, 0x0A], [0x0D, 0x0D], [0x2028, 0x2029]];

    private const DIGITS = [[0x30, 0x39]];

    private const WORD = [[0x30, 0x39], [0x41, 0x5A], [0x5F, 0x5F], [0x61, 0x7A]];

    private const SPACE = [
        [0x09, 0x0D], [0x20, 0x20], [0xA0, 0xA0], [0x1680, 0x1680], [0x2000, 0x200A],
        [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000], [0xFEFF, 0xFEFF],
    ];

    private const CATEGORIES = [
        'Cased_Letter' => 'LC', 'Close_Punctuation' => 'Pe', 'Connector_Punctuation' => 'Pc', 'Control' => 'Cc',
        'Currency_Symbol' => 'Sc', 'Dash_Punctuation' => 'Pd', 'Decimal_Number' => 'Nd', 'Enclosing_Mark' => 'Me',
        'Final_Punctuation' => 'Pf', 'Format' => 'Cf', 'Initial_Punctuation' => 'Pi', 'Letter' => 'L',
        'Letter_Number' => 'Nl', 'Line_Separator' => 'Zl', 'Lowercase_Letter' => 'Ll', 'Mark' => 'M',
        'Math_Symbol' => 'Sm', 'Modifier_Letter' => 'Lm', 'Modifier_Symbol' => 'Sk', 'Nonspacing_Mark' => 'Mn',
        'Number' => 'N', 'Open_Punctuation' => 'Ps', 'Other' => 'C', 'Other_Letter' => 'Lo', 'Other_Number' => 'No',
        'Other_Punctuation' => 'Po', 'Other_Symbol' => 'So', 'Paragraph_Separator' => 'Zp', 'Private_Use' => 'Co',
        'Punctuation' => 'P', 'Separator' => 'Z', 'Space_Separator' => 'Zs', 'Spacing_Mark' => 'Mc',
        'Surrogate' => 'Cs', 'Symbol' => 'S', 'Titlecase_Letter' => 'Lt', 'Unassigned' => 'Cn',
        'Uppercase_Letter' => 'Lu', 'Combining_Mark' => 'M', 'digit' => 'Nd', 'punct' => 'P', 'cntrl' => 'Cc',
    ];

    private const BINARY = [
        'ASCII', 'ASCII_Hex_Digit', 'AHex', 'Alphabetic', 'Alpha', 'Any', 'Assigned', 'Bidi_Control', 'Bidi_C',
        'Bidi_Mirrored', 'Bidi_M', 'Case_Ignorable', 'CI', 'Cased', 'Changes_When_Casefolded', 'CWCF',
        'Changes_When_Casemapped', 'CWCM', 'Changes_When_Lowercased', 'CWL', 'Changes_When_NFKC_Casefolded',
        'CWKCF', 'Changes_When_Titlecased', 'CWT', 'Changes_When_Uppercased', 'CWU', 'Dash',
        'Default_Ignorable_Code_Point', 'DI', 'Deprecated', 'Dep', 'Diacritic', 'Dia', 'Emoji', 'Emoji_Component',
        'EComp', 'Emoji_Modifier', 'EMod', 'Emoji_Modifier_Base', 'EBase', 'Emoji_Presentation', 'EPres',
        'Extended_Pictographic', 'ExtPict', 'Extender', 'Ext', 'Grapheme_Base', 'Gr_Base', 'Grapheme_Extend',
        'Gr_Ext', 'Hex_Digit', 'Hex', 'IDS_Binary_Operator', 'IDSB', 'IDS_Trinary_Operator', 'IDST',
        'ID_Continue', 'IDC', 'ID_Start', 'IDS', 'Ideographic', 'Ideo', 'Join_Control', 'Join_C',
        'Logical_Order_Exception', 'LOE', 'Lowercase', 'Lower', 'Math', 'Noncharacter_Code_Point', 'NChar',
        'Pattern_Syntax', 'Pat_Syn', 'Pattern_White_Space', 'Pat_WS', 'Quotation_Mark', 'QMark', 'Radical',
        'Regional_Indicator', 'RI', 'Sentence_Terminal', 'STerm', 'Soft_Dotted', 'SD', 'Terminal_Punctuation',
        'Term', 'Unified_Ideograph', 'UIdeo', 'Uppercase', 'Upper', 'Variation_Selector', 'VS', 'White_Space',
        'space', 'XID_Continue', 'XIDC', 'XID_Start', 'XIDS',
    ];

    /**
     * @var list<Issue>
     */
    public array $issues = [];

    /**
     * @var array<string, list<int>> the numbers of the groups of each name
     */
    public array $names = [];

    public int $groups = 0;

    /**
     * @var list<string>
     */
    private array $characters;

    private int $at = 0;

    private int $opened = 0;

    /**
     * @var list<array{int, int}> the disjunctions the reader is in, and the branch of each
     */
    private array $path = [];

    private int $disjunctions = 0;

    /**
     * @var array<string, list<list<array{int, int}>>> where each name was given
     */
    private array $namePaths = [];

    /**
     * @var list<Term>
     */
    private array $backreferences = [];

    private readonly bool $unicode;

    private readonly bool $sets;

    public function __construct(private readonly string $source, string $flags)
    {
        $this->characters = mb_str_split($source, 1, 'UTF-8');
        $this->unicode = str_contains($flags, 'u') || str_contains($flags, 'v');
        $this->sets = str_contains($flags, 'v');
    }

    /**
     * Whether two places are in different branches of one disjunction.
     *
     * @param list<array{int, int}> $one
     * @param list<array{int, int}> $other
     */
    private static function apart(array $one, array $other): bool
    {
        foreach ($one as $index => $step) {
            $otherStep = $other[$index] ?? null;

            if ($otherStep === null || $otherStep[0] !== $step[0]) {
                return false;
            }

            if ($otherStep[1] !== $step[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws InvalidPatternException
     */
    public function read(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $this->groups = $this->count();
        $body = $this->disjunction($caseless, $multiline, $dotAll);

        if ($this->at < count($this->characters)) {
            $this->fail($this->peek() === ')' ? 'a ) with no ( before it' : 'unexpected ' . $this->peek());
        }

        foreach ($this->backreferences as $backreference) {
            if ($backreference->name !== null && !isset($this->names[$backreference->name])) {
                $this->fail(sprintf('no group named %s', $backreference->name), $backreference->offset);
            }
        }

        return $body;
    }

    /**
     * The capturing groups, counted before reading: a backreference may come before its group.
     */
    private function count(): int
    {
        $groups = 0;
        $inClass = false;
        $count = count($this->characters);

        for ($i = 0; $i < $count; ++$i) {
            $character = $this->characters[$i];

            if ($character === '\\') {
                ++$i;
            } elseif ($character === '[') {
                $inClass = true;
            } elseif ($character === ']') {
                $inClass = false;
            } elseif ($character === '(' && !$inClass
                && (($this->characters[$i + 1] ?? '') !== '?'
                    || ($this->characters[$i + 2] ?? '') === '<' && !in_array($this->characters[$i + 3] ?? '', ['=', '!'], true))) {
                ++$groups;
            }
        }

        return $groups;
    }

    private function disjunction(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $start = $this->at;
        $disjunction = ++$this->disjunctions;
        $this->path[] = [$disjunction, 0];
        $branches = [$this->alternative($caseless, $multiline, $dotAll)];

        while ($this->peek() === '|') {
            ++$this->at;
            $this->path[count($this->path) - 1] = [$disjunction, count($branches)];
            $branches[] = $this->alternative($caseless, $multiline, $dotAll);
        }

        array_pop($this->path);

        return new Term(Term::ALTERNATION, $start, $this->at - $start, $branches);
    }

    private function alternative(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $start = $this->at;
        $items = [];

        while ($this->at < count($this->characters) && !in_array($this->peek(), ['|', ')'], true)) {
            $items[] = $this->term($caseless, $multiline, $dotAll);
        }

        return new Term(Term::SEQUENCE, $start, $this->at - $start, $items);
    }

    private function term(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $start = $this->at;
        $character = $this->peek();

        if ($character === '^' || $character === '$') {
            ++$this->at;

            return new Term(Term::ASSERTION, $start, 1, value: $character, multiline: $multiline);
        }

        if ($character === '\\' && in_array($this->peek(1), ['b', 'B'], true)) {
            $this->at += 2;

            return new Term(Term::ASSERTION, $start, 2, value: '\\' . $this->characters[$start + 1], caseless: $caseless);
        }

        $lookaround = $this->lookaround();

        if ($lookaround !== null) {
            $this->at += mb_strlen($lookaround, 'UTF-8') + 1;
            $body = $this->disjunction($caseless, $multiline, $dotAll);
            $this->expect(')');
            $term = new Term(Term::LOOKAROUND, $start, $this->at - $start, [$body], value: $lookaround);

            // without u, a lookahead may be repeated (Annex B); a lookbehind never
            if ($this->quantifierFollows()) {
                if ($this->unicode || str_starts_with($lookaround, '?<')) {
                    $this->fail('a lookaround cannot be repeated');
                }

                return $this->quantifier($term, $start);
            }

            return $term;
        }

        $atom = $this->atom($caseless, $multiline, $dotAll);

        return $this->quantifierFollows() ? $this->quantifier($atom, $start) : $atom;
    }

    private function lookaround(): string|null
    {
        if ($this->peek() !== '(' || $this->peek(1) !== '?') {
            return null;
        }

        $next = $this->peek(2) . ($this->peek(2) === '<' ? $this->peek(3) : '');

        return match ($next) {
            '=', '!', '<=', '<!' => '?' . $next,
            default => null,
        };
    }

    private function quantifierFollows(): bool
    {
        $character = $this->peek();

        return in_array($character, ['*', '+', '?'], true) || $character === '{' && $this->braces() !== null;
    }

    /**
     * {n}, {n,} or {n,m} at the reader, as [min, max, length], or null.
     *
     * @return array{int, int|null, int}|null
     */
    private function braces(): array|null
    {
        $text = implode('', array_slice($this->characters, $this->at, 40));

        if (preg_match('{^\\{(\\d+)(,(\\d*))?\\}}', $text, $match) !== 1) {
            return null;
        }

        $min = (int) $match[1];
        $max = !isset($match[2]) ? $min : (($match[3] ?? '') === '' ? null : (int) $match[3]);

        return [$min, $max, mb_strlen($match[0], 'UTF-8')];
    }

    private function quantifier(Term $atom, int $start): Term
    {
        $character = $this->peek();

        if ($character === '{') {
            [$min, $max, $length] = $this->braces() ?? [1, 1, 0];

            if ($max !== null && $max < $min) {
                $this->fail('numbers out of order in a {} quantifier');
            }

            $this->at += $length;
        } else {
            [$min, $max] = match ($character) {
                '*' => [0, null],
                '+' => [1, null],
                default => [0, 1],
            };
            ++$this->at;
        }

        $lazy = $this->peek() === '?';

        if ($lazy) {
            ++$this->at;
        }

        return new Term(Term::REPEAT, $start, $this->at - $start, [$atom], min: $min, max: $max, lazy: $lazy);
    }

    private function atom(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $start = $this->at;
        $character = $this->peek();

        switch ($character) {
            case '.':
                ++$this->at;
                $term = new Term(Term::CHARACTERS, $start, 1, set: $dotAll ? [[0, CodePoints::MAX]] : CodePoints::complement(self::LINE_TERMINATORS));
                $this->unitsIssue($term, 'without u, . takes one half of a character beyond U+FFFF');

                return $term;

            case '(':
                return $this->group($caseless, $multiline, $dotAll);

            case '[':
                return $this->characterClass($caseless);

            case '\\':
                return $this->atomEscape($caseless);

            case '*':
            case '+':
            case '?':
                $this->fail('nothing to repeat');

                // no break
            case '{':
            case '}':
            case ']':
                if ($character === '{' && $this->braces() !== null) {
                    $this->fail('nothing to repeat');
                }

                if ($this->unicode) {
                    $this->fail(sprintf('a lone %s: write \\%s', $character, $character));
                }

                // no break
            default:
                ++$this->at;

                return $this->literal(mb_ord($character, 'UTF-8'), $start, $caseless);
        }
    }

    private function literal(int $codePoint, int $start, bool $caseless): Term
    {
        $term = $caseless
            ? new Term(Term::CHARACTERS, $start, $this->at - $start, set: [[$codePoint, $codePoint]], caseless: true)
            : new Term(Term::TEXT, $start, $this->at - $start, value: mb_chr($codePoint, 'UTF-8'));

        if (!$this->unicode && $codePoint > 0xFFFF) {
            // without u, a character beyond U+FFFF is two, and a quantifier repeats its second half
            $this->issue($term, IssueKind::CodeUnits, 'without u, a character beyond U+FFFF is two UTF-16 units: add the u flag');
        }

        return $term;
    }

    private function group(bool $caseless, bool $multiline, bool $dotAll): Term
    {
        $start = $this->at;
        ++$this->at;

        if ($this->peek() !== '?') {
            $number = ++$this->opened;
            $body = $this->disjunction($caseless, $multiline, $dotAll);
            $this->expect(')');

            return new Term(Term::GROUP, $start, $this->at - $start, [$body], number: $number);
        }

        ++$this->at;

        if ($this->peek() === ':') {
            ++$this->at;
            $body = $this->disjunction($caseless, $multiline, $dotAll);
            $this->expect(')');

            return new Term(Term::NON_CAPTURING, $start, $this->at - $start, [$body]);
        }

        if ($this->peek() === '<') {
            ++$this->at;
            $name = $this->groupName();

            // ES2025: a name again only in another branch
            foreach ($this->namePaths[$name] ?? [] as $path) {
                if (!self::apart($path, $this->path)) {
                    $this->fail(sprintf('a second group named %s in the same branch', $name), $start);
                }
            }

            $this->namePaths[$name][] = $this->path;
            $number = ++$this->opened;
            $this->names[$name][] = $number;
            $body = $this->disjunction($caseless, $multiline, $dotAll);
            $this->expect(')');
            $term = new Term(Term::GROUP, $start, $this->at - $start, [$body], number: $number, name: $name);

            if (preg_match('{^[A-Za-z_][A-Za-z0-9_]{0,31}$}', $name) !== 1) {
                $this->issue($term, IssueKind::GroupName, sprintf('PCRE names a group with ASCII letters, digits and _ only, 32 at most: %s', $name));
            }

            return $term;
        }

        // ES2025 modifiers: (?i:…), (?-i:…), (?i-ms:…)
        $on = '';
        $off = '';
        $minus = false;

        while (in_array($this->peek(), ['i', 'm', 's', '-'], true)) {
            $flag = $this->peek();
            ++$this->at;

            if ($flag === '-') {
                if ($minus) {
                    $this->fail('two - in a modifier group');
                }

                $minus = true;

                continue;
            }

            if (str_contains($on . $off, $flag)) {
                $this->fail(sprintf('the flag %s twice in a modifier group', $flag));
            }

            $minus ? $off .= $flag : $on .= $flag;
        }

        if ($this->peek() !== ':' || $on === '' && $off === '') {
            $this->fail('an unknown group: (?' . $this->peek());
        }

        ++$this->at;
        $body = $this->disjunction(
            str_contains($on, 'i') || $caseless && !str_contains($off, 'i'),
            str_contains($on, 'm') || $multiline && !str_contains($off, 'm'),
            str_contains($on, 's') || $dotAll && !str_contains($off, 's'),
        );
        $this->expect(')');

        return new Term(Term::NON_CAPTURING, $start, $this->at - $start, [$body]);
    }

    private function groupName(): string
    {
        $name = '';

        while ($this->peek() !== '>') {
            if ($this->at >= count($this->characters)) {
                $this->fail('a group name with no >');
            }

            if ($this->peek() === '\\') {
                ++$this->at;
                $this->expectChar('u');
                $name .= mb_chr($this->unicodeEscape(true), 'UTF-8');

                continue;
            }

            $name .= $this->peek();
            ++$this->at;
        }

        ++$this->at;

        if (preg_match('{^[\\p{ID_Start}$_][\\p{ID_Continue}$\\x{200C}\\x{200D}]*$}u', $name) !== 1) {
            $this->fail(sprintf('%s is no group name', $name === '' ? 'nothing' : $name));
        }

        return $name;
    }

    private function atomEscape(bool $caseless): Term
    {
        $start = $this->at;
        ++$this->at;
        $character = $this->peek();

        if ($character === '') {
            $this->fail('\\ at the end of the pattern');
        }

        if (ctype_digit($character) && $character !== '0') {
            $digits = '';

            while (ctype_digit($this->peek())) {
                $digits .= $this->peek();
                ++$this->at;
            }

            if ((int) $digits > $this->groups) {
                if ($this->unicode) {
                    $this->fail(sprintf('\\%s refers to no group', $digits));
                }

                $term = new Term(Term::TEXT, $start, $this->at - $start, value: $digits);
                $this->issue($term, IssueKind::LegacySyntax, 'an octal or identity escape of Annex B: add the u flag and write what is meant');

                return $term;
            }

            $term = new Term(Term::BACKREFERENCE, $start, $this->at - $start, number: (int) $digits, caseless: $caseless);
            $this->backreferences[] = $term;

            return $term;
        }

        if ($character === 'k' && ($this->unicode || $this->hasNames())) {
            ++$this->at;
            $this->expectChar('<');
            $name = $this->groupName();
            $term = new Term(Term::BACKREFERENCE, $start, $this->at - $start, caseless: $caseless, name: $name);
            $this->backreferences[] = $term;

            return $term;
        }

        $set = $this->classEscape($character, $caseless);

        if ($set !== null) {
            $term = new Term(Term::CHARACTERS, $start, $this->at - $start, set: $set[0], caseless: $caseless, value: $set[1]);

            if (CodePoints::highest($set[0]) === CodePoints::MAX && $set[1] === '') {
                $this->unitsIssue($term, sprintf('without u, \\%s takes one half of a character beyond U+FFFF', $character));
            }

            return $term;
        }

        $codePoint = $this->characterEscape(false);

        return $codePoint >= 0xD800 && $codePoint <= 0xDFFF
            // a lone surrogate is in no UTF-8 string
            ? new Term(Term::CHARACTERS, $start, $this->at - $start)
            : $this->literal($codePoint, $start, $caseless);
    }

    private function hasNames(): bool
    {
        return preg_match('{\\(\\?<(?![=!])}', $this->source) === 1;
    }

    /**
     * \d \D \s \S \w \W \p{…} \P{…} at the reader (after its \): the characters, before i, and the property
     * as PCRE writes it, when there is one.
     *
     * @return array{list<array{int, int}>, string}|null
     */
    private function classEscape(string $character, bool $caseless): array|null
    {
        $word = $caseless && $this->unicode ? CaseFolding::close(self::WORD, true) : self::WORD;
        $set = match ($character) {
            'd' => self::DIGITS,
            'D' => CodePoints::complement(self::DIGITS),
            's' => self::SPACE,
            'S' => CodePoints::complement(self::SPACE),
            'w' => $word,
            'W' => CodePoints::complement($word),
            default => null,
        };

        if ($set !== null) {
            ++$this->at;

            return [$set, ''];
        }

        if (($character === 'p' || $character === 'P') && $this->unicode) {
            $start = $this->at - 1;
            ++$this->at;
            $this->expectChar('{');
            $name = '';

            while ($this->peek() !== '}') {
                if ($this->at >= count($this->characters)) {
                    $this->fail('a \\p{ with no }');
                }

                $name .= $this->peek();
                ++$this->at;
            }

            ++$this->at;
            $property = $this->property($name, $start);
            $negated = $character === 'P';

            if ($property === null) {
                return [[], ''];
            }

            $set = CodePoints::of($property, true, '');

            return [$negated ? CodePoints::complement($set) : $set, $negated ? '\\P' . substr($property, 2) : $property];
        }

        return null;
    }

    /**
     * A property of ECMA-262 as PCRE writes it, or null with an issue when PCRE has none.
     */
    private function property(string $name, int $start): string|null
    {
        [$key, $value] = str_contains($name, '=') ? explode('=', $name, 2) : ['', $name];

        if ($key === '' || $key === 'General_Category' || $key === 'gc') {
            $category = self::CATEGORIES[$value] ?? $value;

            if (preg_match('{^(?:[CLMNPSZ][a-z]?|LC)$}', $category) === 1) {
                $pcre = $category === 'LC' ? '\\p{L&}' : '\\p{' . $category . '}';
            } elseif ($key === '' && in_array($value, self::BINARY, true)) {
                $pcre = match ($value) {
                    'Any' => '\\p{Any}',
                    'Assigned' => '\\P{Cn}',
                    'ASCII' => '[\\x00-\\x7F]',
                    default => '\\p{' . $value . '}',
                };
            } else {
                $this->fail(sprintf('%s is no Unicode property', $name), $start);
            }
        } elseif (in_array($key, ['Script', 'sc', 'Script_Extensions', 'scx'], true)) {
            $pcre = '\\p{' . (in_array($key, ['Script', 'sc'], true) ? 'sc' : 'scx') . ':' . $value . '}';
        } else {
            $this->fail(sprintf('%s is no Unicode property', $name), $start);
        }

        if (@preg_match('/' . $pcre . '/u', '') === false) {
            $this->issues[] = new Issue($start, $this->at - $start, implode('', array_slice($this->characters, $start, $this->at - $start)), IssueKind::UnicodeProperty, 'PCRE knows no such property');

            return null;
        }

        return $pcre;
    }

    /**
     * A character escape at the reader (after its \): \n, \cX, \0, \xHH, \uHHHH, \u{…}, an identity escape.
     */
    private function characterEscape(bool $inClass): int
    {
        $character = $this->peek();
        ++$this->at;
        $controls = ['f' => 0x0C, 'n' => 0x0A, 'r' => 0x0D, 't' => 0x09, 'v' => 0x0B];

        if (isset($controls[$character])) {
            return $controls[$character];
        }

        switch ($character) {
            case 'c':
                if (preg_match('{^[A-Za-z]$}', $this->peek()) === 1) {
                    $letter = $this->peek();
                    ++$this->at;

                    return mb_ord($letter, 'UTF-8') % 32;
                }

                if ($this->unicode) {
                    $this->fail('\\c with no letter after it');
                }

                --$this->at;

                return 0x5C;

            case '0':
                if (ctype_digit($this->peek())) {
                    if ($this->unicode) {
                        $this->fail('\\0 followed by a digit');
                    }

                    $this->legacy();
                }

                return 0;

            case 'x':
                $hex = $this->peek() . $this->peek(1);

                if (ctype_xdigit($hex) && mb_strlen($hex, 'UTF-8') === 2) {
                    $this->at += 2;

                    return (int) hexdec($hex);
                }

                if ($this->unicode) {
                    $this->fail('\\x with no two hexadecimal digits');
                }

                return 0x78;

            case 'u':
                return $this->unicodeEscape($this->unicode);

            default:
                if ($this->unicode && !str_contains(self::SYNTAX . '/', $character) && !($inClass && $character === '-')
                    && !($this->sets && $inClass && str_contains('&!#%,:;<=>@`~', $character))) {
                    $this->fail(sprintf('\\%s is no escape', $character));
                }

                if (!$this->unicode && ctype_digit($character)) {
                    $this->legacy();
                }

                return mb_ord($character, 'UTF-8');
        }
    }

    /**
     * \uHHHH, a surrogate pair of them with u, or \u{…} with u; the reader is after the u.
     */
    private function unicodeEscape(bool $unicode): int
    {
        if ($unicode && $this->peek() === '{') {
            $hex = '';
            ++$this->at;

            while (ctype_xdigit($this->peek())) {
                $hex .= $this->peek();
                ++$this->at;
            }

            if ($hex === '' || $this->peek() !== '}' || hexdec($hex) > CodePoints::MAX) {
                $this->fail('a \\u{…} that is no code point');
            }

            ++$this->at;

            return (int) hexdec($hex);
        }

        $hex = implode('', array_slice($this->characters, $this->at, 4));

        if (!ctype_xdigit($hex) || mb_strlen($hex, 'UTF-8') !== 4) {
            if ($unicode) {
                $this->fail('\\u with no four hexadecimal digits');
            }

            return 0x75;
        }

        $this->at += 4;
        $codePoint = (int) hexdec($hex);

        // with u, a high surrogate and a low one written apart are one character
        if ($unicode && $codePoint >= 0xD800 && $codePoint <= 0xDBFF && $this->peek() === '\\' && $this->peek(1) === 'u') {
            $low = implode('', array_slice($this->characters, $this->at + 2, 4));

            if (ctype_xdigit($low) && hexdec($low) >= 0xDC00 && hexdec($low) <= 0xDFFF) {
                $this->at += 6;

                return 0x10000 + (($codePoint - 0xD800) << 10) + ((int) hexdec($low) - 0xDC00);
            }
        }

        return $codePoint;
    }

    private function characterClass(bool $caseless): Term
    {
        $start = $this->at;
        ++$this->at;
        $negated = $this->peek() === '^';

        if ($negated) {
            ++$this->at;
        }

        $set = [];
        $properties = [];

        /** @var list<array{int, int}>|null $written the characters and ranges as written, while there is nothing else */
        $written = [];

        while ($this->peek() !== ']') {
            if ($this->at >= count($this->characters)) {
                $this->fail('a [ with no ]');
            }

            if ($this->sets && ($this->peek() === '[' || in_array($this->peek() . $this->peek(1), ['&&', '--', '\\q'], true))) {
                $this->setOperations($start);

                break;
            }

            [$first, $firstSet, $property] = $this->classAtom($caseless);

            if ($property !== '') {
                $properties[] = $property;
            }

            if ($first === null || $firstSet === []) {
                $written = null;
            }

            if ($this->peek() === '-' && $this->peek(1) !== ']' && $this->peek(1) !== '') {
                $dash = $this->at;
                ++$this->at;
                [$last, $lastSet] = $this->classAtom($caseless);

                if ($first === null || $last === null) {
                    if ($this->unicode) {
                        $this->fail('a range of a class escape such as \\d', $dash);
                    }

                    // Annex B: the - is a character
                    $set = CodePoints::union($set, [...$firstSet, ...$lastSet, [0x2D, 0x2D]]);

                    continue;
                }

                if ($last < $first) {
                    $this->fail('a range out of order', $dash);
                }

                $set = CodePoints::union($set, [[$first, $last]]);

                if ($written !== null && $lastSet !== [] && ($first > 0xDFFF || $last < 0xD800)) {
                    $written[] = [$first, $last];
                } else {
                    $written = null;
                }

                continue;
            }

            $set = CodePoints::union($set, $firstSet);

            if ($written !== null) {
                $written[] = [$first, $first];
            }
        }

        ++$this->at;
        $term = new Term(Term::CHARACTERS, $start, $this->at - $start, set: $set, negated: $negated, caseless: $caseless);
        $term->written = $written === [] ? null : $written;

        // a class of one property, as PCRE writes it
        if (count($properties) === 1 && $set === CodePoints::of($properties[0], true, '')) {
            $term->value = $properties[0];
        }

        if ($negated || CodePoints::highest($set) > 0xFFFF) {
            $this->unitsIssue($term, 'without u, a class takes one UTF-16 unit, half of a character beyond U+FFFF');
        }

        return $term;
    }

    /**
     * One character of a class, or a class escape: [the code point or null, its characters, a property].
     *
     * @return array{int|null, list<array{int, int}>, string}
     */
    private function classAtom(bool $caseless): array
    {
        if ($this->peek() !== '\\') {
            $codePoint = mb_ord($this->peek(), 'UTF-8');
            ++$this->at;

            return [$codePoint, [[$codePoint, $codePoint]], ''];
        }

        ++$this->at;
        $character = $this->peek();

        if ($character === 'b') {
            ++$this->at;

            return [0x08, [[0x08, 0x08]], ''];
        }

        $set = $this->classEscape($character, $caseless);

        if ($set !== null) {
            return [null, $set[0], $set[1]];
        }

        if (ctype_digit($character) && $character !== '0') {
            if ($this->unicode) {
                $this->fail(sprintf('\\%s in a class', $character));
            }

            $this->legacy();
        }

        $codePoint = $this->characterEscape(true);

        return [$codePoint, $codePoint >= 0xD800 && $codePoint <= 0xDFFF ? [] : [[$codePoint, $codePoint]], ''];
    }

    /**
     * Nested classes, && and -- and \q{…} of the v flag: refused, and skipped to the end of the class.
     */
    private function setOperations(int $start): void
    {
        $depth = 1;

        while ($this->at < count($this->characters) && $depth > 0) {
            $character = $this->peek();

            if ($character === '\\') {
                $this->at += 2;

                continue;
            }

            $depth += match ($character) {
                '[' => 1,
                ']' => -1,
                default => 0,
            };

            if ($depth > 0) {
                ++$this->at;
            }
        }

        if ($depth > 0) {
            $this->fail('a [ with no ]');
        }

        $this->issues[] = new Issue($start, $this->at + 1 - $start, implode('', array_slice($this->characters, $start, $this->at + 1 - $start)), IssueKind::UnicodeSets, 'nested classes, && and -- and \\q{…} of the v flag: PCRE has no such sets');
    }

    private function unitsIssue(Term $term, string $reason): void
    {
        if (!$this->unicode) {
            $this->issue($term, IssueKind::CodeUnits, $reason . ': add the u flag');
        }
    }

    private function legacy(): void
    {
        $this->issues[] = new Issue($this->at - 1, 1, $this->peek(-1), IssueKind::LegacySyntax, 'an octal escape of Annex B: add the u flag and write \\x or \\u');
    }

    private function issue(Term $term, IssueKind $kind, string $reason): void
    {
        $this->issues[] = new Issue($term->offset, $term->length, implode('', array_slice($this->characters, $term->offset, $term->length)), $kind, $reason);
    }

    private function expect(string $character): void
    {
        if ($this->peek() !== $character) {
            $this->fail(sprintf('%s expected', $character));
        }

        ++$this->at;
    }

    private function expectChar(string $character): void
    {
        $this->expect($character);
    }

    private function peek(int $ahead = 0): string
    {
        return $this->characters[$this->at + $ahead] ?? '';
    }

    /**
     * @throws InvalidPatternException
     */
    private function fail(string $reason, int|null $at = null): never
    {
        throw new InvalidPatternException(sprintf('Invalid ECMA-262 pattern %s: %s at %d.', $this->source, $reason, $at ?? $this->at), 0);
    }
}
