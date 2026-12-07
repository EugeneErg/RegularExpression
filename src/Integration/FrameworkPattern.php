<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

/**
 * A pattern a framework keeps in a string.
 *
 * @internal
 */
final readonly class FrameworkPattern
{
    /**
     * @param string $where where the framework takes it from, such as "Laravel validation rule regex"
     * @param string $source the pattern as written
     * @param bool $fragment a part of a route's pattern, without delimiters and modifiers
     * @param string|null $note why the pattern may not be what it seems, said when it does not compile
     * @param int|null $line where it is written, when not on the line of the node it was found in
     */
    public function __construct(
        public string $where,
        public string $source,
        public bool $fragment,
        public string|null $note = null,
        public int|null $line = null,
    ) {
    }
}
