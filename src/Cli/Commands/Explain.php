<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\RegularExpression;

/**
 * regex explain: a pattern in words.
 *
 * @internal
 */
final class Explain implements PatternCommand
{
    public function name(): string
    {
        return 'explain';
    }

    public function description(): string
    {
        return 'the pattern in plain English';
    }

    public function options(): array
    {
        return [];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        return $console->write((new Explainer())->explain($regex));
    }
}
