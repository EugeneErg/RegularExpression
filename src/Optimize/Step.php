<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

use Closure;
use EugeneErg\RegularExpression\Syntax\Context;

/**
 * What a pass is given: where the node stood, what is known of the pattern, and where to say what
 * it changed.
 */
final readonly class Step
{
    /**
     * @param Closure(string): void $changes
     */
    public function __construct(public Context $context, public Scope $scope, private Closure $changes)
    {
    }

    /**
     * What the pass changed, in plain English, as Optimization::$changes lists it.
     */
    public function change(string $description): void
    {
        ($this->changes)($description);
    }
}
