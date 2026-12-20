<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Callout;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use Stringable;

use function array_count_values;
use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function bin2hex;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function random_bytes;
use function sprintf;
use function str_contains;
use function str_split;
use function trim;

use const PCRE_VERSION;

/**
 * The pattern of RegularExpression::template(): values put in at {{name}}. Text is matched as it
 * is; a Part, a RegularExpression, goes in as a part of the pattern, in a non-capturing group of its own
 * options where it needs one, with the numbers of the groups, of its own and of the template, moved to where they
 * now stand.
 *
 * @internal
 */
final class Template
{
    /**
     * options a group can switch on and off for the part inside it.
     */
    private const LOCAL = 'imnsxUJ';

    /**
     * modifiers of the whole pattern: a part and the template must agree on them.
     */
    private const GLOBAL = 'uDA';

    /**
     * @var list<Part> the parts, by the number of their place
     */
    private array $parts = [];

    private readonly string $token;

    private function __construct(private readonly string $modifiers)
    {
        $this->token = 'template-' . bin2hex(random_bytes(6)) . '-';
    }

    /**
     * The text as a pattern that matches exactly it, in every mode: like preg_quote(), and white space
     * escaped too, which the x modifier would otherwise drop. Safe inside a character class as well.
     */
    public static function quote(string $text): string
    {
        return (string) preg_replace('{\\s}', '\\\\$0', preg_quote($text));
    }

    /**
     * @param array<string, float|int|list<float|int|Part|string|Stringable>|Part|string|Stringable> $values
     *
     * @return string the pattern, without delimiters
     *
     * @throws RegularExpressionException
     */
    public static function fill(string $pattern, array $values, string $modifiers): string
    {
        $template = new self($modifiers);
        $used = [];
        $missing = [];
        $text = (string) preg_replace_callback(
            // a placeholder is not preceded by an odd number of backslashes
            '{(?<!\\\\)((?:\\\\\\\\)*+)\\{\\{([A-Za-z_]\\w*+)\\}\\}}',
            static function (array $match) use ($template, $values, &$used, &$missing): string {
                $name = $match[2];

                if (!array_key_exists($name, $values)) {
                    $missing[] = $name;

                    return $match[0];
                }

                $used[$name] = true;

                return $match[1] . $template->value($values[$name]);
            },
            $pattern,
        );
        $unused = array_diff(array_keys($values), array_keys($used));

        if ($missing !== [] || $unused !== []) {
            throw new RegularExpressionException(
                trim(($missing === [] ? '' : 'No value for {{' . implode('}}, {{', array_unique($missing)) . '}}. ')
                . ($unused === [] ? '' : 'No placeholder for ' . implode(', ', $unused) . '.')),
                0,
            );
        }

        return $template->parts === [] ? $text : $template->compose($text, $pattern);
    }

    /**
     * The node with the numbers of the groups it refers to or is moved.
     *
     * @param callable(int): int $move
     *
     * @throws RegularExpressionException
     */
    private static function renumber(SyntaxNode $node, callable $move, bool $part): SyntaxNode
    {
        $list = static fn (array $groups): array => array_map(static fn (int|string $group): int|string => is_int($group) ? $move($group) : $group, $groups);

        return match (true) {
            $node instanceof Group => new Group(
                $node->kind,
                $node->body,
                $node->number === null ? null : $move($node->number),
                $node->name,
                $node->on,
                $node->off,
                $node->reset,
                $list($node->groups),
            ),
            $node instanceof Backreference && is_int($node->group) => new Backreference($move($node->group)),
            $node instanceof Subroutine => new Subroutine(self::called($node->group, $move, $part), $list($node->returns)),
            $node instanceof Conditional && is_int($node->condition) => new Conditional($move($node->condition), $node->body, $node->callout),
            $node instanceof Conditional && is_string($node->condition) && preg_match('{^R(\\d++)$}', $node->condition, $match) === 1 => new Conditional('R' . $move((int) $match[1]), $node->body, $node->callout),
            default => $node,
        };
    }

    /**
     * @param callable(int): int $move
     *
     * @throws RegularExpressionException
     */
    private static function called(int|string $group, callable $move, bool $part): int|string
    {
        if ($group !== 0) {
            return is_int($group) ? $move($group) : $group;
        }

        if ($part) {
            throw new RegularExpressionException('A part cannot call the whole pattern with (?R): in a template it would call the template.', 0);
        }

        return 0;
    }

    /**
     * @param float|int|list<float|int|Part|string|Stringable>|Part|string|Stringable $value
     */
    private function value(array|float|int|Part|string|Stringable $value): string
    {
        if (!is_array($value)) {
            return $this->one($value);
        }

        // none of no values: nothing matches
        return $value === [] ? '(*FAIL)' : '(?:' . implode('|', array_map($this->one(...), $value)) . ')';
    }

    private function one(float|int|Part|string|Stringable $value): string
    {
        if (!$value instanceof Part) {
            return self::quote((string) $value);
        }

        $this->parts[] = $value;

        // a callout stands in its place while the template is read: it neither captures nor matches,
        // and in a group it can be repeated
        return '(?:(?C"' . $this->token . (count($this->parts) - 1) . '"))';
    }

