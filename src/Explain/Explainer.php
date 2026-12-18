<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Explain;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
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
use EugeneErg\RegularExpression\Syntax\Nodes\PosixClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\StartOption;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Text\Utf8;

use function count;
use function is_int;
use function ord;
use function sprintf;

/**
 * A syntax tree in plain English, one part per line, the parts of a part indented under it:
 *
 *     (?<year>\d{4})-(\d\d)?
 *
 *     - group 1 "year":
 *       - a digit, 4 times
 *     - "-"
 *     - optional group 2:
 *       - a digit, 2 times
 *
 *     (new Explainer())->explain(RegularExpression::fromPattern('/(?<year>\d{4})-(\d\d)?/'));
 */
final class Explainer
{
    private const TYPES = [
        '.' => 'any character except a line break',
        'd' => 'a digit',
        'D' => 'a character that is not a digit',
        'w' => 'a word character (letter, digit or _)',
        'W' => 'a character that is not a word character',
        's' => 'a white-space character',
        'S' => 'a character that is not white space',
        'h' => 'a horizontal white-space character',
        'H' => 'a character that is not horizontal white space',
        'v' => 'a vertical white-space character',
        'V' => 'a character that is not vertical white space',
        'R' => 'a line break (\\r\\n, \\n, \\r …)',
        'N' => 'any character except a line break',
        'X' => 'a grapheme: a character with the marks that go with it',
        'C' => 'one code unit (a byte)',
    ];

    private const ASSERTIONS = [
        '^' => 'the start of the string',
        '$' => 'the end of the string, or before a line break at its end',
        '\\A' => 'the start of the string',
        '\\z' => 'the end of the string',
        '\\Z' => 'the end of the string or before a line break at its end',
        '\\b' => 'a word boundary',
        '\\B' => 'not a word boundary',
        '\\G' => 'where the previous match ended',
        '\\K' => 'the reported match starts here',
    ];

    private const OPTIONS = [
        'i' => 'case-insensitive',
        'm' => 'multiline (^ and $ at line breaks)',
        's' => 'dot matches line breaks',
        'x' => 'extended (white space and # comments ignored)',
        'n' => 'no automatic capturing',
        'U' => 'lazy quantifiers by default',
        'J' => 'duplicate group names allowed',
        'a' => 'ASCII-only classes',
        'r' => 'case-insensitive without mixing ASCII and non-ASCII',
    ];

    private const VERBS = [
        'ACCEPT' => 'end the match successfully here',
        'FAIL' => 'fail here and backtrack',
        'F' => 'fail here and backtrack',
        'COMMIT' => 'if the rest fails, the whole match fails',
        'PRUNE' => 'if the rest fails, try the next start position',
        'SKIP' => 'if the rest fails, start again after this point',
        'THEN' => 'if the rest fails, try the next alternative',
    ];

    private const GROUPS = [
        Group::ATOMIC => 'atomic group (never backtracked into)',
        Group::BRANCH_RESET => 'group whose alternatives share group numbers',
        Group::LOOKAHEAD => 'followed by',
        Group::NEGATIVE_LOOKAHEAD => 'not followed by',
        Group::LOOKBEHIND => 'preceded by',
        Group::NEGATIVE_LOOKBEHIND => 'not preceded by',
        Group::NON_ATOMIC_LOOKAHEAD => 'followed by (backtracked into)',
        Group::NON_ATOMIC_LOOKBEHIND => 'preceded by (backtracked into)',
        Group::SCRIPT_RUN => 'characters all from one script',
        Group::ATOMIC_SCRIPT_RUN => 'characters all from one script, atomic',
    ];

    private const CATEGORIES = [
        'L' => 'a letter', 'L&' => 'a cased letter', 'Lu' => 'an uppercase letter', 'Ll' => 'a lowercase letter',
        'Lt' => 'a title-case letter', 'Lm' => 'a modifier letter', 'Lo' => 'another letter',
        'M' => 'a mark', 'Mn' => 'a non-spacing mark', 'Mc' => 'a spacing mark', 'Me' => 'an enclosing mark',
        'N' => 'a number', 'Nd' => 'a decimal digit', 'Nl' => 'a letter number', 'No' => 'another number',
        'P' => 'a punctuation character', 'S' => 'a symbol', 'Sc' => 'a currency symbol', 'Sm' => 'a math symbol',
        'Z' => 'a separator', 'Zs' => 'a space separator', 'C' => 'a control or other character', 'Cc' => 'a control character',
        'Any' => 'any character', 'Xan' => 'a letter or number', 'Xsp' => 'a white-space character',
        'Xwd' => 'a word character', 'Xps' => 'a POSIX space',
    ];

