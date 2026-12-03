<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\PegParser\Expressions\Choice;
use EugeneErg\PegParser\Expressions\Expression;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Peg;

/**
 * The syntax of a PCRE2 pattern as a PEG grammar (eugene-erg/peg-parser).
 *
 * The grammar only splits the pattern into its parts; what the parts mean (a backreference or
 * an octal code, group numbers, flags) is decided by SyntaxTreeBuilder. A pattern PCRE rejects
 * may still be read here: check it with preg first.
 *
 * Extended mode (x, xx) changes the syntax: white space and # comments are ignored, with xx
 * also spaces and tabs in a class. An option setting such as (?x) switches the mode for the
 * rest of its group, so every rule exists once per mode: "body N", "body X", "body XX".
 *
 * @internal
 */
final class PcreGrammar
{
    public const MODE_NORMAL = 'N';

    public const MODE_EXTENDED = 'X';

    public const MODE_EXTENDED_MORE = 'XX';

    // tokens and nodes of the tree
    public const START_OPTION = 'start option';

    public const BAR = 'bar';

    public const SETTING = 'setting';

    public const CHAR = 'char';

    public const ESCAPED = 'escaped';

    public const CONTROL = 'control';

    public const OCTAL = 'octal';

    public const HEX = 'hex';

    public const CODE_POINT = 'code point';

    public const NUMBER = 'number';

    public const TYPE = 'type';

    public const PROPERTY = 'property';

    public const ANCHOR = 'anchor';

    public const DOT = 'dot';

    public const QUOTE = 'quote';

    public const NOTHING = 'nothing';

    public const BACKREFERENCE = 'backreference';

    public const SUBROUTINE = 'subroutine';

    public const CALLOUT = 'callout';

    public const VERB = 'verb';

    public const QUANTIFIER = 'quantifier';

    public const ITEM = 'item';

    public const CLASS_ = 'class';

    public const NEGATE = 'negate';

    public const POSIX = 'posix';

    public const RANGE = 'range';

    public const WORD_BOUNDARY_CLASS = 'word boundary class';

    public const GROUP = 'group';

    public const OPEN = 'open';

    public const CONDITIONAL = 'conditional';

    public const CONDITION = 'condition';

    public const EXTENDED_CLASS = 'extended class';

    /**
     * spaces and tabs PCRE2 10.43+ allows inside braces: \x{ 41 }, \p{ L }.
     */
    private const SPACE = '[\\t ]*+';

    /**
     * groups listed in (*scs:(1,'name',-2)…) and returned by (?1(2,<name>)).
     */
    private const GROUP_LIST = '(?:[+-]?\\d++|<[^>]*+>|\'[^\']*+\')(?:,(?:[+-]?\\d++|<[^>]*+>|\'[^\']*+\'))*+';

    /**
     * @var array<string, Grammar>
     */
    private static array $grammars = [];

    /**
     * @param bool $modernBraces PCRE2 10.43+: {,n} and spaces inside braces are quantifiers
     */
    public static function grammar(string $mode, bool $modernBraces): Grammar
    {
        return self::$grammars[$mode . (int) $modernBraces] ??= new Grammar(
            self::rules($modernBraces),
            'pattern ' . $mode,
        );
    }

    /**
     * @return array<string, Expression>
     */
    private static function rules(bool $modernBraces): array
    {
        $rules = [];

        foreach ([self::MODE_NORMAL, self::MODE_EXTENDED, self::MODE_EXTENDED_MORE] as $mode) {
            $rules += self::modeRules($mode, $modernBraces);
        }

        return $rules;
    }

