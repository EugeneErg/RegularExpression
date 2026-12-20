<?php

declare(strict_types=1);

namespace Tests\Ecma262;

use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_slice;
use function count;
use function sprintf;
use function strlen;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Every pattern of both corpora the translator takes, run by both engines: preg_match() on the PCRE
 * pattern, RegExp.prototype.test() in Node on the translation, on the subjects of the PCRE2 test
 * suite and strings from the generator, each also with a line break, a letter beyond ASCII and a
 * character beyond U+FFFF put around it. Skipped where there is no node.
 *
 * @internal
 */
final class DifferentialTest extends TestCase
{
    private const CORPUS = __DIR__ . '/../../benchmarks/generators/corpus/corpus.jsonl';

    private const TESTDATA = __DIR__ . '/../Fixtures/pcre2-testdata.jsonl';

    /**
     * @return iterable<array{RegularExpression, list<string>}>
     */
    private static function patterns(): iterable
    {
        foreach ((array) file(self::CORPUS, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
            /** @var array{pattern: string} $case */
            $case = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);

            try {
                yield [RegularExpression::fromPattern($case['pattern']), []];
            } catch (Throwable) {
                // a pattern this PCRE does not compile
            }
        }

        foreach ((array) file(self::TESTDATA, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
            /** @var array{pattern: array{t?: string}, flags: string, subjects: list<array{t?: string}>} $case */
            $case = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);
            $pattern = $case['pattern']['t'] ?? null;

            if ($pattern === null) {
                continue;
            }

            try {
                $regex = new RegularExpression($pattern, (string) preg_replace('/[^imsxUnDAJu]/', '', $case['flags']));
            } catch (Throwable) {
                continue;
            }

            $subjects = [];

            foreach ($case['subjects'] as $subject) {
                if (isset($subject['t'])) {
                    $subjects[] = $subject['t'];
                }
            }

            yield [$regex, $subjects];
        }
    }

    #[Test]
    public function toPcreMatchesWhatRegExpMatches(): void
    {
        exec('node --version 2>/dev/null', $version, $status);

        if ($status !== 0) {
            // node is not installed
            $this->expectNotToPerformAssertions();

            return;
        }

        // ES2025's modifier groups and names in two branches, where this node has them
        exec('node -e ' . escapeshellarg("new RegExp('(?i:a)'); new RegExp('(?<a>x)|(?<a>y)')") . ' 2>/dev/null', $output, $recent);

        // the patterns of both corpora read as ECMA-262, with and without u; Unicode properties left out,
        // as the engine's Unicode version may be newer than PCRE's
        $cases = [];
        $translator = new Translator();
        $generator = new StringGenerator(maxRepetition: 4, attempts: 20, randomizer: new Randomizer(new Mt19937(11)));

        foreach (self::patterns() as [$regex, $subjects]) {
            if (str_contains($regex->modifiers, 'x') || preg_match('{\\\\[pP]}', $regex->pattern) === 1
                || $recent !== 0 && preg_match('{\\(\\?[imsx-]+:|\\(\\?<(\\w+)>.*\\(\\?<\\1>}', $regex->pattern) === 1) {
                continue;
            }

            $flags = (string) preg_replace('/[^ims]/', '', $regex->modifiers);

            // strings are made only for a pattern ECMA-262 takes: the rest are refused, so their strings
            // compare nothing. It also keeps clear of a PCRE2 JIT bug: on 10.47–10.49 matching a possessive group
            // around a call that returns captures, as /(?:(a)((?1(2)))++X|k)/ on "aak", crashes PHP
            // (GHSA-xp6h-2mfg-88g9, fixed in 10.50)
            foreach ([$flags . 'u', $flags] as $tried) {
                try {
                    $translator->toPcre($regex->pattern, $tried);
                } catch (RegularExpressionException) {
                    continue;
                }

                foreach ([$generator->generate(...), $generator->generateNonMatching(...)] as $make) {
                    try {
                        $subjects[] = $make($regex);
                    } catch (Throwable) {
                        // a pattern with no such string
                    }
                }

                break;
            }

            $all = ['', "\n", 'a', 'é', 'K', 'ſ', "\u{2028}"];

            foreach ($subjects as $subject) {
                array_push($all, $subject, $subject . "\n", '😀' . $subject, strtoupper($subject), strtolower($subject), "\r" . $subject . "\u{FEFF}");
            }

            $all = array_values(array_filter(array_unique($all), static fn (string $subject): bool => mb_check_encoding($subject, 'UTF-8') && strlen($subject) < 300));
            $cases[] = ['ecma' => $regex->pattern, 'flags' => $flags . 'u', 'subjects' => $all];
            $cases[] = ['ecma' => $regex->pattern, 'flags' => $flags, 'subjects' => $all];
        }

        $file = tempnam(sys_get_temp_dir(), 'ecma');
        $this->assertNotFalse($file);
        file_put_contents($file, implode("\n", array_map(static fn (array $case): string => json_encode($case, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR), $cases)) . "\n");
        exec('node ' . escapeshellarg(__DIR__ . '/regexp.mjs') . ' ' . escapeshellarg($file), $answers, $status);
        unlink($file);
        $this->assertSame(0, $status);
        $this->assertCount(count($cases), $answers);

        $translated = 0;
        $differences = [];

        foreach ($cases as $index => $case) {
            /** @var array{valid: bool, results?: list<int>} $answer */
            $answer = json_decode($answers[$index], true, flags: JSON_THROW_ON_ERROR);

            try {
                $pcre = $translator->toPcre($case['ecma'], $case['flags']);
            } catch (UntranslatableException) {
                continue;
            } catch (InvalidPatternException $exception) {
                if ($answer['valid']) {
                    $differences[] = sprintf('/%s/%s: RegExp takes it, toPcre() says %s', $case['ecma'], $case['flags'], $exception->getMessage());
                }

                continue;
            }

            if (!$answer['valid']) {
                $differences[] = sprintf('/%s/%s: RegExp refuses it, toPcre() wrote %s', $case['ecma'], $case['flags'], $pcre);

                continue;
            }

            ++$translated;

            foreach ($case['subjects'] as $at => $subject) {
                $found = @preg_match((string) $pcre, $subject);

                if ($found !== false && $found !== ($answer['results'][$at] ?? null)) {
                    $differences[] = sprintf('/%s/%s as %s on %s: RegExp %d, PCRE %d', $case['ecma'], $case['flags'], $pcre, json_encode($subject, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR), $answer['results'][$at] ?? -1, $found);
                }
            }
        }

        $this->assertGreaterThan(2000, $translated);
        $this->assertSame([], array_slice($differences, 0, 20), count($differences) . ' differences');
    }

