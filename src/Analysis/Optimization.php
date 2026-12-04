<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Analysis;

use EugeneErg\RegularExpression\RegularExpression;

/**
 * A pattern written shorter, and what was changed.
 */
final readonly class Optimization
{
    /**
     * @param RegularExpression $original the pattern as it was
     * @param RegularExpression $optimized the same pattern shorter; the original itself when there was nothing to change
     * @param list<string> $changes what was changed, in plain English
     */
    public function __construct(
        public RegularExpression $original,
        public RegularExpression $optimized,
        public array $changes,
    ) {
    }

    public function changed(): bool
    {
        return $this->changes !== [];
    }
}