    /**
     * @return array<string, Expression>
     */
    private static function modeRules(string $mode, bool $modernBraces): array
    {
        $extended = $mode !== self::MODE_NORMAL;
        // what the pattern ignores between items: (?#…) comments, in extended mode also white space
        // (with the Unicode pattern white space PCRE knows) and # comments
        $skip = Peg::pattern(
            $extended
                ? '(?:[\\t\\n\\x0B\\f\\r \\x{85}\\x{200E}\\x{200F}\\x{2028}\\x{2029}]++|\\#[^\\n]*+|\\(\\?\\#[^)]*+\\))*+'
                : '(?:\\(\\?\\#[^)]*+\\))*+',
        );
        $name = '[_\\p{L}][_\\p{L}\\p{N}]*+';

        return [
            'pattern ' . $mode => Peg::seq(
                Peg::many(Peg::token(self::START_OPTION, Peg::pattern(
                    '\\(\\*(?<name>UTF8?+|UCP|CR|LF|CRLF|ANYCRLF|ANY|NUL|BSR_ANYCRLF|BSR_UNICODE|NO_AUTO_POSSESS'
                    . '|NO_DOTSTAR_ANCHOR|NO_JIT|NO_START_OPT|NOTEMPTY|NOTEMPTY_ATSTART|CASELESS_RESTRICT|TURKISH_CASING'
                    . '|LIMIT_(?:HEAP|DEPTH|RECURSION|MATCH)=(?<value>\\d++))\\)',
                ))),
                Peg::ref('body ' . $mode),
            ),

            // items, and after them a "|" or an option setting that changes the mode of the rest
            'body ' . $mode => Peg::seq(
                Peg::many(Peg::ref('item ' . $mode)),
                $skip,
                Peg::optional(Peg::choice(
                    Peg::seq(Peg::token(self::BAR, '|'), Peg::ref('body ' . $mode)),
                    ...self::settings($mode),
                )),
            ),

            'item ' . $mode => Peg::seq(
                $skip,
                Peg::choice(
                    // first: \b is a word boundary here, a backspace only in a class
                    Peg::ref('assertion'),
                    Peg::node(
                        self::ITEM,
                        Peg::ref('atom ' . $mode),
                        Peg::optional($skip, Peg::token(self::QUANTIFIER, Peg::pattern(self::quantifier($modernBraces)))),
                    ),
                ),
            ),

            'atom ' . $mode => Peg::choice(
                // the one verb that takes a quantifier
                Peg::token(self::VERB, Peg::pattern('\\(\\*(?<name>ACCEPT)(?::(?<argument>[^)]*+))?\\)')),
                Peg::ref('group ' . $mode),
                Peg::token(self::WORD_BOUNDARY_CLASS, Peg::pattern('\\[\\[:(?<side>[<>]):\\]\\]')),
                Peg::ref('class ' . $mode),
                Peg::ref('escape'),
                Peg::token(self::DOT, '.'),
                Peg::token(self::CHAR, Peg::pattern($extended ? '[^\\\\^$.\\[|()?*+\\t\\n\\x0B\\f\\r \\#\\x{85}\\x{200E}\\x{200F}\\x{2028}\\x{2029}]' : '[^\\\\^$.\\[|()?*+]', 's')),
            ),

            'class ' . $mode => Peg::node(
                self::CLASS_,
                '[',
                Peg::optional(Peg::token(self::NEGATE, '^')),
                // a "]" right after the opening is a character
                Peg::optional(Peg::token(self::CHAR, ']')),
                Peg::many(
                    $mode === self::MODE_EXTENDED_MORE ? Peg::pattern('[\\t ]*+') : Peg::empty(),
                    Peg::choice(
                        Peg::token(self::POSIX, Peg::pattern('\\[:(?<negative>\\^)?(?<name>[a-z]++):\\]')),
                        Peg::node(self::RANGE, Peg::ref('class char'), '-', Peg::not(']'), Peg::ref('class char')),
                        Peg::ref('class escape'),
                        Peg::ref('class letter escape'),
                        Peg::token(self::CHAR, Peg::pattern($mode === self::MODE_EXTENDED_MORE ? '[^\\\\\\]\\t ]' : '[^\\\\\\]]', 's')),
                    ),
                ),
                $mode === self::MODE_EXTENDED_MORE ? Peg::pattern('[\\t ]*+') : Peg::empty(),
                ']',
            ),

            'group ' . $mode => new Choice(...[
                // a group whose flags change the mode inside it: (?x:…)
                ...array_map(
                    static fn (string $target): Expression => Peg::node(
                        self::GROUP,
                        Peg::token(self::OPEN, Peg::pattern(self::settingPattern($mode, $target, ':'))),
                        Peg::ref('body ' . $target),
                        ')',
                    ),
                    [self::MODE_NORMAL, self::MODE_EXTENDED, self::MODE_EXTENDED_MORE],
                ),
                Peg::node(
                    self::CONDITIONAL,
                    '(?',
                    Peg::choice(
                        Peg::token(self::CONDITION, Peg::pattern(
                            '\\((?:(?<number>[+-]?\\d++)'
                            . '|<(?<name>' . $name . ')>'
                            . "|'(?<name>" . $name . ")'"
                            . '|(?<recursion>R(?:\\d++|&' . $name . ')?+)'
                            . '|(?<define>DEFINE)'
                            . '|(?<version>VERSION>?=\\s*+\\d++(?:\\.\\d++)?)'
                            . '|(?<name>' . $name . '))\\)',
                            'J',
                        )),
                        // an assertion as the condition, perhaps after a callout: (?(?=a)…), (?(?C1)(?=a)…)
                        Peg::seq(
                            Peg::optional(Peg::ref('callout')),
                            Peg::many(Peg::token(self::NOTHING, Peg::pattern('\\\\Q\\\\E|\\\\E'))),
                            Peg::ref('group ' . $mode),
                        ),
                    ),
                    Peg::ref('body ' . $mode),
                    ')',
                ),
                Peg::node(
                    self::GROUP,
                    Peg::token(self::OPEN, Peg::pattern(
                        '\\((?:\\?(?:(?<kind>[:|>=!*]|<[=!*])|P?<(?<name>' . $name . ')>|\'(?<name>' . $name . ')\')'
                        . '|\\*(?<alpha>[a-z_]++):(?:\\((?<list>' . self::GROUP_LIST . ')\\))?)?',
                        'J',
                    )),
                    Peg::ref('body ' . $mode),
                    ')',
                ),
                // a Perl extended class (PCRE2 10.45): kept as written
                Peg::token(self::EXTENDED_CLASS, Peg::pattern(
                    '\\(\\?\\[(?<body>(?:[^\\[\\]\\\\]++|\\\\.|(?<set>\\[(?:[^\\[\\]\\\\]++|\\\\.|(?&set))*+\\]))*+)\\]\\)',
                    's',
                )),
                // recursion and subroutine calls: (?R) (?1) (?-1) (?&name) (?P>name), (?1(2,<n>)) returning groups
                Peg::token(self::SUBROUTINE, Peg::pattern(
                    '\\(\\?(?:(?<recursion>R)|(?<number>[+-]?\\d++)|&(?<name>' . $name . ')|P>(?<name>' . $name . '))'
                    . '(?:\\((?<list>' . self::GROUP_LIST . ')\\))?\\)',
                    'J',
                )),
                Peg::token(self::BACKREFERENCE, Peg::pattern('\\(\\?P=(?<name>' . $name . ')\\)')),
            ]),

            // escapes and characters that may also stand in a class, and the ends of a range
            'class char' => Peg::choice(
                Peg::ref('char escape'),
                Peg::token(self::CHAR, Peg::pattern('[^\\\\\\]]', 's')),
            ),
        ] + ($mode === self::MODE_NORMAL ? self::sharedRules($name) : []);
    }

