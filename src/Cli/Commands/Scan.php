<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Baseline;
use EugeneErg\RegularExpression\Cli\Command;
use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\Report;
use EugeneErg\RegularExpression\Cli\Scanner;
use EugeneErg\RegularExpression\Integration\Checks;
use InvalidArgumentException;
use PhpParser\Error;
use PhpParser\ParserFactory;

use function class_exists;
use function count;
use function explode;
use function file_exists;
use function file_get_contents;
use function sprintf;

/**
 * regex scan: the patterns of a codebase.
 *
 * @internal
 */
final class Scan implements Command
{
    /**
     * Why the scan cannot start, or null.
     *
     * @param list<string> $paths
     */
    private static function refusal(array $paths): string|null
    {
        if (!class_exists(ParserFactory::class)) {
            return 'regex scan reads PHP with nikic/php-parser 5: composer require --dev nikic/php-parser';
        }

        if ($paths === []) {
            return 'regex scan: give the files or directories to read, such as src.';
        }

        foreach ($paths as $path) {
            if (!file_exists($path)) {
                return sprintf('regex scan: %s does not exist.', $path);
            }
        }

        return null;
    }

    /**
     * @throws InvalidArgumentException an option says nothing the checks know
     */
    private static function scanner(Options $options): Scanner
    {
        $calls = $options->text('call');

        return new Scanner(new Checks(
            simplifications: $options->has('all'),
            reDoS: !$options->has('no-redos'),
            reDoSSeconds: $options->seconds(1.0),
            without: $options->list('without'),
            php: $options->php(),
            calls: $calls === null ? [] : explode(',', $calls),
        ));
    }

    public function name(): string
    {
        return 'scan';
    }

    public function description(): string
    {
        return 'the patterns in PHP files and directories, checked by lint and redos; --all, --format=text, json, github, sarif, gitlab, checkstyle or junit, --baseline=file to report only what is not in it, --write-baseline=file, --exclude=tests,src/Legacy for what is not scanned, --no-redos, --without=code,code, --seconds=1, --php=">=8.1", --call="App\\Str::matches#1" for a call of your own given a pattern, --unread for those known only at run time';
    }

    public function options(): array
    {
        return ['all', 'json', 'github', 'format', 'baseline', 'write-baseline', 'no-redos', 'without', 'seconds', 'php', 'call', 'unread', 'exclude'];
    }

    public function run(array $arguments, Options $options, Console $console): int
    {
        $refusal = self::refusal($arguments);

        if ($refusal !== null) {
            $console->error($refusal);

            return 2;
        }

        try {
            $format = $options->format();
            $path = $options->text('baseline');
            $baseline = $path === null ? null : Baseline::read($path);
            $scanner = self::scanner($options);
        } catch (InvalidArgumentException $exception) {
            $console->error('regex scan: ' . $exception->getMessage());

            return 2;
        }

        // the constants of the files left out are read all the same: others may keep their patterns there
        $files = Scanner::files($arguments);

        foreach ($files as $file) {
            $scanner->learn((string) file_get_contents($file));
        }

        [$reports, $dynamic, $unread] = $this->reports($scanner, Scanner::without($files, $options->list('exclude')), $options->has('unread'), $console);
        $path = $options->text('write-baseline');

        if ($path !== null) {
            return $this->keep($path, $reports, $console) && !$unread ? 0 : 2;
        }

        if ($baseline !== null) {
            $reports = array_values(array_filter($reports, static fn (Report $report): bool => !$baseline->knows($report)));
        }

        foreach ($format->write($reports, $dynamic) as $line) {
            $console->write($line);
        }

        return match (true) {
            $unread => 2,
            array_filter($reports, static fn (Report $report): bool => $report->fails()) !== [] => 1,
            default => 0,
        };
    }

    /**
     * What is found in the files, how many patterns are known only at run time, and whether a file could
     * not be read.
     *
     * @param list<string> $files
     * @param bool $all the patterns known only at run time are reported too
     *
     * @return array{list<Report>, int, bool}
     */
    private function reports(Scanner $scanner, array $files, bool $all, Console $console): array
    {
        $reports = [];
        $dynamic = 0;
        $unread = false;

        foreach ($files as $file) {
            try {
                foreach ($scanner->scan((string) file_get_contents($file)) as [$line, $message, $kind, $severity]) {
                    if ($kind === 'unread' && !$all) {
                        ++$dynamic;

                        continue;
                    }

                    $reports[] = new Report($file, $line, $kind, $message, $severity);
                }
            } catch (Error $error) {
                $console->error(sprintf('%s: not read: %s', $file, $error->getMessage()));
                $unread = true;
            }
        }

        return [$reports, $dynamic, $unread];
    }

    /**
     * @param list<Report> $reports
     */
    private function keep(string $path, array $reports, Console $console): bool
    {
        if (!Baseline::write($path, $reports)) {
            $console->error(sprintf('regex scan: %s cannot be written.', $path));

            return false;
        }

        $console->write(sprintf('%d findings kept in %s', count($reports), $path));

        return true;
    }
}
