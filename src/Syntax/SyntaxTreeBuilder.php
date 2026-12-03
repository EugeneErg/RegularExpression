<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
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
use LogicException;

use function array_slice;
use function assert;
use function count;
use function ord;
use function strlen;

/**
 * Turns the tree of PcreGrammar into syntax nodes: numbers the groups, resolves relative
 * references, tells backreferences from octal codes, and reads escapes as characters.
 *
 * @internal
 */
final class SyntaxTreeBuilder
{
    private const CONTROLS = ['a' => 7, 'e' => 27, 'f' => 12, 'n' => 10, 'r' => 13, 't' => 9, 'b' => 8];

    private const ALPHA_ASSERTIONS = [
        'pla' => Group::LOOKAHEAD,
        'positive_lookahead' => Group::LOOKAHEAD,
        'nla' => Group::NEGATIVE_LOOKAHEAD,
        'negative_lookahead' => Group::NEGATIVE_LOOKAHEAD,
        'plb' => Group::LOOKBEHIND,
        'positive_lookbehind' => Group::LOOKBEHIND,
        'nlb' => Group::NEGATIVE_LOOKBEHIND,
        'negative_lookbehind' => Group::NEGATIVE_LOOKBEHIND,
        'napla' => Group::NON_ATOMIC_LOOKAHEAD,
        'non_atomic_positive_lookahead' => Group::NON_ATOMIC_LOOKAHEAD,
        'naplb' => Group::NON_ATOMIC_LOOKBEHIND,
        'non_atomic_positive_lookbehind' => Group::NON_ATOMIC_LOOKBEHIND,
        'atomic' => Group::ATOMIC,
        'sr' => Group::SCRIPT_RUN,
        'script_run' => Group::SCRIPT_RUN,
        'asr' => Group::ATOMIC_SCRIPT_RUN,
        'atomic_script_run' => Group::ATOMIC_SCRIPT_RUN,
        'scs' => Group::SCAN_SUBSTRING,
        'scan_substring' => Group::SCAN_SUBSTRING,
    ];

    private const KINDS = [
        ':' => Group::NON_CAPTURING,
        '|' => Group::BRANCH_RESET,
        '>' => Group::ATOMIC,
        '=' => Group::LOOKAHEAD,
        '!' => Group::NEGATIVE_LOOKAHEAD,
        '*' => Group::NON_ATOMIC_LOOKAHEAD,
        '<=' => Group::LOOKBEHIND,
        '<!' => Group::NEGATIVE_LOOKBEHIND,
        '<*' => Group::NON_ATOMIC_LOOKBEHIND,
    ];

    /**
     * capturing groups opened so far.
     */
    private int $count = 0;

    /**
     * @var array<int, string|null>
     */
    private array $groups = [];

    /**
     * @param bool $utf the pattern is UTF-8 (u modifier or (*UTF))
     * @param bool $noAutoCapture the n modifier: plain ( ) groups do not capture
     */
    public function __construct(private readonly bool $utf, private bool $noAutoCapture = false)
    {
    }

    /**
     * @return array{int<0, max>, int<0, max>|null}
     */
    private static function braces(string $text): array
    {
        $parts = explode(',', str_replace([' ', "\t", '{', '}'], '', $text));
        $min = max(0, (int) $parts[0]);

        if (count($parts) === 1) {
            return [$min, $min];
        }

        return [$min, $parts[1] === '' ? null : max(0, (int) $parts[1])];
    }

    /**
     * @return int<0, max>
     */
    private static function code(float|int|false $value): int
    {
        return max(0, (int) $value);
    }

    public function build(Node $root): Pattern
    {
        $options = [];
        $body = [];

        foreach ($root->children as $child) {
            if ($child instanceof Token && $child->name === PcreGrammar::START_OPTION) {
                $options[] = new StartOption(substr($child->text, 2, -1));
            } else {
                $body[] = $child;
            }
        }

        $alternation = $this->body($body);
        ksort($this->groups);

        return new Pattern($alternation, $this->groups, ...$options);
    }

