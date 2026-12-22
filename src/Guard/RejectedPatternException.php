<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Guard;

use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * A pattern the guard does not take.
 */
final class RejectedPatternException extends RegularExpressionException
{
    public function __construct(public readonly Rejection $rejection)
    {
        parent::__construct($rejection->message, 0);
    }
}