    /**
     * @throws RegularExpressionException
     */
    private function compose(string $text, string $shown): string
    {
        $tree = Reader::read($text, $this->modifiers, explode(' ', PCRE_VERSION)[0], $shown);
        $utf = Reader::isUtf($text, $this->modifiers);
        $parts = [];
        // a name may stand twice within one part or the template, as (?J) or (?|…) let it: only across them is it given twice
        $names = array_unique(array_filter($tree->groups, is_string(...)));

        foreach ($this->parts as $index => $part) {
            $parts[$index] = $part->tree;
            $this->check($part, $utf);
            $names = [...$names, ...array_unique(array_filter($parts[$index]->groups, is_string(...)))];
        }

        $twice = array_keys(array_filter(array_count_values($names), static fn (int $count): bool => $count > 1));

        if ($twice !== [] && !str_contains($this->modifiers, 'J')) {
            throw new RegularExpressionException(sprintf(
                'The group name %s is given twice: rename the groups of a part with ->prefixed(\'…\').',
                implode(', ', array_map(static fn (string $name): string => '<' . $name . '>', $twice)),
            ), 0);
        }

        [$shifts, $bases] = $this->numbers($tree, $parts);

        $template = Transformer::transform(
            $tree,
            function (SyntaxNode $node, Context $context) use ($shifts, $bases, $parts): SyntaxNode {
                $slot = $this->wrapped($node);

                if ($slot !== null) {
                    $part = $this->parts[$slot];
                    $body = Transformer::transform(
                        $parts[$slot],
                        static fn (SyntaxNode $inner): SyntaxNode => self::renumber($inner, static fn (int $number): int => $number + $bases[$slot], true),
                        $part->modifiers,
                    )->body;
                    // the options of the part, where they differ from those of the place
                    $mine = array_filter(str_split(self::LOCAL), static fn (string $option): bool => str_contains($part->modifiers, $option));
                    $there = array_filter(str_split(self::LOCAL), $context->has(...));

                    $on = implode('', array_diff($mine, $there));
                    // J is left as it is: a part without it may still sit in a template that allows a name twice
                    $off = implode('', array_diff($there, $mine, ['J']));

                    // a group only where one is needed: for options, a repeat, or branches, and to keep a
                    // (?i) of the part from reaching past it
                    return $on === '' && $off === '' && !$context->parent() instanceof Quantified && count($body->branches) === 1
                        && array_filter($body->branches[0]->items, static fn (SyntaxNode $item): bool => $item instanceof OptionSetting) === []
                        ? $body->branches[0]
                        : new Group(Group::NON_CAPTURING, $body, on: $on, off: $off);
                }

                return self::renumber($node, static function (int $number) use ($shifts): int {
                    if (!array_key_exists($number, $shifts)) {
                        throw new RegularExpressionException(sprintf(
                            'The template refers to group %d, which it does not have: refer to a group of a part by its name.',
                            $number,
                        ), 0);
                    }

                    return $number + $shifts[$number];
                }, false);
            },
            $this->modifiers,
        );

        return (string) $template;
    }

    /**
     * @throws RegularExpressionException the part cannot go into a template
     */
    private function check(Part $part, bool $utf): void
    {
        if ($part->tree->options !== []) {
            throw new RegularExpressionException('A part cannot have start options such as (*UTF): ' . $part->shown, 0);
        }

        foreach (str_split(self::GLOBAL) as $modifier) {
            $mine = $modifier === 'u' ? $utf : str_contains($this->modifiers, $modifier);

            if ($mine !== str_contains($part->modifiers, $modifier)) {
                throw new RegularExpressionException(sprintf(
                    'A part and the template must agree on the %s modifier, which is for the whole pattern: %s',
                    $modifier,
                    $part->shown,
                ), 0);
            }
        }
    }

    /**
     * Where the groups go: what each group number of the template moves by, and where the
     * numbers of each part start.
     *
     * @param array<int, Pattern> $parts
     *
     * @return array{array<int, int>, array<int, int>}
     *
     * @throws RegularExpressionException
     */
    private function numbers(Pattern $tree, array $parts): array
    {
        $shifts = [];
        $bases = [];
        $highest = 0;
        $inserted = 0;

        Walker::walk($tree, function (SyntaxNode $node, Context $context) use (&$shifts, &$bases, &$highest, &$inserted, $parts): void {
            if ($node instanceof Group && $node->number !== null) {
                $shifts[$node->number] ??= $inserted;
                $highest = max($highest, $node->number);

                return;
            }

            $slot = $this->slot($node);

            if ($slot === null) {
                return;
            }

            foreach ($context->ancestors as $ancestor) {
                if ($ancestor instanceof Group && $ancestor->kind === Group::BRANCH_RESET) {
                    throw new RegularExpressionException('A part cannot go into a branch reset group (?|…).', 0);
                }
            }

            $bases[$slot] = $highest + $inserted;
            $groups = array_keys($parts[$slot]->groups);
            $inserted += $groups === [] ? 0 : max($groups);
        }, $this->modifiers);

        if (count($bases) !== count($this->parts)) {
            throw new RegularExpressionException('A part cannot go into a character class, \\Q…\\E or a comment.', 0);
        }

        return [$shifts, $bases];
    }

    /**
     * The place of a part: the group around its callout.
     */
    private function wrapped(SyntaxNode $node): int|null
    {
        if (!$node instanceof Group || $node->kind !== Group::NON_CAPTURING || $node->on !== '' || $node->off !== ''
            || count($node->body->branches) !== 1 || count($node->body->branches[0]->items) !== 1) {
            return null;
        }

        return $this->slot($node->body->branches[0]->items[0]);
    }

    private function slot(SyntaxNode $node): int|null
    {
        if (!$node instanceof Callout || preg_match('{^"' . $this->token . '(\\d++)"$}', $node->argument, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }
}
