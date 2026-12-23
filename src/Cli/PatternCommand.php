<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * @internal
 */
interface PatternCommand extends Described
{
    /**
     * @return int the exit code
     *
     * @throws RegularExpressionException told to the person, exit code 2
     */
    public function run(RegularExpression $regex, Options $options, Console $console): int;
}
