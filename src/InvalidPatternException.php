<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

/**
 * PCRE does not compile the pattern: it is wrong, not unsupported.
 */
final class InvalidPatternException extends RegularExpressionException
{
}
