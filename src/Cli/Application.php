<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Cli\Commands\Compare;
use EugeneErg\RegularExpression\Cli\Commands\ContextServer;
use EugeneErg\RegularExpression\Cli\Commands\Diagram;
use EugeneErg\RegularExpression\Cli\Commands\Explain;
use EugeneErg\RegularExpression\Cli\Commands\Format;
use EugeneErg\RegularExpression\Cli\Commands\Generate;
use EugeneErg\RegularExpression\Cli\Commands\LanguageServer;
use EugeneErg\RegularExpression\Cli\Commands\Lint;
use EugeneErg\RegularExpression\Cli\Commands\Optimize;
use EugeneErg\RegularExpression\Cli\Commands\Pcre;
use EugeneErg\RegularExpression\Cli\Commands\ReDoS;
use EugeneErg\RegularExpression\Cli\Commands\Scan;
use EugeneErg\RegularExpression\Cli\Commands\Transpile;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function array_shift;
use function count;
use function implode;
use function in_array;
use function rtrim;
use function sprintf;

use const PHP_EOL;
use const STDIN;

/**
 * vendor/bin/regex: the library from the command line, for one pattern at a time, or for the
 * patterns of a codebase with scan.
 *
 *     vendor/bin/regex lint '/^[A-z]+$/'
 *     vendor/bin/regex scan src --github
 *
 * Exit codes: 0 when all is well, 1 when lint or scan finds an error or a likely mistake or redos finds
 * a vulnerability or compare finds a difference, 2 for a pattern PCRE does not compile, a file the parser
 * cannot read, a comparison that cannot be decided or a wrong command.
 */
final class Application
{
    private const HELP = ['help', '--help', '-h'];

    private const USAGE = 'Usage: regex <command> \'/pattern/modifiers\' [options]';

    private readonly Console $console;

    /**
     * @var array<string, Command|PatternCommand> by name, in the order of the help
     */
    private readonly array $commands;

    /**
     * @param resource $output
     * @param resource $errors
     * @param resource $input
     */
    public function __construct($output, $errors, $input = STDIN)
    {
        $this->console = new Console($input, $output, $errors);
        $commands = [];

        foreach (self::commands() as $command) {
            $commands[$command->name()] = $command;
        }

        $this->commands = $commands;
    }

    /**
     * @return list<Command|PatternCommand>
     */
    private static function commands(): array
    {
        return [
            new Lint(),
            new Explain(),
            new Diagram(),
            new Optimize(),
            new Format(),
            new Compare(),
            new Generate(),
            new ReDoS(),
            new Pcre(),
            new Transpile(),
            new LanguageServer(),
            new ContextServer(),
            new Scan(),
        ];
    }

    /**
     * @param list<string> $arguments without the program's name
     */
    public function run(array $arguments): int
    {
        $name = array_shift($arguments);

        if ($name === null || in_array($name, self::HELP, true)) {
            return $this->console->write($this->help());
        }

        $command = $this->commands[$name] ?? null;

        if ($command === null) {
            $this->console->error(sprintf('Unknown command "%s".', $name) . PHP_EOL . PHP_EOL . $this->help());

            return 2;
        }

        [$options, $rest] = Options::read($arguments, array_merge(...array_map(
            static fn (Command|PatternCommand $command): array => $command->options(),
            array_values($this->commands),
        )));

        return $command instanceof Command ? $command->run($rest, $options, $this->console) : $this->onPattern($command, $rest, $options);
    }

    /**
     * @param list<string> $patterns
     */
    private function onPattern(PatternCommand $command, array $patterns, Options $options): int
    {
        if (count($patterns) !== 1) {
            $this->console->error(sprintf(
                'regex %s: give one pattern with its delimiters, such as \'/^\\d+$/\', or - to read it from the input.',
                $command->name(),
            ));

            return 2;
        }

        $source = $patterns[0] === '-' ? rtrim($this->console->read(), "\r\n") : $patterns[0];

        try {
            return $command->run(RegularExpression::fromPattern($source), $options, $this->console);
        } catch (RegularExpressionException $exception) {
            $this->console->error($exception->getMessage());

            return 2;
        }
    }

    private function help(): string
    {
        $lines = [self::USAGE, ''];

        foreach ($this->commands as $name => $command) {
            $lines[] = sprintf('  %-10s %s', $name, $command->description());
        }

        return implode(PHP_EOL, [
            ...$lines,
            '',
            'lint: --all for notes too, --json; - as the pattern reads it from the input.',
            'scan: regex scan <files or directories> [--all] [--format=sarif] [--baseline=file] [--no-redos] [--seconds=1]; needs nikic/php-parser.',
        ]);
    }
}
