<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Mcp;

use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\RegularExpression;

use function array_is_list;
use function count;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;

/**
 * The arguments of a call, checked as they are read.
 *
 * @internal
 */
final readonly class Arguments
{
    /**
     * @param array<mixed> $values
     */
    public function __construct(private array $values)
    {
    }

    /**
     * @throws InvalidArguments
     */
    public function string(string $name, string|null $default = null): string
    {
        $value = $this->values[$name] ?? $default;

        return is_string($value) ? $value : throw new InvalidArguments(sprintf('%s: a string is needed', $name));
    }

    /**
     * @throws InvalidArguments
     * @throws InvalidPatternException
     */
    public function pattern(string $name): RegularExpression
    {
        return RegularExpression::fromPattern($this->string($name));
    }

    /**
     * @throws InvalidArguments
     */
    public function boolean(string $name, bool $default): bool
    {
        $value = $this->values[$name] ?? $default;

        return is_bool($value) ? $value : throw new InvalidArguments(sprintf('%s: true or false is needed', $name));
    }

    /**
     * @return int<0, max>|null
     *
     * @throws InvalidArguments
     */
    public function integer(string $name, int $most): int|null
    {
        $value = $this->values[$name] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_int($value) || $value < 0 || $value > $most) {
            throw new InvalidArguments(sprintf('%s: a whole number from 0 to %d is needed', $name, $most));
        }

        return $value;
    }

    /**
     * @return list<string>
     *
     * @throws InvalidArguments
     */
    public function strings(string $name, int $most): array
    {
        $value = $this->values[$name] ?? null;

        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > $most) {
            throw new InvalidArguments(sprintf('%s: a list of 1 to %d strings is needed', $name, $most));
        }

        $strings = [];

        foreach ($value as $string) {
            $strings[] = is_string($string) ? $string : throw new InvalidArguments(sprintf('%s: only strings are taken', $name));
        }

        return $strings;
    }
}