    /**
     * Items, "|" and option settings of a group.
     *
     * @param list<Node|Token> $children
     */
    private function body(array $children, bool $branchReset = false): Alternation
    {
        $noAutoCapture = $this->noAutoCapture;
        $start = $this->count;
        $highest = $start;
        $branches = [];
        $items = [];

        foreach ($children as $child) {
            if ($child instanceof Token && $child->name === PcreGrammar::BAR) {
                $branches[] = new Sequence(...$items);
                $items = [];

                if ($branchReset) {
                    $highest = max($highest, $this->count);
                    $this->count = $start;
                }

                continue;
            }

            if ($child instanceof Token && $child->name === PcreGrammar::SETTING) {
                $items[] = $setting = new OptionSetting(
                    str_replace('^', '', $child->groups['on'] ?? ''),
                    $child->groups['off'] ?? '',
                    isset($child->groups['reset']),
                );
                $this->setOptions($setting->on, $setting->off, $setting->reset);

                continue;
            }

            foreach ($this->item($child) as $item) {
                $items[] = $item;
            }
        }

        $branches[] = new Sequence(...$items);

        if ($branchReset) {
            $this->count = max($highest, $this->count);
        }

        // an option setting lasts to the end of its group
        $this->noAutoCapture = $noAutoCapture;

        return new Alternation(...$branches);
    }

    /**
     * @return list<SyntaxNode>
     */
    private function item(Node|Token $item): array
    {
        if ($item instanceof Token) {
            return match ($item->name) {
                PcreGrammar::ANCHOR => [new Assertion($item->text)],
                PcreGrammar::CALLOUT => [new Callout($item->groups['callout'] ?? '')],
                PcreGrammar::VERB => [$this->verb($item)],
                PcreGrammar::NOTHING => [],
                default => throw new LogicException('Unexpected ' . $item->name . '.'),
            };
        }

        $atom = $this->atom($item->children[0]);
        $quantifier = $item->children[1] ?? null;

        if (!$quantifier instanceof Token || $atom === []) {
            return $atom;
        }

        // a quantifier repeats the last character of \Q…\E or of an octal code with digits after it
        $last = array_pop($atom);
        $atom[] = $this->quantified($last, $quantifier->text);

        return $atom;
    }

    /**
     * @return list<SyntaxNode>
     */
    private function atom(Node|Token $atom): array
    {
        if ($atom instanceof Node) {
            return [match ($atom->name) {
                PcreGrammar::GROUP => $this->group($atom),
                PcreGrammar::CONDITIONAL => $this->conditional($atom),
                PcreGrammar::CLASS_ => $this->characterClass($atom),
                default => throw new LogicException('Unexpected ' . $atom->name . '.'),
            }];
        }

        return match ($atom->name) {
            PcreGrammar::DOT => [new CharacterType(CharacterType::DOT)],
            PcreGrammar::WORD_BOUNDARY_CLASS => [new Assertion($atom->text)],
            PcreGrammar::VERB => [$this->verb($atom)],
            PcreGrammar::QUOTE => $this->quote($atom),
            PcreGrammar::NUMBER => $this->number($atom->groups['digits'] ?? '', false),
            PcreGrammar::BACKREFERENCE => [new Backreference($this->reference($atom->groups))],
            PcreGrammar::SUBROUTINE => [new Subroutine(
                isset($atom->groups['recursion']) ? 0 : $this->reference($atom->groups),
                $this->groupList($atom->groups['list'] ?? ''),
            )],
            PcreGrammar::EXTENDED_CLASS => [new ExtendedCharacterClass($atom->groups['body'] ?? '')],
            PcreGrammar::NOTHING => [],
            default => [$this->syntaxNode($this->classItem($atom))],
        };
    }

    private function syntaxNode(ClassItem $item): SyntaxNode
    {
        if (!$item instanceof SyntaxNode) {
            throw new LogicException('Only a class may contain ' . $item->toClassString() . '.');
        }

        return $item;
    }

    /**
     * @return list<Literal>
     */
    private function quote(Token $quote): array
    {
        $text = $quote->groups['text'] ?? '';

        return array_map(
            fn (string $char): Literal => new Literal(self::code(mb_ord($char, 'UTF-8')), $this->utf),
            $text === '' ? [] : mb_str_split($text, 1, 'UTF-8'),
        );
    }

    /**
     * \ and digits: a backreference, or an octal code and digits.
     *
     * @return list<Backreference|Literal>
     */
    private function number(string $digits, bool $inClass): array
    {
        $number = (int) $digits;

        // \8 or \9 and a number too big for a group: the digits themselves
        if (($digits[0] === '8' || $digits[0] === '9') && ($inClass || $number > 65535)) {
            return array_map(fn (string $digit): Literal => new Literal(ord($digit), $this->utf), str_split($digits));
        }

        if (!$inClass && ($number < 10 || $digits[0] === '8' || $digits[0] === '9' || $number <= $this->count)) {
            return [new Backreference($number)];
        }

        // up to three octal digits, then the digits themselves
        $octal = substr($digits, 0, min(3, strspn($digits, '01234567')));
        $result = $octal === '' ? [] : [new Literal(self::code(octdec($octal)), $this->utf)];
        $rest = substr($digits, strlen($octal));

        foreach ($rest === '' ? [] : str_split($rest) as $digit) {
            $result[] = new Literal(ord($digit), $this->utf);
        }

        return $result;
    }

