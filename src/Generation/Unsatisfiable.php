<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use Exception;

/**
 * This walk cannot go on (a backreference to an unset group, (*FAIL), a class with no character
 * left): the generator starts another one.
 *
 * @internal
 */
final class Unsatisfiable extends Exception
{
}
