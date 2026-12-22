<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\StartOption;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Text\Utf8;
use WeakMap;

use function max;
use function preg_match;
use function preg_match_all;
use function strlen;
use function substr;

/**
 * Where the nodes of a tree were written in its pattern:
 *
 *     $tree = $regex->syntaxTree();
 *     $tree->positions->of($tree->body->branches[0]->items[1])?->text;   // "a++"
 *
 * A node the parser made has a position; one built later, by Transformer or by hand, has none.
 */
final class Positions
{
    /**
     * @var WeakMap<ClassItem|StartOption|SyntaxNode, array{int<0, max>, int<0, max>}> byte offset and length of each node
     */
    private WeakMap $bytes;

    private bool|null $utf8 = null;

    /**
     * @param string $source the pattern without its delimiters, as it was parsed: UTF-8
     * @param bool $utf false: the pattern is bytes, read as one character each
     */
    public function __construct(private string $source = '', private bool $utf = true)
    {
        $this->bytes = new WeakMap();
    }

    public function of(SyntaxNode|ClassItem|StartOption $node): Position|null
    {
        if (!isset($this->bytes[$node])) {
            return null;
        }

        [$byteOffset, $byteLength] = $this->bytes[$node];
        $text = substr($this->source, $byteOffset, $byteLength);

        if (!$this->utf) {
            // a character parsed is a byte written
            $offset = $this->characters(substr($this->source, 0, $byteOffset));
            $length = $this->characters($text);

            return new Position($offset, $length, $offset, $length, preg_match('{[\\x80-\\xFF]}', $text) === 1 ? Utf8::toLatin1($text) : $text);
        }

        return new Position(
            $this->characters(substr($this->source, 0, $byteOffset)),
            $this->characters($text),
            $byteOffset,
            $byteLength,
            $text,
        );
    }

    /**
     * @internal the parser's: the byte offset and length in what it read
     *
     * @return array{int<0, max>, int<0, max>}|null
     */
    public function parsed(SyntaxNode|ClassItem|StartOption $node): array|null
    {
        return $this->bytes[$node] ?? null;
    }

    /**
     * @internal the parser's: where it found the node, in bytes
     *
     * @param int<0, max> $byteOffset
     * @param int<0, max> $byteLength
     */
    public function record(SyntaxNode|ClassItem|StartOption $node, int $byteOffset, int $byteLength): void
    {
        if (!isset($this->bytes[$node])) {
            $this->bytes[$node] = [$byteOffset, $byteLength];
        }
    }

    /**
     * @internal the positions of another tree of the same pattern, for the nodes the two share
     */
    public function copy(self $from): void
    {
        $this->source = $from->source;
        $this->utf = $from->utf;
        $this->utf8 = null;

        foreach ($from->bytes as $node => $position) {
            $this->record($node, ...$position);
        }
    }

    /**
     * @return int<0, max>
     */
    private function characters(string $text): int
    {
        $this->utf8 ??= preg_match('//u', $this->source) === 1;

        // in UTF-8 every byte but the continuation bytes 10xxxxxx starts a character
        return $this->utf8 ? max(0, strlen($text) - (int) preg_match_all('/[\\x80-\\xBF]/', $text)) : strlen($text);
    }
}