    /**
     * Rules that do not depend on the mode.
     *
     * @return array<string, Expression>
     */
    private static function sharedRules(string $name): array
    {
        return [
            // things that match no character and take no quantifier
            'assertion' => Peg::choice(
                Peg::token(self::ANCHOR, Peg::pattern('[\\^$]|\\\\[AzZGbBK]')),
                Peg::ref('callout'),
                Peg::token(self::VERB, Peg::pattern('\\(\\*(?!ACCEPT[:)])(?<name>[A-Z]*+)(?::(?<argument>[^)]*+))?\\)')),
                Peg::token(self::NOTHING, '\\E'),
            ),

            'callout' => Peg::token(
                self::CALLOUT,
                Peg::pattern('\\(\\?C(?<callout>\\d*+|([`\'"^%\\#$])(?:(?!\\2).|\\2\\2)*+\\2|\\{[^}]*+\\})\\)', 's'),
            ),

            'escape' => Peg::choice(
                Peg::token(self::QUOTE, Peg::pattern('\\\\Q(?<text>.*?)(?:\\\\E|$)', 's')),
                Peg::token(self::NUMBER, Peg::pattern('\\\\(?<digits>[1-9]\\d*+)')),
                Peg::token(self::BACKREFERENCE, Peg::pattern(
                    '\\\\g(?:\\{' . self::SPACE . '(?<number>[+-]?\\d++)' . self::SPACE . '\\}|(?<number>[+-]?\\d++)'
                    . '|\\{' . self::SPACE . '(?<name>' . $name . ')' . self::SPACE . '\\})'
                    . '|\\\\k(?:<(?<name>' . $name . ')>|\'(?<name>' . $name . ')\'|\\{' . self::SPACE . '(?<name>' . $name . ')' . self::SPACE . '\\})',
                    'J',
                )),
                Peg::token(self::SUBROUTINE, Peg::pattern(
                    '\\\\g(?:<(?<number>[+-]?\\d++)>|\'(?<number>[+-]?\\d++)\'|<(?<name>' . $name . ')>|\'(?<name>' . $name . ')\')',
                    'J',
                )),
                Peg::token(self::TYPE, Peg::pattern('\\\\(?<type>[RX])')),
                Peg::ref('class escape'),
            ),

            // escapes allowed in a class too
            'class escape' => Peg::choice(
                Peg::token(self::QUOTE, Peg::pattern('\\\\Q(?<text>.*?)(?:\\\\E|$)', 's')),
                Peg::token(self::NOTHING, '\\E'),
                Peg::token(self::TYPE, Peg::pattern('\\\\(?<type>[dDhHsSvVwWC]|N(?!\\{' . self::SPACE . 'U\\+))')),
                Peg::token(self::PROPERTY, Peg::pattern(
                    '\\\\(?<letter>[pP])(?:\\{' . self::SPACE . '(?<negative>\\^)?' . self::SPACE . '(?<name>[^}]*?)' . self::SPACE . '\\}'
                    . '|(?<name>[A-Za-z]))',
                    'J',
                )),
                Peg::ref('char escape'),
            ),

            // escapes that stand for one character
            'char escape' => Peg::choice(
                Peg::token(self::CONTROL, Peg::pattern('\\\\(?:(?<letter>[aefnrtb])|c(?<char>[\\x20-\\x7E]))')),
                Peg::token(self::OCTAL, Peg::pattern('\\\\(?:(?<digits>0[0-7]{0,2})|o\\{' . self::SPACE . '(?<digits>[0-7]++)' . self::SPACE . '\\})', 'J')),
                Peg::token(self::HEX, Peg::pattern('\\\\x(?:\\{' . self::SPACE . '(?<digits>[0-9a-fA-F]++)' . self::SPACE . '\\}|(?<digits>[0-9a-fA-F]{0,2}))', 'J')),
                Peg::token(self::CODE_POINT, Peg::pattern('\\\\N\\{' . self::SPACE . 'U\\+(?<digits>[0-9a-fA-F]++)' . self::SPACE . '\\}')),
                Peg::token(self::NUMBER, Peg::pattern('\\\\(?<digits>[1-9]\\d*+)')),
                Peg::token(self::ESCAPED, Peg::pattern('\\\\(?<char>[^a-zA-Z0-9])', 's')),
            ),

            // in a class \g is the letter g, and since PCRE2 10.47 \k the letter k
            'class letter escape' => Peg::token(self::ESCAPED, Peg::pattern('\\\\(?<char>[gk])')),
        ];
    }

