<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\RegularExpression;

use function max;

/**
 * regex format: a pattern over lines.
 *
 * @internal
 */
final class Format implements PatternCommand
{
    public function name(): string
    {
        return 'format';
    }

    public function description(): string
    {
        return 'the same pattern laid out over lines, with the x modifier; --comments says each line in words, --width=60';
    }

    public function options(): array
    {
        return ['comments', 'width'];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        return $console->write((string) (new Formatter(max(10, $options->number('width') ?? 60), $options->has('comments')))->format($regex));
    }
}