    /**
     * whether ^ and $ match at line breaks (m), and the dot matches them (s), where the walk is.
     */
    private bool $multiline = false;

    private bool $dotAll = false;

    private static function times(Quantified $quantified): string
    {
        $min = $quantified->min;
        $max = $quantified->max;
        $times = match (true) {
            $min === 0 && $max === 1 => 'optional',
            $min === $max => $min === 1 ? 'once' : $min . ' times',
            $max === null => match ($min) {
                0 => 'any number of times',
                1 => 'one or more times',
                default => $min . ' or more times',
            },
            default => $min . ' to ' . $max . ' times',
        };

        return $times . match ($quantified->mode) {
            Quantified::LAZY => ', as few as possible',
            Quantified::POSSESSIVE => ', as many as possible, never given back',
            default => '',
        };
    }

    private static function condition(int|string $condition): string
    {
        return match (true) {
            is_int($condition) => self::groupName($condition) . ' has matched',
            $condition === 'R' => 'inside a recursion',
            str_starts_with($condition, 'R&') => 'inside a call of ' . self::groupName(substr($condition, 2)),
            preg_match('{^R(\\d+)$}', $condition, $match) === 1 => 'inside a call of ' . self::groupName((int) $match[1]),
            str_starts_with($condition, 'VERSION') => 'the PCRE version is ' . substr($condition, 7),
            default => self::groupName($condition) . ' has matched',
        };
    }

    private static function groupName(int|string $group): string
    {
        return is_int($group) ? 'group ' . $group : 'group "' . $group . '"';
    }

    private static function subroutine(Subroutine $subroutine): string
    {
        $text = $subroutine->group === 0 ? 'the whole pattern again (recursion)' : 'the pattern of ' . self::groupName($subroutine->group) . ' again';

        return $subroutine->returns === [] ? $text : $text . ', keeping ' . implode(', ', array_map(self::groupName(...), $subroutine->returns));
    }

    private static function verb(Verb $verb): string
    {
        if ($verb->name === '' || $verb->name === 'MARK') {
            return 'mark ' . self::text((string) $verb->argument);
        }

        $text = self::VERBS[$verb->name] ?? 'verb ' . $verb->name;

        return $verb->argument === null || $verb->argument === '' ? $text : $text . ', mark ' . self::text($verb->argument);
    }

    private static function options(string $on, string $off, bool $reset): string
    {
        $describe = static fn (string $letters): string => implode(', ', array_map(
            static fn (string $letter): string => self::OPTIONS[$letter] ?? $letter,
            array_values(array_unique(str_split(str_replace('xx', 'x', $letters)))),
        ));
        $parts = [];

        if ($reset) {
            $parts[] = 'the modifiers reset';
        }

        if ($on !== '') {
            $parts[] = $describe($on);
        }

        if ($off !== '') {
            $parts[] = 'not ' . $describe($off);
        }

        return implode('; ', $parts);
    }

    private static function property(UnicodeProperty $property): string
    {
        $name = $property->name;
        $text = self::CATEGORIES[$name] ?? (preg_match('{^[A-Z][a-z]+(?:_[A-Z][a-z]+)*$}', $name) === 1
            ? 'a character of the ' . str_replace('_', ' ', $name) . ' script'
            : 'a character with the Unicode property ' . $name);

        return $property->negative ? 'not ' . $text : $text;
    }

    private static function characterClass(CharacterClass $class): string
    {
        $items = array_map(self::classItem(...), $class->items);
        $last = array_pop($items);
        $items = $items === [] ? (string) $last : implode(', ', $items) . ' or ' . $last;

        return ($class->negative ? 'a character other than ' : 'a character from ') . $items;
    }

    private static function classItem(ClassItem $item): string
    {
        return match (true) {
            $item instanceof Literal => self::text($item->value()),
            $item instanceof Range => self::text($item->from->value()) . '–' . self::text($item->to->value()),
            $item instanceof CharacterType => self::TYPES[$item->type] ?? (string) $item,
            $item instanceof UnicodeProperty => self::property($item),
            $item instanceof PosixClass => ($item->negative ? 'not ' : '') . $item->name . ' characters',
            default => $item->toClassString(),
        };
    }

