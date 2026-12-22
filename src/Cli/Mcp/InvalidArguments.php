<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Mcp;

use RuntimeException;

/**
 * Arguments a tool cannot work with: told to the model, which may call again.
 *
 * @internal
 */
final class InvalidArguments extends RuntimeException
{
}
