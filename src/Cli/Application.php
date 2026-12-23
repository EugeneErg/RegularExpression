<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Cli\Lsp\Server;
use EugeneErg\RegularExpression\Diagram\Diagram;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;
use InvalidArgumentException;
use PhpParser\Error;
use PhpParser\ParserFactory;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_shift;
use function class_exists;
use function count;
use function file_exists;
use function file_get_contents;
use function fwrite;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function json_encode;
use function max;
use function preg_match;
use function preg_split;
use function rtrim;
use function sprintf;
use function stream_get_contents;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use const PREG_SPLIT_NO_EMPTY;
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
    private const COMMANDS = [
        'lint' => 'errors, likely mistakes and, with --all, notes; --without=code,code leaves codes out, --php=">=8.1" judges for these versions, --php alone for those of composer.json',
        'explain' => 'the pattern in plain English',
        'diagram' => 'the pattern as a railroad diagram, SVG: regex diagram \'/a|b/\' > pattern.svg',
        'optimize' => 'the same pattern shorter, and what changed',
        'format' => 'the same pattern laid out over lines, with the x modifier; --comments says each line in words, --width=60',
        'compare' => 'whether two patterns match the same, proven, or the shortest string that tells them apart; --no-groups compares the whole match only',
        'generate' => 'strings it matches; --count=5 --min=3 --max=10, --not for near misses, --containing for search patterns, --seed=1',
        'redos' => 'inputs PCRE gives up on; --seconds=5',
        'pcre' => 'the PCRE2 release each piece of syntax needs',
        'transpile' => 'the pattern for another language: --to=javascript, python, go or rust; --code for the expression that compiles it',
        'lsp' => 'a language server for editors: findings as you write, a pattern in words, fixes',
        'mcp' => 'a server for coding agents (Model Context Protocol): check, run, compare, explain and write patterns',
        'scan' => 'the patterns in PHP files and directories, checked by lint and redos; --all, --format=text, json, github, sarif, gitlab, checkstyle or junit, --baseline=file to report only what is not in it, --write-baseline=file, --no-redos, --without=code,code, --seconds=1, --php=">=8.1", --call="App\\Str::matches#1" for a call of your own given a pattern, --unread for those known only at run time',
    ];

    /**
     * @var resource
     */
    private $output;

    /**
     * @var resource
     */
    private $errors;

    /**
     * @var resource
     */
    private $input;

    /**
     * @param resource $output
     * @param resource $errors
     * @param resource $input
     */
    public function __construct($output, $errors, $input = STDIN)
    {
        $this->output = $output;
        $this->errors = $errors;
        $this->input = $input;
    }

    /**
     * The codes --without=code,code leaves out.
     *
     * @param array<string, string|true> $options
     *
     * @return list<string>
     */
    private static function without(array $options): array
    {
        $codes = $options['without'] ?? '';

        $split = is_string($codes) ? preg_split('{[\\s,]+}', $codes, -1, PREG_SPLIT_NO_EMPTY) : false;

        return $split === false ? [] : $split;
    }

    /**
     * The versions --php=">=8.1" names; --php alone: those composer.json here requires.
     *
     * @param array<string, string|true> $options
     *
     * @throws InvalidArgumentException composer.json does not say
     */
    private static function php(array $options): string|null
    {
        $php = $options['php'] ?? null;

        if ($php !== true) {
            return $php;
        }

        $composer = is_file('composer.json') ? json_decode((string) file_get_contents('composer.json'), true) : null;
        $php = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require']['php'] ?? null : null;

        return is_string($php) ? $php : throw new InvalidArgumentException('composer.json here does not require a version of PHP: write it, as --php=">=8.1".');
    }

    /**
     * --name=value and --flag apart from the patterns; a pattern may start with -, so only known options are options.
     *
     * @param list<string> $arguments
     *
     * @return array{array<string, string|true>, list<string>}
     */
    private static function split(array $arguments): array
    {
        $options = [];
        $patterns = [];

        foreach ($arguments as $argument) {
            if (preg_match('{^--(all|json|github|no-redos|no-groups|without|not|containing|count|min|max|seed|seconds|to|code|php|call|unread|format|comments|width|baseline|write-baseline)(?:=(.*))?$}s', $argument, $match) === 1) {
                $options[$match[1]] = $match[2] ?? true;
            } elseif ($argument === '--') {
                continue;
            } else {
                $patterns[] = $argument;
            }
        }

        return [$options, $patterns];
    }

    /**
     * @param array<string, string|true> $options
     */
    private static function number(array $options, string $name): int|null
    {
        $value = $options[$name] ?? null;

        return is_string($value) && is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param array<string, string|true> $options
     *
     * @return int<0, max>|null
     */
    private static function length(array $options, string $name): int|null
    {
        $value = self::number($options, $name);

        return $value === null ? null : max(0, $value);
    }

    /**
     * --format=sarif; --json and --github are short for two of them.
     *
     * @param array<string, string|true> $options
     *
     * @throws InvalidArgumentException there is no such format
     */
    private static function format(array $options): ReportFormat
    {
        $format = $options['format'] ?? (isset($options['json']) ? 'json' : (isset($options['github']) ? 'github' : 'text'));

        return ReportFormat::tryFrom((string) $format)
            ?? throw new InvalidArgumentException('the formats are ' . implode(', ', array_column(ReportFormat::cases(), 'value')) . '.');
    }

    /**
     * @param list<string> $arguments without the program's name
     */
    public function run(array $arguments): int
    {
        $command = array_shift($arguments);

        if ($command === null || in_array($command, ['help', '--help', '-h'], true) || !isset(self::COMMANDS[$command])) {
            $this->help($command);

            return $command === null || in_array($command, ['help', '--help', '-h'], true) ? 0 : 2;
        }

        [$options, $patterns] = self::split($arguments);

        if ($command === 'scan') {
            return $this->scan($patterns, $options);
        }

        if ($command === 'lsp') {
            return $this->lsp();
        }

        if ($command === 'mcp') {
            // a warning written to the output would break the protocol
            ini_set('display_errors', 'stderr');

            return (new Mcp\Server($this->input, $this->output))->run();
        }

        if ($command === 'compare') {
            return $this->compare($patterns, !isset($options['no-groups']));
        }

        if (count($patterns) !== 1) {
            fwrite($this->errors, sprintf('regex %s: give one pattern with its delimiters, such as \'/^\\d+$/\', or - to read it from the input.%s', $command, PHP_EOL));

            return 2;
        }

        $source = $patterns[0] === '-' ? rtrim((string) stream_get_contents($this->input), "\r\n") : $patterns[0];

        try {
            $regex = RegularExpression::fromPattern($source);

            return match ($command) {
                'lint' => $this->lint($regex, $options),
                'explain' => $this->write((new Explainer())->explain($regex)),
                'diagram' => $this->write(rtrim((new Diagram())->svg($regex))),
                'optimize' => $this->optimize($regex),
                'format' => $this->write((string) (new Formatter(max(10, self::number($options, 'width') ?? 60), isset($options['comments'])))->format($regex)),
                'generate' => $this->generate($regex, $options),
                'redos' => $this->redos($regex, $options),
                'transpile' => $this->transpile($regex, $options),
                default => $this->pcre($regex),
            };
        } catch (RegularExpressionException $exception) {
            fwrite($this->errors, $exception->getMessage() . PHP_EOL);

            return 2;
        }
    }

    /**
     * @param array<string, string|true> $options
     */
    private function lint(RegularExpression $regex, array $options): int
    {
        $findings = [];
        $failed = false;

        try {
            $php = self::php($options);
            $linter = Linter::default()->without(...self::without($options));
            $linter = $php === null ? $linter : $linter->forPhp(PhpRange::of($php));
        } catch (InvalidArgumentException $exception) {
            fwrite($this->errors, 'regex lint: ' . $exception->getMessage() . PHP_EOL);

            return 2;
        }

        foreach ($linter->lint($regex, (float) ($options['seconds'] ?? 1.0)) as $finding) {
            if ($finding->severity !== Finding::INFO || isset($options['all'])) {
                $findings[] = $finding;
                $failed = $failed || $finding->severity !== Finding::INFO;
            }
        }

        if (isset($options['json'])) {
            $this->write(json_encode($findings, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

            return $failed ? 1 : 0;
        }

        foreach ($findings as $finding) {
            $fix = match ($finding->fix) {
                null => '',
                '' => ' — leave it out',
                default => ' — write ' . $finding->fix,
            };
            $this->write(sprintf('%s %s at %s: %s%s', $finding->severity, $finding->rule, $finding->part, $finding->message, $fix));
        }

        if ($findings === []) {
            $this->write('nothing found');
        }

        return $failed ? 1 : 0;
    }

    private function lsp(): int
    {
        if (!class_exists(ParserFactory::class)) {
            fwrite($this->errors, 'regex lsp reads PHP with nikic/php-parser 5: composer require --dev nikic/php-parser' . PHP_EOL);

            return 2;
        }

        // a warning written to the output would break the protocol
        ini_set('display_errors', 'stderr');

        return (new Server($this->input, $this->output))->run();
    }

    /**
     * @param list<string> $paths
     * @param array<string, string|true> $options
     */
    private function scan(array $paths, array $options): int
    {
        if (!class_exists(ParserFactory::class)) {
            fwrite($this->errors, 'regex scan reads PHP with nikic/php-parser 5: composer require --dev nikic/php-parser' . PHP_EOL);

            return 2;
        }

        if ($paths === []) {
            fwrite($this->errors, 'regex scan: give the files or directories to read, such as src.' . PHP_EOL);

            return 2;
        }

        foreach ($paths as $path) {
            if (!file_exists($path)) {
                fwrite($this->errors, sprintf('regex scan: %s does not exist.%s', $path, PHP_EOL));

                return 2;
            }
        }

        try {
            $format = self::format($options);
            $baseline = is_string($options['baseline'] ?? null) ? Baseline::read($options['baseline']) : null;
            $php = self::php($options);

            $scanner = new Scanner(new Checks(
                simplifications: isset($options['all']),
                reDoS: !isset($options['no-redos']),
                reDoSSeconds: (float) ($options['seconds'] ?? 1.0),
                without: self::without($options),
                php: $php,
                calls: is_string($options['call'] ?? null) ? explode(',', $options['call']) : [],
            ));
        } catch (InvalidArgumentException $exception) {
            fwrite($this->errors, 'regex scan: ' . $exception->getMessage() . PHP_EOL);

            return 2;
        }

        $reports = [];
        $unread = false;
        $dynamic = 0;
        $files = Scanner::files($paths);

        foreach ($files as $file) {
            $scanner->learn((string) file_get_contents($file));
        }

        foreach ($files as $file) {
            try {
                foreach ($scanner->scan((string) file_get_contents($file)) as [$line, $message, $kind, $severity]) {
                    if ($kind === 'unread' && !isset($options['unread'])) {
                        ++$dynamic;

                        continue;
                    }

                    $reports[] = new Report($file, $line, $kind, $message, $severity);
                }
            } catch (Error $error) {
                fwrite($this->errors, sprintf('%s: not read: %s%s', $file, $error->getMessage(), PHP_EOL));
                $unread = true;
            }
        }

        if (is_string($options['write-baseline'] ?? null)) {
            if (!Baseline::write($options['write-baseline'], $reports)) {
                fwrite($this->errors, sprintf('regex scan: %s cannot be written.%s', $options['write-baseline'], PHP_EOL));

                return 2;
            }

            $this->write(sprintf('%d findings kept in %s', count($reports), $options['write-baseline']));

            return $unread ? 2 : 0;
        }

        if ($baseline !== null) {
            $reports = array_values(array_filter($reports, static fn (Report $report): bool => !$baseline->knows($report)));
        }

        foreach ($format->write($reports, $dynamic) as $line) {
            $this->write($line);
        }

        return match (true) {
            $unread => 2,
            array_filter($reports, static fn (Report $report): bool => $report->fails()) !== [] => 1,
            default => 0,
        };
    }

    /**
     * @param list<string> $patterns
     */
    private function compare(array $patterns, bool $groups): int
    {
        if (count($patterns) !== 2) {
            fwrite($this->errors, 'regex compare: give two patterns with their delimiters.' . PHP_EOL);

            return 2;
        }

        try {
            [$first, $second] = [RegularExpression::fromPattern($patterns[0]), RegularExpression::fromPattern($patterns[1])];
        } catch (RegularExpressionException $exception) {
            fwrite($this->errors, $exception->getMessage() . PHP_EOL);

            return 2;
        }

        $comparer = new Comparer();
        $same = $comparer->same($first, $second, $groups);

        if ($same->holds === true) {
            $this->write('the same for every string');

            return 0;
        }

        if ($same->holds === null) {
            $this->write('unknown: ' . $same->reason);

            return 2;
        }

        $this->write(sprintf(
            'not the same: %s%s',
            json_encode($same->subject, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),
            $same->offset === 0 ? '' : ' from offset ' . $same->offset,
        ));
        $relation = Relation::of($comparer, $first, $second);

        if ($relation !== null) {
            $this->write($relation);
        }

        return 1;
    }

    private function optimize(RegularExpression $regex): int
    {
        $optimization = Optimizer::default()->optimize($regex);
        $this->write((string) $optimization->optimized);

        foreach ($optimization->changes as $change) {
            $this->write('- ' . $change);
        }

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function generate(RegularExpression $regex, array $options): int
    {
        $count = self::number($options, 'count') ?? 1;
        $min = self::length($options, 'min');
        $max = self::length($options, 'max');
        $seed = self::number($options, 'seed');
        $generator = new StringGenerator(randomizer: $seed === null ? null : new Randomizer(new Mt19937($seed)));

        for ($i = 0; $i < $count; ++$i) {
            try {
                $this->write(match (true) {
                    isset($options['not']) => $generator->generateNonMatching($regex, $min, $max),
                    isset($options['containing']) => $generator->generateContaining($regex, $min, $max),
                    default => $generator->generate($regex, $min, $max),
                });
            } catch (RegularExpressionException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                fwrite($this->errors, $exception->getMessage() . PHP_EOL);

                return 1;
            }
        }

        return 0;
    }

    /**
     * @param array<string, string|true> $options
     */
    private function redos(RegularExpression $regex, array $options): int
    {
        $found = (new Detector())->find($regex, (float) ($options['seconds'] ?? 5.0));

        foreach ($found as $vulnerability) {
            $this->write(sprintf('%s ReDoS at %s: %s', $vulnerability->kind, $vulnerability->part, $vulnerability->reason));
            $this->write(sprintf('  %s bytes are enough%s', number_format($vulnerability->shortest), $vulnerability->jit ? '' : ', without the JIT of PCRE; with it longer texts pass'));
            $this->write('  PCRE gives up on: ' . json_encode($vulnerability->attack, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $this->write('  avoided with: ' . $vulnerability->fix);
        }

        if ($found === []) {
            $this->write('none found');
        }

        return $found === [] ? 0 : 1;
    }

    private function pcre(RegularExpression $regex): int
    {
        foreach ((new Requirements())->of($regex) as $syntax => $version) {
            $this->write(sprintf('%s: PCRE2 %s', $syntax, $version));
        }

        $this->write('needs PCRE2 ' . (new Requirements())->minimum($regex));

        return 0;
    }

    private function help(string|null $command): void
    {
        $lines = [];

        if ($command !== null && !in_array($command, ['help', '--help', '-h'], true)) {
            $lines[] = sprintf('Unknown command "%s".', $command);
            $lines[] = '';
        }

        $lines[] = 'Usage: regex <command> \'/pattern/modifiers\' [options]';
        $lines[] = '';

        foreach (self::COMMANDS as $name => $description) {
            $lines[] = sprintf('  %-10s %s', $name, $description);
        }

        $lines[] = '';
        $lines[] = 'lint: --all for notes too, --json; - as the pattern reads it from the input.';
        $lines[] = 'scan: regex scan <files or directories> [--all] [--format=sarif] [--baseline=file] [--no-redos] [--seconds=1]; needs nikic/php-parser.';
        fwrite($lines[0] === 'Usage: regex <command> \'/pattern/modifiers\' [options]' ? $this->output : $this->errors, implode(PHP_EOL, $lines) . PHP_EOL);
    }

    /**
     * @param array<string, string|true> $options
     */
    private function transpile(RegularExpression $regex, array $options): int
    {
        $dialect = Dialect::tryFrom((string) ($options['to'] ?? ''));

        if ($dialect === null) {
            fwrite($this->errors, 'regex transpile: say the language with --to=' . implode(', ', array_column(Dialect::cases(), 'value')) . '.' . PHP_EOL);

            return 2;
        }

        try {
            $transpilation = (new Transpiler())->transpile($regex, $dialect);
        } catch (UntranslatableException $exception) {
            fwrite($this->errors, $exception->getMessage() . PHP_EOL);

            return 1;
        }

        foreach ($transpilation->notes as $note) {
            fwrite($this->errors, $note . PHP_EOL);
        }

        return $this->write(isset($options['code']) ? $transpilation->code : $transpilation->pattern);
    }

    private function write(string $line): int
    {
        fwrite($this->output, $line . PHP_EOL);

        return 0;
    }
}
