<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;

use function count;
use function in_array;
use function is_int;
use function sprintf;
use function strlen;

use const PREG_SET_ORDER;
use const PREG_UNMATCHED_AS_NULL;

/**
 * The patterns of preg_*() calls written as constant strings, and the replacements put in for them.
 *
 * @internal
 */
final class PregCalls
{
    private const FUNCTIONS = ['preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'preg_grep', 'preg_filter'];

    /**
     * those that take an array of patterns too.
     */
    private const SEVERAL = ['preg_replace', 'preg_replace_callback', 'preg_filter'];

    /**
     * @return list<string>
     */
    public static function patterns(FuncCall $call, Values $values): array
    {
        $name = self::name($call);
        $pattern = $name === null ? null : self::argument($call->getArgs(), 0, 'pattern');

        if ($pattern === null) {
            return [];
        }

        if ($name === 'preg_replace_callback_array') {
            // the values are callbacks: only the keys are strings
            $keys = $pattern instanceof Array_ ? array_map(static fn (ArrayItem $item): array => $item->key === null ? [] : $values->strings($item->key), $pattern->items) : [];

            return array_merge(...$keys);
        }

        $strings = $values->strings($pattern);

        return $strings !== [] || !in_array($name, self::SEVERAL, true) ? $strings : array_values($values->arrays($pattern)[0] ?? []);
    }

    /**
     * What is wrong with the references in the replacements of preg_replace() and preg_filter(): a
     * group the pattern does not have is replaced by nothing, ${name} is put in as it is written.
     *
     * @return list<string>
     */
    public static function replacements(FuncCall $call, Values $values): array
    {
        if (!in_array(self::name($call), ['preg_replace', 'preg_filter'], true)) {
            return [];
        }

        $pattern = self::argument($call->getArgs(), 0, 'pattern');
        $replacement = self::argument($call->getArgs(), 1, 'replacement');

        if ($pattern === null || $replacement === null) {
            return [];
        }

        $patterns = $values->strings($pattern);
        $replacements = $values->strings($replacement);

        if ($patterns === [] && $replacements === []) {
            // each pattern has the replacement at its place
            $patterns = array_values($values->arrays($pattern)[0] ?? []);
            $replacements = array_values($values->arrays($replacement)[0] ?? []);
        } elseif (count($patterns) !== 1 || count($replacements) !== 1) {
            return [];
        }

        $found = [];

        foreach ($patterns as $index => $source) {
            $found = [...$found, ...self::references($source, $replacements[$index] ?? '')];
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function references(string $source, string $replacement): array
    {
        $groups = Groups::known($source);

        if ($groups === null) {
            return [];
        }

        $found = [];
        // as PHP reads it: \1, $1 and ${1}, of one or two digits; not after a backslash
        preg_match_all('{\\\\\\\\|\\\\\\$|(?:\\\\|\\$)([0-9]{1,2}+)|\\$\\{([0-9]{1,2}+)\\}|\\$\\{([A-Za-z_]\\w*+)\\}}', $replacement, $references, PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);

        foreach ($references as $reference) {
            $number = $reference[1] ?? $reference[2];
            $name = $reference[3];

            if ($name !== null && isset($groups[$name])) {
                $place = array_search($name, $groups, true);
                $found[] = sprintf(
                    '%s in the replacement for %s is put in as it is written: a replacement takes groups by number only%s.',
                    $reference[0],
                    $source,
                    is_int($place) ? ', write ${' . $place . '}' : '',
                );
            } elseif ($number !== null && !isset($groups[(int) $number])) {
                $short = $reference[1] !== null && strlen($number) === 2 && isset($groups[(int) $number[0]]);
                $found[] = sprintf(
                    '%s in the replacement for %s is a group the pattern does not have: it is replaced by nothing%s.',
                    $reference[0],
                    $source,
                    $short ? sprintf('. For group %1$s and the digit %2$s write ${%1$s}%2$s', $number[0], $number[1]) : '',
                );
            }
        }

        return $found;
    }

    /**
     * The name of the function when it is a preg_*() call with its arguments given.
     */
    private static function name(FuncCall $call): string|null
    {
        // preg_match(...): a callable made of the function, with no pattern yet
        $function = $call->name;

        if (!$function instanceof Name || $call->isFirstClassCallable()) {
            return null;
        }

        $name = strtolower($function->getLast());

        return in_array($name, [...self::FUNCTIONS, 'preg_replace_callback_array'], true) ? $name : null;
    }

    /**
     * @param array<Arg> $args
     */
    private static function argument(array $args, int $position, string $name): Expr|null
    {
        foreach ($args as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }
}
