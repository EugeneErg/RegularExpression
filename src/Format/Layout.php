<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Format;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_filter;
use function array_map;
use function count;
use function implode;
use function max;
use function mb_strlen;
use function min;
use function preg_match;
use function preg_replace;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * The lines of a pattern, put down one after another.
 *
 * @internal
 */
final class Layout
{
    /**
     * the farthest a comment is put to stand under the others.
     */
    private const COLUMN = 48;

    /**
     * the longest comment of several parts on one line.
     */
    private const SAID = 70;

    /**
     * @var list<array{string, string}> each line and its comment
     */
    private array $lines = [];

    /**
     * the comments of the pattern put down so far are those before this place.
     */
    private int $at = 0;

    /**
     * @param Explainer|null $explainer says each line in words; null: no comments but those there are
     * @param bool $written the parts as they are written, \x41 and {1,}; false: as the tree writes them
     */
    public function __construct(
        private readonly Source $source,
        private readonly int $width,
        private readonly int $indent,
        private readonly int $margin,
        private readonly Explainer|null $explainer,
        private readonly bool $written,
    ) {
    }

    private static function length(string $text): int
    {
        return preg_match('//u', $text) === 1 ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    /**
     * Text put after text: \1 and a digit after it stay apart.
     */
    private static function join(string $one, string $other): string
    {
        return $one . (preg_match('{\\\\(?:\\d+|g[+-]?\\d+|x[0-9a-f]?|c)$}Di', $one) === 1 && preg_match('{^[0-9a-f]}i', $other) === 1 ? ' ' : '') . $other;
    }

    public function text(): string
    {
        $tree = $this->source->tree;
        $this->alternation($tree->body, 1);
        $this->comments($this->source->length + 1, 1);
        $column = 0;

        foreach ($this->lines as [$line, $comment]) {
            $column = $comment === '' || $line === '' ? $column : max($column, min(self::length($line), self::COLUMN));
        }

        $text = implode('', array_map(strval(...), $tree->options));

        foreach ($this->lines as [$line, $comment]) {
            $text .= "\n" . match (true) {
                $comment === '' => $line,
                trim($line) === '' => $line . '# ' . $comment,
                default => $line . str_repeat(' ', max(0, $column - self::length($line)) + 2) . '# ' . $comment,
            };
        }

        return $text;
    }

    private function alternation(Alternation $alternation, int $depth): void
    {
        $several = count($alternation->branches) > 1;

        foreach ($alternation->branches as $index => $branch) {
            $line = $several ? $this->line($branch) : null;

            // | foo, or | alone and the branch under it
            if ($line !== null) {
                $this->put(($index === 0 ? '  ' : '| ') . $line, $depth, $this->say(...$branch->items), $branch);

                continue;
            }

            if ($index > 0) {
                $this->put('|', $depth);
            }

            $this->sequence($branch, $several ? $depth + 1 : $depth);
        }
    }

    private function sequence(Sequence $sequence, int $depth): void
    {
        $text = '';
        $said = [];

        foreach ([...$this->runs($sequence), []] as $run) {
            $first = $run[0] ?? null;
            $line = match (count($run)) {
                0 => null,
                1 => $this->line($run[0]),
                default => array_reduce($run, fn (string $text, SyntaxNode $item): string => self::join($text, $this->whole($item)), ''),
            };
            $room = $this->width - $depth * $this->indent;
            $joined = $line === null ? '' : self::join($text, $line);

            if ($first !== null && $line !== null && ($text === '' || self::length($joined) <= $room && $this->together($said[count($said) - 1], $first))) {
                $text = $joined;
                $said = [...$said, ...$run];

                continue;
            }

            if ($text !== '') {
                $this->put($text, $depth, $this->say(...$said), ...$said);
            }

            [$text, $said] = $line === null ? ['', []] : [$line, $run];

            if ($first !== null && $line === null) {
                $this->open($first, $depth);
            }
        }
    }

    /**
     * The items, the characters of a text together: a word is not broken.
     *
     * @return list<non-empty-list<SyntaxNode>>
     */
    private function runs(Sequence $sequence): array
    {
        $runs = [];
        $before = null;

        foreach ($sequence->items as $item) {
            $last = count($runs) - 1;

            if ($before instanceof Literal && $item instanceof Literal && isset($runs[$last]) && count($runs[$last]) < $this->width / 2 && $this->together($before, $item)) {
                $runs[$last][] = $item;
            } else {
                $runs[] = [$item];
            }

            $before = $item;
        }

        return $runs;
    }

    /**
     * Whether two items go on one line: with comments only the characters of a text do.
     */
    private function together(SyntaxNode $one, SyntaxNode $other): bool
    {
        // a comment between them ends the line
        $end = $this->source->place($one)[1] ?? 0;
        $start = $this->source->place($other)[0] ?? 0;

        foreach ($this->source->comments as $at => $_) {
            if ($at >= $end && $at < $start) {
                return false;
            }
        }

        // lines with comments are as somebody wanted them
        if ($this->source->comments !== [] && str_contains($this->source->text($end, $start), "\n")) {
            return false;
        }

        return $this->explainer === null || $one instanceof Literal && $other instanceof Literal;
    }

    /**
     * A group over several lines: what opens it, its body, what closes it.
     */
    private function open(SyntaxNode $item, int $depth): void
    {
        [$node, $quantifier] = $item instanceof Quantified ? [$item->node, $this->quantifier($item)] : [$item, ''];

        if (!$node instanceof Group && !$node instanceof Conditional) {
            // a class longer than the line
            $this->put($this->atom($item), $depth, $this->say($item), $item);

            return;
        }

        $from = $this->source->place($node)[0] ?? 0;
        $this->comments($from, $depth);
        $this->at = $from;
        $this->put($this->opening($node), $depth, $this->head($item));
        $this->alternation($node->body, $depth + 1);
        $this->comments($this->source->place($node)[1] ?? 0, $depth + 1);
        $this->put(')' . $quantifier, $depth);
        $this->at = max($this->at, $this->source->place($item)[1] ?? 0);
    }

    /**
     * The node on one line; null when it is too long for one, or has a comment in it.
     */
    private function line(SyntaxNode $node): string|null
    {
        if ($this->source->commented($node)) {
            return null;
        }

        $line = $this->whole($node);

        if (!$node instanceof Sequence) {
            $group = $node instanceof Quantified ? $node->node : $node;

            // with comments a group of several parts is said part by part
            if ($this->explainer !== null && ($group instanceof Group || $group instanceof Conditional) && $this->say($node) === '') {
                return null;
            }
        } elseif ($this->explainer !== null && $node->items !== [] && $this->say(...$node->items) === '') {
            return null;
        }

        // branches are easier to read one under another
        return self::length($line) <= ($this->branches($node) ? $this->width / 2 : $this->width) ? $line : null;
    }

    private function branches(SyntaxNode $node): bool
    {
        return Walker::any($node, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Alternation && count($node->branches) > 1);
    }

    private function whole(SyntaxNode $node): string
    {
        return match (true) {
            $node instanceof Alternation => implode('|', array_map($this->whole(...), $node->branches)),
            $node instanceof Sequence => array_reduce($node->items, fn (string $text, SyntaxNode $item): string => self::join($text, $this->whole($item)), ''),
            $node instanceof Quantified => $this->whole($node->node) . $this->quantifier($node),
            $node instanceof Group, $node instanceof Conditional => $this->opening($node) . $this->whole($node->body) . ')',
            default => $this->atom($node),
        };
    }

    /**
     * A part that is not taken apart, as it is written where that is the same with x.
     */
    private function atom(SyntaxNode $node): string
    {
        if ($node instanceof Quantified) {
            return $this->atom($node->node) . $this->quantifier($node);
        }

        $text = $this->source($node);

        return $text !== null && ($node instanceof CharacterClass || str_starts_with($text, '\\') && strlen($text) > 1 && !str_starts_with($text, '\\Q')) ? $text : (string) $node;
    }

    private function quantifier(Quantified $quantified): string
    {
        $canonical = substr((string) $quantified, strlen((string) $quantified->node));
        $whole = $this->written ? $this->source->place($quantified) : null;
        $inner = $this->source->place($quantified->node);
        $text = $whole === null || $inner === null ? '' : trim($this->source->text($inner[1], $whole[1]));

        return preg_match('/^(?:[*+?]|\\{[\\d, ]+\\})[+?]?$/D', $text) === 1 ? $text : $canonical;
    }

    /**
     * What a group starts with: "(?<year>".
     */
    private function opening(Conditional|Group $node): string
    {
        $canonical = substr((string) $node, 0, -strlen($node->body . ')'));
        $text = $this->source($node) ?? '';

        return preg_match('{^\\(\\?(?:P<\\w+>|\'\\w+\')}u', $text, $match) === 1 ? $match[0] : $canonical;
    }

    private function source(SyntaxNode $node): string|null
    {
        $place = $this->written ? $this->source->place($node) : null;

        return $place === null ? null : $this->source->text(...$place);
    }

    /**
     * What a line is in words; "" when there are to be none, or it takes more than a line.
     */
    private function say(SyntaxNode ...$items): string
    {
        if ($this->explainer === null || $items === []) {
            return '';
        }

        $lines = $this->explained(...$items);

        if (count($lines) === 2 && str_ends_with($lines[0], ':') && count($items) === 1) {
            // group 1 "year": a digit, 4 times
            return $lines[0] . ' ' . $lines[1];
        }

        $said = implode(', ', $lines);

        return array_filter($lines, static fn (string $line): bool => str_ends_with($line, ':') || str_starts_with($line, 'or')) !== [] || self::length($said) > self::SAID && count($items) > 1 ? '' : $said;
    }

    /**
     * What a group is, without what is in it.
     */
    private function head(SyntaxNode $item): string
    {
        return $this->explainer === null ? '' : rtrim($this->explained($item)[0] ?? '', ':');
    }

    /**
     * @return list<string>
     */
    private function explained(SyntaxNode ...$items): array
    {
        $text = $this->explainer?->explainTree(new Pattern(new Alternation(new Sequence(...$items))), $this->source->regex->modifiers) ?? '';

        return array_values(array_map(
            static fn (string $line): string => (string) preg_replace('{^\\s*+- }', '', $line),
            array_filter(explode("\n", $text), static fn (string $line): bool => trim($line) !== ''),
        ));
    }

    private function put(string $text, int $depth, string $comment = '', SyntaxNode ...$nodes): void
    {
        $from = $nodes === [] ? null : $this->source->place($nodes[0])[0] ?? null;

        if ($from !== null) {
            $this->comments($from, $depth);
        }

        // "-" says no more than - does
        $plain = $comment === '"' . ltrim($text, '| \\') . '"' || $comment === '"' . $text . '"';
        $this->lines[] = [str_repeat(' ', $this->margin + $depth * $this->indent) . $text, $plain ? '' : $comment];
        $last = $nodes[count($nodes) - 1] ?? null;
        $this->at = max($this->at, $last === null ? 0 : $this->source->place($last)[1] ?? 0);
    }

    /**
     * The comments of the pattern before a place: on the line of what they follow, or on lines of their own.
     */
    private function comments(int $before, int $depth): void
    {
        foreach ($this->source->comments as $at => [$text, $follows]) {
            if ($at < $this->at || $at >= $before) {
                continue;
            }

            $last = count($this->lines) - 1;

            if ($follows && $last >= 0 && $this->lines[$last][1] === '') {
                $this->lines[$last][1] = $text;
            } elseif ($text !== '') {
                $this->lines[] = [str_repeat(' ', $this->margin + $depth * $this->indent), $text];
            }

            $this->at = $at + 1;
        }
    }
}
