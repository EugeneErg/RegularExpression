<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use InvalidArgumentException;

use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_numeric;
use function is_string;
use function json_decode;
use function max;
use function preg_match;
use function preg_split;

use const PREG_SPLIT_NO_EMPTY;

/**
 * The options given to a command: --name=value and --flag.
 *
 * @internal
 */
final readonly class Options
{
    /**
     * @param array<string, string|true> $values true for a flag
     */
    private function __construct(private array $values)
    {
    }

    /**
     * The options apart from the other arguments; a pattern may start with -, so only known options are options.
     *
     * @param list<string> $arguments
     * @param list<string> $known
     *
     * @return array{self, list<string>}
     */
    public static function read(array $arguments, array $known): array
    {
        $values = [];
        $rest = [];

        foreach ($arguments as $argument) {
            if (preg_match('{^--([a-z-]+)(?:=(.*))?$}s', $argument, $match) === 1 && in_array($match[1], $known, true)) {
                $values[$match[1]] = $match[2] ?? true;
            } elseif ($argument !== '--') {
                $rest[] = $argument;
            }
        }

        return [new self($values), $rest];
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]);
    }

    /**
     * The value given, null for a flag.
     */
    public function text(string $name): string|null
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    public function number(string $name): int|null
    {
        $value = $this->text($name);

        return $value !== null && is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return int<0, max>|null
     */
    public function length(string $name): int|null
    {
        $value = $this->number($name);

        return $value === null ? null : max(0, $value);
    }

    public function seconds(float $default): float
    {
        return (float) ($this->values['seconds'] ?? $default);
    }

    /**
     * --without=code,code.
     *
     * @return list<string>
     */
    public function list(string $name): array
    {
        $split = preg_split('{[\\s,]+}', $this->text($name) ?? '', -1, PREG_SPLIT_NO_EMPTY);

        return $split === false ? [] : $split;
    }

    /**
     * The versions --php=">=8.1" names; --php alone: those composer.json here requires.
     *
     * @throws InvalidArgumentException composer.json does not say
     */
    public function php(): string|null
    {
        if (($this->values['php'] ?? null) !== true) {
            return $this->text('php');
        }

        $composer = is_file('composer.json') ? json_decode((string) file_get_contents('composer.json'), true) : null;
        $php = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require']['php'] ?? null : null;

        return is_string($php) ? $php : throw new InvalidArgumentException('composer.json here does not require a version of PHP: write it, as --php=">=8.1".');
    }

    /**
     * --format=sarif; --json and --github are short for two of them.
     *
     * @throws InvalidArgumentException there is no such format
     */
    public function format(): ReportFormat
    {
        $format = $this->values['format'] ?? ($this->has('json') ? 'json' : ($this->has('github') ? 'github' : 'text'));

        return ReportFormat::tryFrom((string) $format)
            ?? throw new InvalidArgumentException('the formats are ' . implode(', ', array_column(ReportFormat::cases(), 'value')) . '.');
    }
}
