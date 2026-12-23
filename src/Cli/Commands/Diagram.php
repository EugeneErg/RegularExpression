<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Diagram\Diagram as Railroad;
use EugeneErg\RegularExpression\RegularExpression;

use function rtrim;

/**
 * regex diagram: a pattern as SVG.
 *
 * @internal
 */
final class Diagram implements PatternCommand
{
    public function name(): string
    {
        return 'diagram';
    }

    public function description(): string
    {
        return 'the pattern as a railroad diagram, SVG: regex diagram \'/a|b/\' > pattern.svg';
    }

    public function options(): array
    {
        return [];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        return $console->write(rtrim((new Railroad())->svg($regex)));
    }
}
