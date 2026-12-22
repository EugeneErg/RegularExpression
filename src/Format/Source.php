<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Format;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_slice;
use function count;
use function implode;
use function str_split;

/**
 * A pattern as it is written: the text of each node, and the comments, which the tree does not have.
 *
 * @internal
 */
final readonly class Source
{
    public Pattern $tree;

    /**
     * in bytes, as all the places here are.
     */
    public int $length;

    /**
     * @var array<int, array{string, bool}> by where each is: the text, and whether it is on the line of what is before it
     */
    public array $comments;

    /**
     * @var array<int, true> the places of white space that means nothing, and of comments
     */
    private array $blank;

    /**
     * @var list<string> its bytes
     */
    private array $characters;

    /**
     * @throws RegularExpressionException
     */
    public function __construct(public RegularExpression $regex)
    {
        $this->tree = $regex->syntaxTree();
        $this->characters = $regex->pattern === '' ? [] : str_split($regex->pattern);
        $this->length = count($this->characters);
        [$this->comments, $this->blank] = $this->comments();
    }

    /**
     * @return array{int, int}|null from and to
     */
    public function place(SyntaxNode $node): array|null
    {
        $position = $this->tree->positions->of($node);

        if ($position === null) {
            return null;
        }

        $to = $position->byteOffset + $position->byteLength;

        // with x the parser takes the space and the comments after a part for its own
        while ($to > $position->byteOffset + 1 && isset($this->blank[$to - 1])) {
            --$to;
        }

        return [$position->byteOffset, $to];
    }

    public function text(int $from, int $to): string
    {
        return implode('', array_slice($this->characters, $from, $to - $from));
    }

    /**
     * What the comments say, for none to be lost.
     *
     * @return list<string>
     */
    public function said(): array
    {
        return array_values(array_filter(array_column($this->comments, 0), static fn (string $text): bool => $text !== ''));
    }

    /**
     * Whether there is a comment inside a node.
     */
    public function commented(SyntaxNode $node): bool
    {
        $place = $this->place($node);

        foreach ($this->comments as $at => $_) {
            if ($place !== null && $at > $place[0] && $at < $place[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * What no node takes, but white space and the marks of groups, is a comment.
     *
     * @return array{array<int, array{string, bool}>, array<int, true>} the comments, and what is no part of the pattern
     */
    private function comments(): array
    {
        $taken = [];
        Walker::any($this->tree->body, function (SyntaxNode|ClassItem $node) use (&$taken): bool {
            if (!$node instanceof SyntaxNode || $node instanceof Alternation || $node instanceof Sequence || $node instanceof Group
                || $node instanceof Conditional || $node instanceof Quantified) {
                return false;
            }

            $position = $this->tree->positions->of($node);
            [$from, $to] = $position === null ? [0, 0] : [$position->byteOffset, $position->byteOffset + $position->byteLength];

            for ($at = $from; $at < $to; ++$at) {
                $taken[$at] = true;
            }

            return false;
        });
        $comments = [];
        $blank = [];
        $newline = true;

        for ($at = 0; $at < $this->length; ++$at) {
            $character = $this->characters[$at];

            if (isset($taken[$at])) {
                $newline = false;

                continue;
            }

            if ($character === '\\') {
                // an escaped # is a character
                ++$at;
                $newline = false;

                continue;
            }

            $end = null;

            if ($character === '#') {
                $end = "\n";
            } elseif ($character === '(' && $this->text($at, $at + 3) === '(?#') {
                $end = ')';
            }

            if ($end === null) {
                if (trim($character) === '') {
                    $blank[$at] = true;
                    $newline = $newline || $character === "\n";
                } else {
                    $newline = false;
                }

                continue;
            }

            $from = $at + ($end === ')' ? 3 : 1);

            $to = $from;

            while ($to < $this->length && $this->characters[$to] !== $end) {
                ++$to;
            }

            $comments[$at] = [trim((string) preg_replace('{\\s++}', ' ', $this->text($from, $to))), !$newline];
            $newline = $end === "\n";

            for (; $at < $to; ++$at) {
                $blank[$at] = true;
            }

            $blank[$to] = true;
        }

        return [$comments, $blank];
    }
}
