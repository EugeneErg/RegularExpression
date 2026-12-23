<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Cli\Command;
use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\Relation;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function count;
use function json_encode;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * regex compare: whether two patterns match the same.
 *
 * @internal
 */
final class Compare implements Command
{
    public function name(): string
    {
        return 'compare';
    }

    public function description(): string
    {
        return 'whether two patterns match the same, proven, or the shortest string that tells them apart; --no-groups compares the whole match only';
    }

    public function options(): array
    {
        return ['no-groups'];
    }

    public function run(array $arguments, Options $options, Console $console): int
    {
        $groups = !$options->has('no-groups');

        if (count($arguments) !== 2) {
            $console->error('regex compare: give two patterns with their delimiters.');

            return 2;
        }

        try {
            [$first, $second] = [RegularExpression::fromPattern($arguments[0]), RegularExpression::fromPattern($arguments[1])];
        } catch (RegularExpressionException $exception) {
            $console->error($exception->getMessage());

            return 2;
        }

        $comparer = new Comparer();
        $same = $comparer->same($first, $second, $groups);

        if ($same->holds === true) {
            $console->write('the same for every string');

            return 0;
        }

        if ($same->holds === null) {
            $console->write('unknown: ' . $same->reason);

            return 2;
        }

        $console->write(sprintf(
            'not the same: %s%s',
            json_encode($same->subject, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),
            $same->offset === 0 ? '' : ' from offset ' . $same->offset,
        ));
        $relation = Relation::of($comparer, $first, $second);

        if ($relation !== null) {
            $console->write($relation);
        }

        return 1;
    }
}
