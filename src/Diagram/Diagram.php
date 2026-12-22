<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Diagram;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Options;

use function array_map;
use function array_slice;
use function count;
use function implode;
use function is_int;
use function mb_strwidth;
use function ord;
use function preg_replace_callback;
use function sprintf;
use function str_contains;

/**
 * A pattern as a railroad diagram, in SVG: a string matches when it goes from the left end to the right.
 *
 *     file_put_contents('date.svg', (new Diagram())->svg(RegularExpression::fromPattern('/(\d{4})-(\d\d)?/')));
 *
 * One file with no scripts and no links, for a page or a README; dark where the reader's system is. A
 * box tells in words what it takes when it is pointed at.
 */
final readonly class Diagram
{
    private const TYPES = [
        'd' => 'digit', 'D' => 'not a digit', 'w' => 'word character', 'W' => 'not a word character',
        's' => 'white space', 'S' => 'not white space', 'h' => 'space or tab', 'H' => 'not space or tab',
        'v' => 'vertical space', 'V' => 'not vertical space', 'R' => 'line break', 'N' => 'any but line break',
        'X' => 'grapheme', 'C' => 'byte',
    ];

    private const ASSERTIONS = [
        '\\A' => 'start', '\\z' => 'end', '\\Z' => 'end, \\n allowed', '\\b' => 'word boundary', '\\B' => 'not a word boundary',
        '\\G' => 'end of last match', '\\K' => 'match starts here',
    ];

    private const GROUPS = [
        Group::ATOMIC => 'atomic',
        Group::BRANCH_RESET => 'same numbers in each branch',
        Group::LOOKAHEAD => 'followed by',
        Group::NEGATIVE_LOOKAHEAD => 'not followed by',
        Group::LOOKBEHIND => 'preceded by',
        Group::NEGATIVE_LOOKBEHIND => 'not preceded by',
        Group::NON_ATOMIC_LOOKAHEAD => 'followed by',
        Group::NON_ATOMIC_LOOKBEHIND => 'preceded by',
        Group::SCRIPT_RUN => 'one script',
        Group::ATOMIC_SCRIPT_RUN => 'one script, atomic',
    ];

    /**
     * the most a line of a box holds, and the most lines of one.
     */
    private const LONGEST_LINE = 34;

    private const MOST_LINES = 10;

    /**
     * @param int $width the pattern goes on in another row when it is wider than this
     */
    public function __construct(private int $width = 960)
    {
    }

    private static function group(int|string $group): string
    {
        return is_int($group) ? 'group ' . $group : 'group "' . $group . '"';
    }

    /**
     * Characters as they are, those not seen by name.
     */
    private static function text(string $text): string
    {
        $names = ["\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\f" => '\\f', "\v" => '\\v', "\x1B" => '\\e', "\0" => '\\0'];

        return preg_match('//u', $text) === 1
            ? (string) preg_replace_callback(
                '{[\\p{C}\\p{Zl}\\p{Zp}]|(?! )\\p{Zs}|^\\p{M}}u',
                static fn (array $match): string => $names[$match[0]] ?? sprintf('\\x{%X}', mb_ord($match[0], 'UTF-8')),
                $text,
            )
            : (string) preg_replace_callback('{[^ -~]}', static fn (array $match): string => $names[$match[0]] ?? sprintf('\\x%02X', ord($match[0])), $text);
    }

    /**
     * The lines of a box: the pieces with commas between them, as many on a line as fit.
     *
     * @param list<string> $pieces
     *
     * @return non-empty-list<string>
     */
    private static function lines(string $title, array $pieces): array
    {
        $lines = [$title];

        foreach ($pieces as $index => $piece) {
            $piece .= $index < count($pieces) - 1 ? ',' : '';
            $last = count($lines) - 1;

            if ($index > 0 && mb_strwidth($lines[$last] . ' ' . $piece, 'UTF-8') <= self::LONGEST_LINE) {
                $lines[$last] .= ' ' . $piece;
            } elseif ($index === 0 && count($pieces) === 1) {
                $lines[$last] .= ' ' . $piece;
            } else {
                $lines[] = $piece;
            }
        }

        return count($lines) <= self::MOST_LINES
            ? $lines
            : [...array_slice($lines, 0, self::MOST_LINES), sprintf('… and %d lines more', count($lines) - self::MOST_LINES)];
    }

    private static function classItem(ClassItem $item): string
    {
        return match (true) {
            $item instanceof Literal => '"' . self::text($item->value()) . '"',
            $item instanceof Range => self::text($item->from->value()) . '–' . self::text($item->to->value()),
            $item instanceof CharacterType => self::TYPES[$item->type] ?? (string) $item,
            default => $item->toClassString(),
        };
    }

    /**
     * @throws RegularExpressionException
     */
    public function svg(RegularExpression $regex): string
    {
        $tree = $regex->syntaxTree();
        $options = new Options($regex->modifiers);
        $endOnly = str_contains($regex->modifiers, 'D');
        $branches = $tree->body->branches;
        $parts = array_map(static fn (object $option): Part => Layout::box([(string) $option], 'place'), $tree->options);

        // a long pattern of one branch goes on in the next row
        $rows = count($branches) === 1
            ? Layout::rows([...$parts, ...$this->items($branches[0], $options, $endOnly)], $this->width)
            : [Layout::row([...$parts, $this->alternation($tree->body, $options, $endOnly)])];

        return Layout::svg($rows, (string) $regex, str_contains($regex->modifiers, 'i') ? 'i: letters in any case' : '');
    }

    private function alternation(Alternation $alternation, Options $options, bool $endOnly): Part
    {
        return Layout::choice(array_map(
            fn (Sequence $branch): Part => Layout::row($this->items($branch, $options, $endOnly)),
            $alternation->branches,
        ));
    }

    /**
     * The parts of a sequence, letters that stand together in one box.
     *
     * @return list<Part>
     */
    private function items(Sequence $sequence, Options $options, bool $endOnly): array
    {
        $parts = [];
        $text = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof Literal) {
                $text .= $item->value();

                continue;
            }

            if ($text !== '') {
                $parts[] = $this->literal($text, $options);
                $text = '';
            }

            if ($item instanceof OptionSetting) {
                $options->change($item->on, $item->off, $item->reset);
            }

            $parts[] = $this->node($item, $options, $endOnly);
        }

        if ($text !== '') {
            $parts[] = $this->literal($text, $options);
        }

        return $parts;
    }

    private function literal(string $text, Options $options): Part
    {
        $caseless = str_contains($options->current, 'i') && preg_match('{\\p{L}}u', $text) === 1;

        return Layout::box(['"' . self::text($text) . '"'], 'text', $caseless ? 'in any case' : '');
    }

    private function node(SyntaxNode $node, Options $options, bool $endOnly): Part
    {
        return match (true) {
            $node instanceof Quantified => $this->quantified($node, $options, $endOnly),
            $node instanceof Group => $this->framed($node, $options, $endOnly),
            $node instanceof Conditional => $this->conditional($node, $options, $endOnly),
            $node instanceof Alternation => $this->alternation($node, $options, $endOnly),
            $node instanceof Sequence => Layout::row($this->items($node, $options, $endOnly)),
            $node instanceof Literal => $this->literal($node->value(), $options),
            $node instanceof CharacterClass => Layout::box(
                self::lines($node->negative ? 'any but' : 'one of', array_map(self::classItem(...), $node->items)),
                'set',
                $this->words($node, $options),
            ),
            $node instanceof CharacterType => Layout::box(
                [$node->type === '.' ? (str_contains($options->current, 's') ? 'any character' : 'any but line break') : self::TYPES[$node->type] ?? (string) $node],
                'set',
                $this->words($node, $options),
            ),
            $node instanceof Assertion => Layout::box([match (true) {
                $node->text === '^' => str_contains($options->current, 'm') ? 'start of line' : 'start',
                $node->text === '$' => str_contains($options->current, 'm') ? 'end of line' : ($endOnly ? 'end' : 'end, \\n allowed'),
                default => self::ASSERTIONS[$node->text] ?? $node->text,
            }], 'place', $node->text === '$' && $endOnly ? '' : $this->words($node, $options)),
            $node instanceof Backreference => Layout::box(['same text as ' . self::group($node->group)], 'call', $this->words($node, $options)),
            $node instanceof Subroutine => Layout::box([$node->group === 0 ? 'the whole pattern' : 'as ' . self::group($node->group)], 'call', $this->words($node, $options)),
            $node instanceof UnicodeProperty => Layout::box([(string) $node], 'set', $this->words($node, $options)),
            default => Layout::box([self::text((string) $node)], 'place', $this->words($node, $options)),
        };
    }

    /**
     * What the explainer says of a node.
     */
    private function words(SyntaxNode $node, Options $options): string
    {
        return ltrim((new Explainer())->explainTree(new Pattern(new Alternation(new Sequence($node))), $options->current), '- ');
    }

    private function quantified(Quantified $quantified, Options $options, bool $endOnly): Part
    {
        $min = $quantified->min;
        $max = $quantified->max;
        $label = match (true) {
            $max === 1 => '',
            $min === $max => $min . ' times',
            $max === null => $min > 1 ? $min . ' or more times' : '',
            $min === 0 => 'up to ' . $max . ' times',
            default => $min . ' to ' . $max . ' times',
        };
        $lazy = ($quantified->mode === Quantified::LAZY) !== (str_contains($options->current, 'U') && $quantified->mode !== Quantified::POSSESSIVE);
        $mode = match (true) {
            $quantified->mode === Quantified::POSSESSIVE => 'never given back',
            $lazy && $min !== $max => 'as few as possible',
            default => '',
        };

        return Layout::repeat(
            $this->node($quantified->node, $options, $endOnly),
            $min === 0,
            $max !== 1,
            implode(', ', array_filter([$label, $mode], static fn (string $part): bool => $part !== '')),
        );
    }

    private function framed(Group $group, Options $options, bool $endOnly): Part
    {
        $inner = clone $options;
        $inner->change($group->on, $group->off, $group->reset);
        $body = $this->alternation($group->body, $inner, $endOnly);
        $set = $group->on . ($group->off === '' ? '' : '-' . $group->off);

        return match (true) {
            $group->kind === Group::CAPTURING => Layout::frame($body, 'group ' . $group->number . ($group->name === null ? '' : ' "' . $group->name . '"'), 'group'),
            $group->kind === Group::NON_CAPTURING => $set === '' ? $body : Layout::frame($body, 'with ' . $set, 'group'),
            $group->kind === Group::SCAN_SUBSTRING => Layout::frame($body, 'in the text of ' . implode(', ', array_map(self::group(...), $group->groups)), 'look'),
            default => Layout::frame($body, self::GROUPS[$group->kind], $group->isAssertion() ? 'look' : 'group'),
        };
    }

    private function conditional(Conditional $conditional, Options $options, bool $endOnly): Part
    {
        $condition = $conditional->condition;
        $branches = $conditional->body->branches;

        if ($condition === 'DEFINE') {
            return Layout::frame($this->alternation($conditional->body, clone $options, $endOnly), 'definitions, passed by', 'look');
        }

        $yes = Layout::frame(Layout::row($this->items($branches[0], clone $options, $endOnly)), 'then', 'group');
        $no = isset($branches[1])
            ? Layout::frame(Layout::row($this->items($branches[1], clone $options, $endOnly)), 'else', 'group')
            : Layout::frame(Layout::nothing(), 'else', 'group');
        $if = $condition instanceof Group
            ? Layout::frame($this->framed($condition, $options, $endOnly), 'if', 'look')
            : Layout::box(['if ' . (is_int($condition) || preg_match('{^(?:R|VERSION)}', $condition) !== 1 ? self::group($condition) . ' is set' : $condition)], 'call');

        return Layout::row([$if, Layout::choice([$yes, $no])]);
    }
}
