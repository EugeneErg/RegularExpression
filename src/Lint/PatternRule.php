<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

/**
 * A rule called once, after the walk, on the pattern as a whole: its modifiers, its text.
 */
interface PatternRule extends Rule
{
    public function checkPattern(Check $check): void;
}
