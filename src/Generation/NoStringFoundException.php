<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * No string was found for a pattern: it cannot match at all (as [^\s\S] or a(?!a)a), cannot within the
 * lengths asked for, or the generator gave up looking.
 */
final class NoStringFoundException extends RegularExpressionException
{
}
