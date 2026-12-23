<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\RegularExpression;

use function sprintf;

/**
 * regex pcre: the release of PCRE2 a pattern needs.
 *
 * @internal
 */
final class Pcre implements PatternCommand
{
    public function name(): string
    {
        return 'pcre';
    }

    public function description(): string
    {
        return 'the PCRE2 release each piece of syntax needs';
    }

    public function options(): array
    {
        return [];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        foreach ((new Requirements())->of($regex) as $syntax => $version) {
            $console->write(sprintf('%s: PCRE2 %s', $syntax, $version));
        }

        $console->write('needs PCRE2 ' . (new Requirements())->minimum($regex));

        return 0;
    }
}
