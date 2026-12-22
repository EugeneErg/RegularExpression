<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use Exception;

/**
 * What no automaton can follow, or not in the steps given: the answer is "unknown".
 *
 * @internal
 */
final class Unsupported extends Exception
{
}
