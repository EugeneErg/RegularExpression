<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

/**
 * Where a node was written in the pattern, without its delimiters: in characters (code points of
 * a UTF-8 pattern; bytes of one that is not UTF-8) and in bytes, and as it was written.
 */
final readonly class Position
{
    /**
     * @param int<0, max> $offset in characters from the start of the pattern
     * @param int<0, max> $length in characters
     * @param int<0, max> $byteOffset in bytes from the start of the pattern
     * @param int<0, max> $byteLength in bytes
     * @param string $text the node as the pattern writes it: "a++", "(?>a|b)", "[[:alpha:]]"
     */
    public function __construct(
        public int $offset,
        public int $length,
        public int $byteOffset,
        public int $byteLength,
        public string $text,
    ) {
    }
}
