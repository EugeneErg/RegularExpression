<?php

declare(strict_types=1);

namespace Tests\Ecma262;

use EugeneErg\RegularExpression\RegularExpression;
use Throwable;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_THROW_ON_ERROR;

/**
 * The patterns of both corpora: those of real code, and those of the PCRE2 test suite with its subjects.
 *
 * @internal
 */
final class Corpora
{
    private const CORPUS = __DIR__ . '/../../benchmarks/generators/corpus/corpus.jsonl';

    private const TESTDATA = __DIR__ . '/../Fixtures/pcre2-testdata.jsonl';

    /**
     * @return iterable<array{RegularExpression, list<string>}>
     */
    public static function patterns(): iterable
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
}