    #[Test]
    public function matchesWhatPcreMatches(): void
    {
        exec('node --version 2>/dev/null', $version, $status);

        if ($status !== 0) {
            // node is not installed
            $this->expectNotToPerformAssertions();

            return;
        }

        $file = tempnam(sys_get_temp_dir(), 'ecma');
        $this->assertNotFalse($file);
        $cases = fopen($file, 'w');
        $this->assertNotFalse($cases);
        $translated = 0;
        $translator = new Translator();
        $generator = new StringGenerator(maxRepetition: 4, attempts: 20, randomizer: new Randomizer(new Mt19937(7)));

        foreach (self::patterns() as [$regex, $subjects]) {
            try {
                $translation = $translator->fromPcre($regex);
            } catch (UntranslatableException) {
                continue;
            }

            ++$translated;

            foreach ([$generator->generate(...), $generator->generateNonMatching(...), $generator->generateContaining(...)] as $make) {
                try {
                    $subjects[] = $make($regex);
                } catch (Throwable) {
                    // a pattern with no such string
                }
            }

            $all = ['', "\n", 'a', 'é', '😀'];

            foreach ($subjects as $subject) {
                array_push($all, $subject, $subject . "\n", 'é' . $subject, $subject . 'ж', '😀' . $subject . '😀', strtoupper($subject), 'ſK' . $subject);
            }

            $kept = [];
            $expected = [];

            foreach (array_unique($all) as $subject) {
                $found = mb_check_encoding($subject, 'UTF-8') && strlen($subject) < 400 ? @preg_match((string) $regex, $subject) : false;

                if ($found !== false) {
                    $kept[] = $subject;
                    $expected[] = $found;
                }
            }

            fwrite($cases, json_encode(['pcre' => (string) $regex, 'ecma' => $translation->pattern, 'subjects' => $kept, 'expected' => $expected], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n");
        }

        fclose($cases);
        exec('node ' . escapeshellarg(__DIR__ . '/check.mjs') . ' ' . escapeshellarg($file), $differences, $status);
        unlink($file);

        $this->assertSame(0, $status);
        $this->assertGreaterThan(2000, $translated);
        $this->assertSame([], array_slice($differences, 0, 20), count($differences) . ' subjects matched differently');
    }
}
