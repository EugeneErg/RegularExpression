<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\RegularExpression;
use InvalidArgumentException;

use function json_encode;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * regex lint: what the linter finds in a pattern.
 *
 * @internal
 */
final class Lint implements PatternCommand
{
    public function name(): string
    {
        return 'lint';
    }

    public function description(): string
    {
        return 'errors, likely mistakes and, with --all, notes; --without=code,code leaves codes out, --php=">=8.1" judges for these versions, --php alone for those of composer.json';
    }

    public function options(): array
    {
        return ['all', 'json', 'without', 'seconds', 'php'];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        $findings = [];
        $failed = false;

        try {
            $php = $options->php();
            $linter = Linter::default()->without(...$options->list('without'));
            $linter = $php === null ? $linter : $linter->forPhp(PhpRange::of($php));
        } catch (InvalidArgumentException $exception) {
            $console->error('regex lint: ' . $exception->getMessage());

            return 2;
        }

        foreach ($linter->lint($regex, $options->seconds(1.0)) as $finding) {
            if ($finding->severity !== Finding::INFO || $options->has('all')) {
                $findings[] = $finding;
                $failed = $failed || $finding->severity !== Finding::INFO;
            }
        }

        if ($options->has('json')) {
            $console->write(json_encode($findings, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

            return $failed ? 1 : 0;
        }

        foreach ($findings as $finding) {
            $fix = match ($finding->fix) {
                null => '',
                '' => ' — leave it out',
                default => ' — write ' . $finding->fix,
            };
            $console->write(sprintf('%s %s at %s: %s%s', $finding->severity, $finding->rule, $finding->part, $finding->message, $fix));
        }

        if ($findings === []) {
            $console->write('nothing found');
        }

        return $failed ? 1 : 0;
    }
}