    private function quantified(SyntaxNode $node, string $text): Quantified
    {
        $mode = Quantified::GREEDY;
        $last = substr($text, -1);

        if (strlen($text) > 1 && ($last === '?' || $last === '+')) {
            $mode = $last;
            $text = substr($text, 0, -1);
        }

        [$min, $max] = match ($text) {
            '*' => [0, null],
            '+' => [1, null],
            '?' => [0, 1],
            default => self::braces($text),
        };

        return new Quantified($node, $min, $max, $mode);
    }

    private function group(Node $group): Group
    {
        $open = $group->children[0];
        assert($open instanceof Token);
        $groups = $open->groups;
        $children = array_slice($group->children, 1);

        // (?i:…): options inside the group only
        if (isset($groups['on'])) {
            $noAutoCapture = $this->noAutoCapture;
            $on = str_replace('^', '', $groups['on']);
            $off = $groups['off'] ?? '';
            $reset = isset($groups['reset']);
            $this->setOptions($on, $off, $reset);
            $body = $this->body($children);
            $this->noAutoCapture = $noAutoCapture;

            return new Group(Group::NON_CAPTURING, $body, on: $on, off: $off, reset: $reset);
        }

        $kind = match (true) {
            isset($groups['alpha']) => self::ALPHA_ASSERTIONS[$groups['alpha']]
                ?? throw new LogicException('Unknown assertion (*' . $groups['alpha'] . ':.'),
            isset($groups['kind']) => self::KINDS[$groups['kind']],
            isset($groups['name']) || !$this->noAutoCapture => Group::CAPTURING,
            default => Group::NON_CAPTURING,
        };

        if ($kind === Group::SCAN_SUBSTRING) {
            $list = $this->groupList($groups['list'] ?? '');

            return new Group($kind, $this->body($children), groups: $list);
        }

        if ($kind !== Group::CAPTURING) {
            return new Group($kind, $this->body($children, $kind === Group::BRANCH_RESET));
        }

        $number = ++$this->count;
        $name = $groups['name'] ?? null;

        if ($name !== null || !isset($this->groups[$number])) {
            $this->groups[$number] = $name;
        }

        return new Group(Group::CAPTURING, $this->body($children), $number, $name);
    }

    private function conditional(Node $conditional): Conditional
    {
        $callout = null;
        $condition = null;
        $children = $conditional->children;

        while ($children !== []) {
            $child = array_shift($children);

            if ($child instanceof Token && $child->name === PcreGrammar::CALLOUT) {
                $callout = new Callout($child->groups['callout'] ?? '');
            } elseif ($child instanceof Token && $child->name === PcreGrammar::CONDITION) {
                $condition = $this->condition($child->groups);

                break;
            } elseif ($child instanceof Node) {
                $condition = $this->group($child);

                break;
            }
        }

        if ($condition === null) {
            throw new LogicException('A conditional group without a condition.');
        }

        return new Conditional($condition, $this->body($children), $callout);
    }

    /**
     * @param array<string, string> $groups
     */
    private function condition(array $groups): int|string
    {
        return match (true) {
            isset($groups['number']) => $this->reference($groups),
            isset($groups['name']) => $groups['name'],
            isset($groups['recursion']) => $groups['recursion'],
            isset($groups['define']) => 'DEFINE',
            default => (string) preg_replace('{\\s++}', '', $groups['version'] ?? ''),
        };
    }

    /**
     * A group a reference points to: a name, a number, or a number relative to here.
     *
     * @param array<string, string> $groups
     */
    private function reference(array $groups): int|string
    {
        if (isset($groups['name'])) {
            return $groups['name'];
        }

        $number = $groups['number'] ?? '0';

        return match ($number[0]) {
            '-' => $this->count + 1 + (int) $number,
            '+' => $this->count + (int) $number,
            default => (int) $number,
        };
    }

    /**
     * 1,<name>,'name',-2: names, and numbers with the relative ones resolved.
     *
     * @return list<int|string>
     */
    private function groupList(string $list): array
    {
        if ($list === '') {
            return [];
        }

        return array_map(
            fn (string $item): int|string => $item[0] === '<' || $item[0] === "'"
                ? substr($item, 1, -1)
                : $this->reference(['number' => $item]),
            explode(',', $list),
        );
    }

