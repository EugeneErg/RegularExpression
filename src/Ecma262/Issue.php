<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

/**
 * A construct of a PCRE pattern that has no ECMA-262 equivalent.
 */
final readonly class Issue
{
    /**
     * @param int $offset where it is, in characters of the pattern without delimiters: code points when
     *                    the pattern is UTF-8, bytes otherwise
     * @param int $length its length, counted the same way
     * @param string $construct the text at that place, as (?R)
     * @param IssueKind $kind what it is: stable, to decide on
     * @param string $reason why, for people: may be reworded in any release
     */
    public function __construct(
        public int $offset,
        public int $length,
        public string $construct,
        public IssueKind $kind,
        public string $reason,
    ) {
    }
}