    /**
     * Text in quotes, with characters that cannot be seen named.
     */
    private static function text(string $text): string
    {
        $names = ["\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\f" => '\\f', "\v" => '\\v', "\x1b" => '\\e', "\0" => '\\0'];

        return '"' . preg_replace_callback(
            // bytes beyond ASCII of a pattern without u are shown as \xHH
            Utf8::isValid($text) ? '{[\\x00-\\x1f\\x7f"\\\\]}' : '{[\\x00-\\x1f\\x7f-\\xff"\\\\]}',
            static fn (array $match): string => $names[$match[0]] ?? ($match[0] === '"' || $match[0] === '\\' ? '\\' . $match[0] : sprintf('\\x%02x', ord($match[0]))),
            $text,
        ) . '"';
    }

    private static function line(int $depth, string $text): string
    {
        return str_repeat('  ', $depth) . '- ' . $text;
    }

    /**
     * The pattern in plain English.
     *
     * @throws RegularExpressionException
     */
    public function explain(RegularExpression $regex): string
    {
        return $this->explainTree($regex->syntaxTree(), $regex->modifiers);
    }

    /**
     * A syntax tree in plain English.
     *
     * @param string $modifiers the pattern's modifiers: m and s change what ^, $ and . mean
     */
    public function explainTree(Pattern $pattern, string $modifiers = ''): string
    {
        $this->multiline = str_contains($modifiers, 'm');
        $this->dotAll = str_contains($modifiers, 's');

        $lines = [];

        if ($pattern->options !== []) {
            $lines[] = '- options: ' . implode(', ', array_map(static fn (StartOption $option): string => $option->name, $pattern->options));
        }

        return implode("\n", [...$lines, ...$this->alternation($pattern->body, 0)]);
    }

