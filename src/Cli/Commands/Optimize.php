<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\RegularExpression;

/**
 * regex optimize: a shorter pattern that matches the same.
 *
 * @internal
 */
final class Optimize implements PatternCommand
{
    public function name(): string
    {
        return 'optimize';
    }

    public function description(): string
    {
        return 'the same pattern shorter, and what changed';
    }

    public function options(): array
    {
        return [];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        $optimization = Optimizer::default()->optimize($regex);
        $console->write((string) $optimization->optimized);

        foreach ($optimization->changes as $change) {
            $console->write('- ' . $change);
        }

        return 0;
    }
}
