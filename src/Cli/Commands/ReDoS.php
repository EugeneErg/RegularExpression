<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\RegularExpression;

use function json_encode;
use function number_format;
use function sprintf;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * regex redos: inputs on which PCRE gives up.
 *
 * @internal
 */
final class ReDoS implements PatternCommand
{
    public function name(): string
    {
        return 'redos';
    }

    public function description(): string
    {
        return 'inputs PCRE gives up on; --seconds=5';
    }

    public function options(): array
    {
        return ['seconds'];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        $found = (new Detector())->find($regex, $options->seconds(5.0));

        foreach ($found as $vulnerability) {
            $console->write(sprintf('%s ReDoS at %s: %s', $vulnerability->kind, $vulnerability->part, $vulnerability->reason));
            $console->write(sprintf('  %s bytes are enough%s', number_format($vulnerability->shortest), $vulnerability->jit ? '' : ', without the JIT of PCRE; with it longer texts pass'));
            $console->write('  PCRE gives up on: ' . json_encode($vulnerability->attack, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $console->write('  avoided with: ' . $vulnerability->fix);
        }

        if ($found === []) {
            $console->write('none found');
        }

        return $found === [] ? 0 : 1;
    }
}
