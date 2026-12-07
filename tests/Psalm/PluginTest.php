<?php

declare(strict_types=1);

namespace Tests\Psalm;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function basename;
use function escapeshellarg;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function shell_exec;
use function sprintf;
use function usort;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Psalm run with the plugin on a file of patterns, as a project would run it.
 *
 * @internal
 */
final class PluginTest extends TestCase
{
    private const ISSUES = ['InvalidRegularExpression', 'RegularExpressionReDoS', 'RegularExpressionLint', 'UnknownRegularExpressionGroup', 'Trace'];

    /**
     * @return list<array{int, string, string}>
     */
    private static function issues(string $file): array
    {
        $output = (string) shell_exec(sprintf(
            '%s %s --config=%s --no-cache --no-progress --threads=1 --show-info=true --output-format=json 2>/dev/null',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../vendor/bin/psalm'),
            escapeshellarg(__DIR__ . '/psalm.xml'),
        ));
        $issues = [];

        foreach ((array) json_decode($output === '' ? '[]' : $output, true, flags: JSON_THROW_ON_ERROR) as $issue) {
            if (!is_array($issue) || !is_string($issue['type'] ?? null) || !in_array($issue['type'], self::ISSUES, true)
                || !is_string($issue['file_name'] ?? null) || basename($issue['file_name']) !== $file
                || !is_int($issue['line_from'] ?? null) || !is_string($issue['message'] ?? null)) {
                continue;
            }

            $issues[] = [$issue['line_from'], $issue['type'], $issue['message']];
        }

        usort($issues, static fn (array $a, array $b): int => $a <=> $b);

        return $issues;
    }

    #[Test]
    public function reportsThePatternsOfTheLibraryAndOfFrameworks(): void
    {
        $this->assertSame([
            [15, 'InvalidRegularExpression', 'Invalid regular expression: Compilation failed: missing closing parenthesis at offset 1.'],
            [16, 'RegularExpressionReDoS', '/^(a+)+$/ can backtrack without end (exponential ReDoS) at (a+)+: it repeats a part that repeats itself: a run of text can be split between the two in very many ways. An input of 33 characters exhausts the backtrack limit: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!". (a+)++ avoids it, if the repeat never has to give characters back.'],
            [17, 'RegularExpressionLint', '/[A-z]+/: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.'],
            [18, 'InvalidRegularExpression', 'Invalid regular expression: Unknown modifier \'Q\'.'],
            [27, 'RegularExpressionLint', 'Laravel route where() for {code} [A-z]+: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.'],
            [28, 'InvalidRegularExpression', 'Laravel Route::pattern() for {id} (\\d+: invalid regular expression: Compilation failed: missing closing parenthesis.'],
            [30, 'InvalidRegularExpression', 'Laravel validation rule regex /^(a: Laravel splits the rules of a field at every |; if the pattern has one, write the rules as an array.'],
            [35, 'RegularExpressionLint', 'Symfony Regex constraint /^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.'],
            [38, 'RegularExpressionLint', 'Symfony route requirement for {x} a\\bb: \\b between a and b is never true: this never matches, at \\b.'],
            [39, 'InvalidRegularExpression', 'Symfony Regex constraint /^(/: invalid regular expression: Compilation failed: missing closing parenthesis at offset 2.'],
        ], self::issues('code.php'));
    }

    #[Test]
    public function typesTheGroups(): void
    {
        $this->assertSame([
            [14, 'Trace', '$regex: EugeneErg\\RegularExpression\\RegularExpression<\'/(?<user>\\\\w+)@(?<host>[\\\\w.]+)(?<tld>\\\\.com)?/\'>'],
            [17, 'Trace', '$m: EugeneErg\\RegularExpression\\MatchResult<\'/(?<user>\\\\w+)@(?<host>[\\\\w.]+)(?<tld>\\\\.com)?/\'>|null'],
            [21, 'Trace', '$user: string'],
            [24, 'Trace', '$tld: null|string'],
            [27, 'Trace', '$has: true'],
            [27, 'UnknownRegularExpressionGroup', '/(?<user>\\w+)@(?<host>[\\w.]+)(?<tld>\\.com)?/ has no group "hots"; its groups are 0, 1 "user", 2 "host", 3 "tld".'],
            [33, 'Trace', '$new: EugeneErg\\RegularExpression\\RegularExpression<\'/(a)(b)?/\'>'],
            [36, 'Trace', '$all: list<EugeneErg\\RegularExpression\\MatchResult<\'/(a)(b)?/\'>>'],
            [39, 'Trace', '$b: null|string'],
            [45, 'Trace', '$i: EugeneErg\\RegularExpression\\RegularExpression<\'/(x)/i\'>'],
        ], self::issues('types.php'));
    }
}
