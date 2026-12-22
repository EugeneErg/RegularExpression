<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Format;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\StartOption;

use function in_array;
use function str_contains;
use function str_repeat;

/**
 * Lays a long pattern out over lines, with the x modifier: groups and branches one under another, indented,
 * each line with a comment that says it in words if asked.
 *
 *     (new Formatter(comments: true))->format(RegularExpression::fromPattern('/^(?<year>\d{4})-(?<month>\d\d)$/'));
 *
 *     /
 *         ^                # the start of the string
 *         (?<year>\d{4})   # group 1 "year": a digit, 4 times
 *         …
 *     /x
 *
 * The pattern stays the same: what is laid out is read again, and has to give the same syntax tree. Its own
 * comments are kept. One that cannot be laid out, as with (?-x) in it, is given back as it is.
 */
final readonly class Formatter
{
    private const DELIMITERS = ['/', '~', '%', '@', '!', ';'];

    /**
     * @param int $width the longest line, without its comment; a pattern that fits stays on one line, but
     *                   with comments
     * @param bool $comments say each line in words; a pattern that has comments of its own keeps those only
     * @param int $indent the spaces of one level
     * @param int $margin the spaces before every line, for a pattern inside code
     */
    public function __construct(
        private int $width = 60,
        private bool $comments = false,
        private int $indent = 4,
        private int $margin = 0,
    ) {
    }

    /**
     * @throws RegularExpressionException
     */
    public function format(RegularExpression $regex): RegularExpression
    {
        $source = new Source($regex);
        $fits = !$this->comments && $source->comments === [] && !str_contains($regex->pattern, "\n") && $source->length <= $this->width;

        if ($fits || str_contains($regex->modifiers, 'xx')) {
            return $regex;
        }

        // (*CR): a comment does not end where a line does
        $newlines = array_filter($source->tree->options, static fn (StartOption $option): bool => in_array($option->name, ['CR', 'CRLF', 'NUL'], true)) !== [];

        if ($newlines && $source->comments !== []) {
            return $regex;
        }

        $modifiers = str_contains($regex->modifiers, 'x') ? $regex->modifiers : $regex->modifiers . 'x';
        // # is a comment: it cannot delimit a pattern that has them
        $delimiters = $regex->openDelimiter === '#' ? self::DELIMITERS : [$regex->openDelimiter, ...self::DELIMITERS];

        foreach ($this->comments && !$newlines && $source->comments === [] ? [true, false] : [false] as $comments) {
            foreach ([true, false] as $written) {
                $layout = new Layout($source, $this->width, $this->indent, $this->margin, $comments ? new Explainer() : null, $written);
                $text = $layout->text() . "\n" . str_repeat(' ', $this->margin);

                foreach ($delimiters as $delimiter) {
                    // a comment with the delimiter would have it escaped
                    if ($delimiter !== $regex->openDelimiter && str_contains($text, $delimiter)) {
                        continue;
                    }

                    $formatted = $this->same($source, $text, $modifiers, $delimiter);

                    if ($formatted !== null) {
                        return $formatted;
                    }
                }
            }
        }

        return $regex;
    }

    /**
     * What is laid out, when it is the same pattern, written out and read again too.
     */
    private function same(Source $source, string $text, string $modifiers, string $delimiter): RegularExpression|null
    {
        try {
            $formatted = new RegularExpression($text, $modifiers, $delimiter);
            $tree = (string) $source->tree;
            $again = RegularExpression::fromPattern((string) $formatted);

            return (string) $formatted->syntaxTree() === $tree && (string) $again->syntaxTree() === $tree
                && $formatted->groups() === $source->regex->groups()
                && ($source->said() === [] || (new Source($formatted))->said() === $source->said()) ? $formatted : null;
        } catch (RegularExpressionException) {
            return null;
        }
    }
}
