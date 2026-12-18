<?php

declare(strict_types=1);

namespace Tests\Ecma262;

use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_slice;
use function count;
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