    /**
     * An option setting such as (?i) or (?x-s), one per mode it leads to; the rest of the group
     * is read in that mode.
     *
     * @return list<Expression>
     */
    private static function settings(string $mode): array
    {
        $result = [];

        foreach ([self::MODE_NORMAL, self::MODE_EXTENDED, self::MODE_EXTENDED_MORE] as $target) {
            $result[] = Peg::seq(
                Peg::token(self::SETTING, Peg::pattern(self::settingPattern($mode, $target, '\\)'))),
                Peg::ref('body ' . $target),
            );
        }

        return $result;
    }

    /**
     * Option letters, from the mode $from, that lead to the mode $to; $end closes them (")" or ":").
     */
    private static function settingPattern(string $from, string $to, string $end): string
    {
        // letters: i m n s x xx J U r, a with D S W P T (PCRE2 10.43+)
        $letters = '[imnsxJUraDSWPT]*+';
        $flags = '(?<on>(?<reset>\\^)?' . $letters . ')(?:-(?<off>' . $letters . '))?' . $end;
        // looked at from just after "(?": x before the hyphen, xx before it, x after it
        $onX = '(?=\\^?[^-):]*?x)';
        $onXX = '(?=\\^?[^-):]*?xx)';
        $offX = '(?=[^-):]*+-[^):]*?x)';
        $condition = match ($to) {
            // a letter both before and after the hyphen is unset
            self::MODE_EXTENDED_MORE => $onXX . '(?!' . substr($offX, 3, -1) . ')',
            self::MODE_EXTENDED => $onX . '(?!' . substr($onXX, 3, -1) . ')(?!' . substr($offX, 3, -1) . ')',
            // ^ without x unsets x, as does x after the hyphen
            default => '(?:(?=\\^)(?!\\^[^-):]*?x)|' . $offX . ')',
        };
        // the same mode: no ^ and no x at all
        $same = '(?!\\^)(?![^-):]*?x)(?!' . substr($offX, 3, -1) . ')';

        return '\\(\\?' . ($from === $to ? '(?:' . $condition . '|' . $same . ')' : $condition) . $flags;
    }

    private static function quantifier(bool $modernBraces): string
    {
        $braces = $modernBraces
            ? '\\{[\\t ]*+(?:\\d++[\\t ]*+(?:,[\\t ]*+\\d*+[\\t ]*+)?|,[\\t ]*+\\d++[\\t ]*+)\\}'
            : '\\{\\d++(?:,\\d*+)?\\}';

        return '(?:[*+?]|' . $braces . ')[?+]?+';
    }
}
