<?php

declare(strict_types=1);

namespace Tests\Transpile;

use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Ecma262\Corpora;
use Throwable;

use function array_slice;
use function count;
use function is_int;
use function sprintf;
use function strlen;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PREG_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

/**
 * Every pattern of both corpora a language takes, run by its own engine and by PCRE: the same matches,
 * at the same places, with the same groups. A language that is not installed is skipped.
 *
 * @internal
 */
final class DifferentialTest extends TestCase
{
    #[Test]
    #[DataProvider('provideMatchesWhatPcreMatchesCases')]
    public function matchesWhatPcreMatches(Dialect $dialect, string $installed, string $check, int $least): void
    {
        exec($installed . ' 2>/dev/null', $output, $status);

        if ($status !== 0) {
            // the language is not installed
            $this->expectNotToPerformAssertions();

            return;
        }

        $file = tempnam(sys_get_temp_dir(), 'transpile');
        $this->assertNotFalse($file);
        $cases = fopen($file, 'w');
        $this->assertNotFalse($cases);
        $written = 0;
        $transpiler = new Transpiler();
        $generator = new StringGenerator(maxRepetition: 4, attempts: 20, randomizer: new Randomizer(new Mt19937(7)));

        // PCRE2 before 10.48 miscompiles some classes of characters below U+0100 and from U+8000 on (its issue 841)
        $broken = preg_match('/^[\\x{ff}\\x{100}\\x{8000}\\x{8002}\\x{8004}\\x{8006}\\x{8008}\\x{800a}\\x{800c}\\x{800e}]+$/u', 'ÿĀ') !== 1;

        foreach (Corpora::patterns() as [$regex, $subjects]) {
            if ($broken && str_contains($regex->pattern, '\\x{800e}')) {
                continue;
            }

            try {
                $transpilation = $transpiler->transpile($regex, $dialect);
            } catch (UntranslatableException) {
                continue;
            }

            ++$written;
            // a pattern without u that takes characters is what (*UTF) makes of it
            $read = $transpilation->assumedUtf8 ? new RegularExpression('(*UTF)' . $regex->pattern, $regex->modifiers) : $regex;

            foreach ([$generator->generate(...), $generator->generateNonMatching(...), $generator->generateContaining(...)] as $make) {
                try {
                    $subjects[] = $make($regex);
                } catch (Throwable) {
                    // a pattern with no such string
                }
            }

            $all = ['', "\n", 'a', 'é', '😀'];

            foreach ($subjects as $subject) {
                array_push($all, $subject, $subject . "\n", 'é' . $subject, $subject . 'ж', '😀' . $subject . '😀', strtoupper($subject), 'ſK' . $subject, "\r\n" . $subject . "\r\n");
            }

            $kept = [];
            $expected = [];

            foreach (array_unique($all) as $subject) {
                $match = [];
                $found = mb_check_encoding($subject, 'UTF-8') && strlen($subject) < 400
                    ? @preg_match((string) $read, $subject, $match, PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL)
                    : false;

                if ($found === false) {
                    continue;
                }

                $kept[] = $subject;
                $spans = [];

                foreach ($match as $group => [$text, $offset]) {
                    if (is_int($group)) {
                        $spans[] = $text === null ? null : [$offset, $offset + strlen($text)];
                    }
                }

                $expected[] = $found === 1 ? $spans : null;
            }

            fwrite($cases, json_encode([
                'pcre' => (string) $regex,
                'pattern' => $transpilation->pattern,
                // a $ that takes the final line break: the place of the match differs, as its note says
                'whole' => !str_contains($transpilation->pattern, '\\n?\\z'),
                'subjects' => $kept,
                'expected' => $expected,
            ], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n");
        }

        fclose($cases);
        exec($check . ' ' . escapeshellarg($file) . ' 2>&1', $differences, $status);
        unlink($file);

        $this->assertSame(0, $status, implode("\n", array_slice($differences, 0, 20)));
        // the size Rust takes at first is a limit its users raise, as the note says
        $differences = array_values(array_filter($differences, static fn (string $difference): bool => !str_contains($difference, 'exceeds size limit')));
        $this->assertSame([], array_slice($differences, 0, 20), count($differences) . ' patterns match otherwise');
        $this->assertGreaterThan($least, $written, sprintf('%s: %d patterns', $dialect->value, $written));
    }

    /**
     * @return iterable<string, array{Dialect, string, string, int}>
     */
    public static function provideMatchesWhatPcreMatchesCases(): iterable
    {
        yield 'python' => [Dialect::Python, 'python3 -c ' . escapeshellarg('import sys; sys.exit(sys.version_info < (3, 11))'), 'python3 ' . escapeshellarg(__DIR__ . '/check.py'), 2000];

        yield 'go' => [Dialect::Go, 'go version', 'go run ' . escapeshellarg(__DIR__ . '/check.go'), 1000];

        yield 'rust' => [
            Dialect::Rust,
            'cargo build --quiet --manifest-path ' . escapeshellarg(__DIR__ . '/rust/Cargo.toml') . ' --target-dir ' . escapeshellarg(sys_get_temp_dir() . '/transpile-rust'),
            escapeshellarg(sys_get_temp_dir() . '/transpile-rust/debug/check'),
            1000,
        ];
    }
}
