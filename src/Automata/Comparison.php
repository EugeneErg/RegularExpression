<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

/**
 * The answer to a question about two patterns: yes, proven for every subject; no, with a subject that
 * shows it, checked by PCRE itself; or unknown, with the reason.
 */
final readonly class Comparison
{
    /**
     * @param bool|null $holds true: proven; false: refuted by $subject; null: unknown, for the $reason
     * @param string|null $subject the shortest subject that refutes it
     * @param int $offset where in it the search starts, in bytes, as the last argument of preg_match()
     * @param string|null $reason why it is unknown: what in a pattern no automaton follows
     */
    public function __construct(
        public bool|null $holds,
        public string|null $subject = null,
        public int $offset = 0,
        public string|null $reason = null,
    ) {
    }
}
