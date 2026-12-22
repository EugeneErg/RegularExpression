<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use PhpParser\Node\Expr;

/**
 * A call that is given a pattern: which of its arguments has it.
 *
 * @internal
 */
final readonly class PatternCall
{
    /**
     * the pattern, or an array whose values are patterns.
     */
    public const PATTERN = 'pattern';

    /**
     * an array whose keys are patterns.
     */
    public const KEYS = 'keys';

    /**
     * the pattern, a list of patterns, or an array of replacements by pattern.
     */
    public const PATTERN_OR_KEYS = 'patternOrKeys';

    /**
     * a pattern only if it is one: a number or a glob is taken too.
     */
    public const MAYBE = 'maybe';

    /**
     * @param string $name the function or the method, as Preg::match
     * @param Expr $pattern the argument
     * @param self::* $kind what the argument is
     * @param Expr|null $replacement the replacement put in for the pattern
     * @param string $modifiers the modifiers the call adds
     * @param bool $native a preg_*() function, whose patterns the analysers compile themselves
     * @param bool $test only whether the pattern matches is asked for, not what
     */
    public function __construct(
        public string $name,
        public Expr $pattern,
        public string $kind = self::PATTERN,
        public Expr|null $replacement = null,
        public string $modifiers = '',
        public bool $native = false,
        public bool $test = false,
    ) {
    }
}
