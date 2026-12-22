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
     * Characters of the pattern, as a finding counts them, in bytes of what is written.
     */
    public function bytes(int $characters): int
    {
        if (!$this->regex instanceof RegularExpression) {
            return $characters;
        }

        // a route's part is compiled between delimiters of its own, with u
        $pattern = $this->fragment ? $this->source : $this->regex->pattern;
        $bytes = $this->regex->isUtf() && preg_match('{^.{' . $characters . '}}su', $pattern, $before) === 1 ? strlen($before[0]) : $characters;

        if ($pattern === $this->source) {
            return $bytes;
        }

        // the delimiter is escaped where it is written, and not in the pattern
        $escaped = '\\' . $this->regex->openDelimiter;
        $at = 0;

        for ($done = 0; $done < $bytes; ++$done) {
            $at += substr($this->source, $at, 2) === $escaped && $pattern[$done] !== '\\' ? 2 : 1;
        }

        return $at;
    }
}
