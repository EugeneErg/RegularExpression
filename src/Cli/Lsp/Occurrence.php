<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function strlen;

/**
 * A pattern in a file.
 *
 * @internal
 */
final readonly class Occurrence
{
    /**
     * @param RegularExpression|RegularExpressionException $regex the pattern, or why it does not compile
     * @param int $from the byte of the file the string with it starts at
     * @param int $to the byte after it
     * @param Literal|null $literal the string it is written in, when it is one
     * @param int $start where the pattern, without delimiters, starts in the string
     * @param string $source the pattern as written, without delimiters
     * @param bool $whole whether the string is the pattern with its delimiters and modifiers, and nothing else
     * @param bool $fragment whether it is a part of a route's pattern
     */
    public function __construct(
        public RegularExpression|RegularExpressionException $regex,
        public int $from,
        public int $to,
        public Literal|null $literal,
        public int $start,
        public string $source,
        public bool $whole,
        public bool $fragment,
        public string|null $note = null,
    ) {
    }

    /**
     * The place in the file of a part of the pattern, given in bytes; of the whole string when it cannot be told.
     *
     * @return array{int, int}
     */
    public function place(int|null $offset, int|null $length): array
    {
        return $this->literal === null || $offset === null || $length === null
            ? [$this->from, $this->to]
            : $this->literal->place($this->start + $offset, $length);
    }

    /**
     * Code points of the pattern, as a finding counts them, in bytes.
     */
    public function bytes(int $characters): int
    {
        return preg_match('//u', $this->source) === 1
            && preg_match('{^.{' . $characters . '}}su', $this->source, $before) === 1 ? strlen($before[0]) : $characters;
    }
}
