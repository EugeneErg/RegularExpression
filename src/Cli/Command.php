<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

/**
 * @internal
 */
interface Command extends Described
{
    /**
     * @param list<string> $arguments what is no option
     *
     * @return int the exit code
     */
    public function run(array $arguments, Options $options, Console $console): int;
}