    private function characterClass(Node $class): CharacterClass
    {
        $negative = false;

        /** @var list<ClassItem> $items */
        $items = [];
        // an unescaped "-" after a character: a range if a character follows (as in [\Qa\E-\Qz\E])
        $dash = false;

        foreach ($class->children as $index => $child) {
            if ($child instanceof Token && $child->name === PcreGrammar::NEGATE) {
                $negative = true;

                continue;
            }

            if ($child instanceof Token && $child->name === PcreGrammar::CHAR && $child->text === '-' && !$dash
                && end($items) instanceof Literal && isset($class->children[$index + 1])) {
                $dash = true;

                continue;
            }

            $new = match (true) {
                $child instanceof Node => [new Range($this->classLiteral($child->children[0]), $this->classLiteral($child->children[1]))],
                $child->name === PcreGrammar::QUOTE => $this->quote($child),
                $child->name === PcreGrammar::NUMBER => $this->number($child->groups['digits'] ?? '', true),
                $child->name === PcreGrammar::NOTHING => [],
                default => [$this->classItem($child)],
            };

            if ($new === []) {
                continue;
            }

            if ($dash) {
                $dash = false;
                $first = $new[0];

                if ($first instanceof Literal) {
                    $from = array_pop($items);
                    assert($from instanceof Literal);
                    $new[0] = new Range($from, $first);
                } else {
                    $items[] = new Literal(ord('-'), $this->utf);
                }
            }

            foreach ($new as $item) {
                assert($item instanceof ClassItem);
                $items[] = $item;
            }
        }

        if ($dash) {
            $items[] = new Literal(ord('-'), $this->utf);
        }

        return new CharacterClass($negative, ...$items);
    }

    private function classLiteral(Node|Token $token): Literal
    {
        if ($token instanceof Token && $token->name === PcreGrammar::NUMBER) {
            $literal = $this->number($token->groups['digits'] ?? '', true)[0] ?? null;
            assert($literal instanceof Literal);

            return $literal;
        }

        $item = $token instanceof Token ? $this->classItem($token) : null;

        if (!$item instanceof Literal) {
            throw new LogicException('A range ends with a character, not ' . $token->text . '.');
        }

        return $item;
    }

    /**
     * Characters, escapes and types that stand alone or in a class.
     */
    private function classItem(Token $token): ClassItem
    {
        $groups = $token->groups;

        return match ($token->name) {
            PcreGrammar::CHAR => new Literal(self::code(mb_ord($token->text, 'UTF-8')), $this->utf),
            PcreGrammar::ESCAPED => new Literal(self::code(mb_ord($groups['char'] ?? '', 'UTF-8')), $this->utf),
            PcreGrammar::CONTROL => new Literal(
                isset($groups['char'])
                    ? ord(strtoupper($groups['char'])) ^ 0x40
                    : self::CONTROLS[$groups['letter'] ?? 'a'],
                $this->utf,
            ),
            PcreGrammar::OCTAL => new Literal(self::code(octdec($groups['digits'] ?? '0')), $this->utf),
            PcreGrammar::HEX => new Literal(self::code(hexdec('0' . ($groups['digits'] ?? ''))), $this->utf),
            PcreGrammar::CODE_POINT => new Literal(self::code(hexdec($groups['digits'] ?? '0')), $this->utf),
            PcreGrammar::TYPE => new CharacterType($groups['type'] ?? ''),
            PcreGrammar::PROPERTY => new UnicodeProperty(
                // PCRE ignores spaces in a property name: \p{ L u } is \p{Lu}
                str_replace([' ', "\t"], '', $groups['name'] ?? ''),
                (($groups['letter'] ?? 'p') === 'P') !== isset($groups['negative']),
            ),
            PcreGrammar::POSIX => new PosixClass($groups['name'] ?? '', isset($groups['negative'])),
            default => throw new LogicException('Unexpected ' . $token->name . '.'),
        };
    }

    private function verb(Token $verb): Verb
    {
        return new Verb($verb->groups['name'] ?? '', $verb->groups['argument'] ?? null);
    }

    private function setOptions(string $on, string $off, bool $reset): void
    {
        if ($reset) {
            $this->noAutoCapture = false;
        }

        if (str_contains($on, 'n')) {
            $this->noAutoCapture = true;
        }

        if (str_contains($off, 'n')) {
            $this->noAutoCapture = false;
        }
    }
}
