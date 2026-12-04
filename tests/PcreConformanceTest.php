<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_slice;
use function count;
use function ini_get;
use function is_int;
use function is_string;
use function strlen;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PCRE_VERSION;
use const PREG_UNMATCHED_AS_NULL;

/**
 * The syntax tree against PCRE itself, on the patterns of the PCRE2 test suite (see Fixtures/README.md):
 * every pattern the installed PCRE compiles is read; its groups are PCRE's; the pattern written back
 * compiles, reads back to itself, and matches every subject as the original does, within the lengths
 * the tree gives.
 *
 * @internal
 */
final class PcreConformanceTest extends TestCase
{
    private const SUBJECTS = ['', 'a', 'abc', 'aaa', 'ab12 cd', "a\nb", 'ABC abc 123', '((a))', '1234567890', 'aaaaaaaaab'];

    /**
     * The groups as PCRE reports them; null when PHP cannot show them (a name used twice).
     *
     * @return array<int, string|null>|null
     */
    private static function pcreGroups(string $pattern, string $flags): array|null
    {
        // an empty alternative after the pattern makes every group appear in the match
        preg_match('{^((?:\\(\\*[A-Z_0-9=]++\\))*+)(.*)$}s', $pattern, $parts);
        $match = null;

        if (@preg_match("\x01" . ($parts[1] ?? '') . '(?:' . ($parts[2] ?? '') . ")|\x01" . $flags, '', $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $keys = array_keys($match);
        $groups = [];

        foreach ($keys as $index => $key) {
            if (is_int($key) && $key > 0) {
                $previous = $keys[$index - 1] ?? null;
                $groups[$key] = is_string($previous) ? $previous : null;
            }
        }

        if (preg_match_all('{\\(\\?(?:P?<|\')([^>\'=!*]++)[>\']}', $pattern, $names) > 0
            && count($names[1]) !== count(array_unique($names[1]))) {
            return null;
        }

        return $groups;
    }

    /**
     * @return iterable<array{string, string, list<string>}>
     */
    private static function patterns(): iterable
    {
        $lines = file(__DIR__ . '/Fixtures/pcre2-testdata.jsonl', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        foreach ($lines as $line) {
            /** @var array{pattern: array{t?: string, b?: string}, flags: string, subjects: list<array{t?: string, b?: string}>} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            yield [self::text($data['pattern']), $data['flags'], array_map(self::text(...), $data['subjects'])];
        }
    }

    /**
     * @param array{t?: string, b?: string} $value
     */
    private static function text(array $value): string
    {
        return $value['t'] ?? (string) base64_decode($value['b'] ?? '', true);
    }

    #[Test]
    public function readsThePcreTestSuiteAsPcreDoes(): void
    {
        $problems = [];
        $checked = 0;
        // the JIT of PCRE2 10.47 crashes PHP on some patterns of the suite, such as (a(?R(1)))*+b;
        // the test is about the syntax, so it runs without the JIT
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        foreach (self::patterns() as [$pattern, $flags, $subjects]) {
            foreach (['', 'x'] as $extra) {
                if ($extra !== '' && str_contains($flags, 'x')) {
                    continue;
                }

                try {
                    $problem = $this->check($pattern, $flags . $extra, $subjects);
                } catch (Throwable $exception) {
                    $problem = $exception::class . ': ' . $exception->getMessage();
                }

                if ($problem === false) {
                    continue;
                }

                ++$checked;

                if ($problem !== null) {
                    $problems[] = json_encode([$pattern, $flags . $extra, $problem], JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES);
                }
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(5000, $checked);
        $this->assertSame([], array_slice($problems, 0, 20), count($problems) . ' problems with PCRE ' . PCRE_VERSION);
    }

    /**
     * @param list<string> $subjects
     *
     * @return false|string|null false: PCRE does not compile the pattern; null: no problem
     */
    private function check(string $pattern, string $flags, array $subjects): string|false|null
    {
        $original = "\x01" . $pattern . "\x01" . $flags;

        if (@preg_match($original, '') === false) {
            return false;
        }

        $regex = new RegularExpression($pattern, $flags, "\x01");
        $rebuilt = (string) $regex->syntaxTree();
        $copy = "\x01" . $rebuilt . "\x01" . $flags;

        if (@preg_match($copy, '') === false) {
            return 'written back as ' . $rebuilt . ', which does not compile';
        }

        $again = (string) (new RegularExpression($rebuilt, $flags, "\x01"))->syntaxTree();

        if ($again !== $rebuilt) {
            return 'written back as ' . $rebuilt . ', then as ' . $again;
        }

        $groups = self::pcreGroups($pattern, $flags);

        if ($groups !== null && $groups !== $regex->groups()) {
            return 'groups ' . json_encode($regex->groups()) . ', PCRE has ' . json_encode($groups);
        }

        // \K and (*ACCEPT) change what a match reports
        $checkLengths = preg_match('{\\\\K|ACCEPT}', $pattern) !== 1;

        // PHP caches a compiled pattern with the JIT setting of its first use: a pattern another test
        // compiled with the JIT would run with it here and could run out of JIT stack where its copy,
        // compiled now, does not. (*NO_JIT) keeps both off the JIT, whatever ran first.
        $originalRun = "\x01(*NO_JIT)" . $pattern . "\x01" . $flags;
        $copyRun = "\x01(*NO_JIT)" . $rebuilt . "\x01" . $flags;

        foreach ([...self::SUBJECTS, ...$subjects] as $subject) {
            $count = @preg_match_all($originalRun, $subject, $expected);

            if ($count !== @preg_match_all($copyRun, $subject, $actual) || $expected !== $actual) {
                return 'written back as ' . $rebuilt . ', matches differently on ' . json_encode($subject, JSON_INVALID_UTF8_SUBSTITUTE);
            }

            if ($count > 0 && $checkLengths) {
                foreach ($expected[0] as $match) {
                    $length = str_contains($flags, 'u') ? mb_strlen($match, 'UTF-8') : strlen($match);
                    $max = $regex->maxLength();

                    if ($length < $regex->minLength() || ($max !== null && $length > $max)) {
                        return 'matched ' . $length . ' characters, outside ' . $regex->minLength() . '..' . ($max ?? '∞');
                    }
                }
            }
        }

        return null;
    }
}
