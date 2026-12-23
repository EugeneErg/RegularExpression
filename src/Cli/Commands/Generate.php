<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/**
 * regex generate: strings a pattern matches, or just misses.
 *
 * @internal
 */
final class Generate implements PatternCommand
{
    public function name(): string
    {
        return 'generate';
    }

    public function description(): string
    {
        return 'strings it matches; --count=5 --min=3 --max=10, --not for near misses, --containing for search patterns, --seed=1';
    }

    public function options(): array
    {
        return ['count', 'min', 'max', 'not', 'containing', 'seed'];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        $count = $options->number('count') ?? 1;
        $min = $options->length('min');
        $max = $options->length('max');
        $seed = $options->number('seed');
        $generator = new StringGenerator(randomizer: $seed === null ? null : new Randomizer(new Mt19937($seed)));

        for ($i = 0; $i < $count; ++$i) {
            try {
                $console->write(match (true) {
                    $options->has('not') => $generator->generateNonMatching($regex, $min, $max),
                    $options->has('containing') => $generator->generateContaining($regex, $min, $max),
                    default => $generator->generate($regex, $min, $max),
                });
            } catch (RegularExpressionException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $console->error($exception->getMessage());

                return 1;
            }
        }

        return 0;
    }
}