    /**
     * @return list<string>
     */
    private function alternation(Alternation $alternation, int $depth): array
    {
        if (count($alternation->branches) === 1) {
            return $this->sequence($alternation->branches[0], $depth);
        }

        $lines = [self::line($depth, 'one of:')];

        foreach ($alternation->branches as $branch) {
            $inner = $this->sequence($branch, $depth + 1);
            $lines = [...$lines, ...($inner === [] ? [self::line($depth + 1, 'nothing')] : $inner)];

            if (count($branch->items) > 1 && count($inner) > 1) {
                // a branch of several parts is one option: mark where it ends
                $lines[] = self::line($depth + 1, '(or)');
            }
        }

        if (end($lines) === self::line($depth + 1, '(or)')) {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function sequence(Sequence $sequence, int $depth): array
    {
        $lines = [];
        $text = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof Literal) {
                $text .= $item->value();

                continue;
            }

            if ($text !== '') {
                $lines[] = self::line($depth, self::text($text));
                $text = '';
            }

            $new = $this->node($item, $depth);

            // \d\d: one line, "2 times"
            if (count($new) === 1 && $lines !== [] && preg_match('{^(.*?)(?: — (\\d+) times)?$}', end($lines), $last) === 1
                && $last[1] === $new[0] && !str_ends_with($new[0], ':')) {
                $lines[count($lines) - 1] = $new[0] . ' — ' . ((int) ($last[2] ?? 1) + 1) . ' times';

                continue;
            }

            $lines = [...$lines, ...$new];
        }

        if ($text !== '') {
            $lines[] = self::line($depth, self::text($text));
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function node(SyntaxNode $node, int $depth): array
    {
        return match (true) {
            $node instanceof Quantified => $this->quantified($node, $depth),
            $node instanceof Group => $this->group($node, $depth, ''),
            $node instanceof Conditional => $this->conditional($node, $depth),
            $node instanceof Alternation => $this->alternation($node, $depth),
            $node instanceof Sequence => $this->sequence($node, $depth),
            default => [self::line($depth, $this->simple($node))],
        };
    }

    /**
     * One line for a node that has no parts.
     */
    private function simple(SyntaxNode $node): string
    {
        if ($node instanceof OptionSetting) {
            $this->switch($node->on, $node->off, $node->reset);
        }

        return match (true) {
            $node instanceof CharacterType && $node->type === '.' && $this->dotAll => 'any character',
            $node instanceof Assertion && $node->text === '^' && $this->multiline => 'the start of a line',
            $node instanceof Assertion && $node->text === '$' && $this->multiline => 'the end of a line',
            $node instanceof Literal => self::text($node->value()),
            $node instanceof CharacterType => self::TYPES[$node->type] ?? (string) $node,
            $node instanceof UnicodeProperty => self::property($node),
            $node instanceof CharacterClass => self::characterClass($node),
            $node instanceof ExtendedCharacterClass => 'a character of the set ' . $node,
            $node instanceof Assertion => self::ASSERTIONS[$node->text] ?? 'assertion ' . $node->text,
            $node instanceof Backreference => 'the same text as ' . self::groupName($node->group),
            $node instanceof Subroutine => self::subroutine($node),
            $node instanceof OptionSetting => 'from here on: ' . self::options($node->on, $node->off, $node->reset),
            $node instanceof Verb => self::verb($node),
            $node instanceof Callout => 'callout ' . ($node->argument === '' ? '0' : $node->argument),
            default => (string) $node,
        };
    }

    /**
     * @return list<string>
     */
    private function quantified(Quantified $quantified, int $depth): array
    {
        $times = self::times($quantified);
        $node = $quantified->node;

        if ($node instanceof Group && $node->kind === Group::CAPTURING || $node instanceof Group && $node->kind === Group::NON_CAPTURING) {
            return $this->group($node, $depth, $times);
        }

        $inner = $this->node($node, $depth + 1);

        if (count($inner) === 1) {
            return [self::line($depth, ltrim(substr($inner[0], 2 * ($depth + 1) + 2)) . ' — ' . $times)];
        }

        return [self::line($depth, $times . ':'), ...$inner];
    }

    /**
     * @param string $times how often the group repeats, if it does
     *
     * @return list<string>
     */
    private function group(Group $group, int $depth, string $times): array
    {
        $title = match ($group->kind) {
            Group::CAPTURING => 'group ' . $group->number . ($group->name === null ? '' : ' "' . $group->name . '"'),
            Group::NON_CAPTURING => 'group',
            Group::SCAN_SUBSTRING => 'the text of ' . implode(' or ', array_map(self::groupName(...), $group->groups)) . ' starts with',
            default => self::GROUPS[$group->kind],
        };

        if ($group->on !== '' || $group->off !== '' || $group->reset) {
            $title .= ' with ' . self::options($group->on, $group->off, $group->reset);
        }

        if ($times === 'optional') {
            $title = 'optional ' . $title;
        } elseif ($times !== '') {
            $title .= ' — ' . $times;
        }

        $modes = [$this->multiline, $this->dotAll];
        $this->switch($group->on, $group->off, $group->reset);
        $inner = $this->alternation($group->body, $depth + 1);
        [$this->multiline, $this->dotAll] = $modes;

        // a plain group of one part needs no line of its own
        if ($group->kind === Group::NON_CAPTURING && $title === 'group' && count($inner) === 1) {
            return [self::line($depth, ltrim(substr($inner[0], 2 * ($depth + 1) + 2)))];
        }

        return [self::line($depth, $title . ':'), ...($inner === [] ? [self::line($depth + 1, 'nothing')] : $inner)];
    }

    /**
     * @return list<string>
     */
    private function conditional(Conditional $conditional, int $depth): array
    {
        $condition = $conditional->condition;
        $branches = $conditional->body->branches;

        if ($condition === 'DEFINE') {
            return [self::line($depth, 'definitions, for calls only:'), ...$this->sequence($branches[0], $depth + 1)];
        }

        $lines = match (true) {
            $condition instanceof Group => [self::line($depth, 'if'), ...$this->group($condition, $depth + 1, '')],
            default => [self::line($depth, 'if ' . self::condition($condition))],
        };
        $lines[count($lines) - 1] .= ', then:';
        $lines = [...$lines, ...$this->sequence($branches[0], $depth + 1)];

        if (isset($branches[1])) {
            $lines = [...$lines, self::line($depth, 'else:'), ...$this->sequence($branches[1], $depth + 1)];
        }

        return $lines;
    }

    /**
     * Options switched on or off for the rest of the group.
     */
    private function switch(string $on, string $off, bool $reset): void
    {
        if ($reset) {
            $this->multiline = $this->dotAll = false;
        }

        $this->multiline = ($this->multiline || str_contains($on, 'm')) && !str_contains($off, 'm');
        $this->dotAll = ($this->dotAll || str_contains($on, 's')) && !str_contains($off, 's');
    }
}
