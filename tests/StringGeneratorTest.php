<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\RegularExpressionInformation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function count;
use function ini_get;
use function strlen;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class StringGeneratorTest extends TestCase
{
    private static function generator(): StringGenerator
    {
        return new StringGenerator(randomizer: new Randomizer(new Mt19937(42)));
    }

    /**
     * Every third pattern of the PCRE2 test suite (see Fixtures/README.md) that some subject of the
     * suite matches as a whole: the generator finds a string for nearly all of them.
     */
    #[Test]
    public function generatesForThePcreTestSuite(): void
    {
        $jit = (string) ini_get('pcre.jit');
        // the JIT of PCRE2 10.47 crashes PHP on some patterns of the suite
        ini_set('pcre.jit', '0');
        $generator = new StringGenerator(attempts: 50, randomizer: new Randomizer(new Mt19937(1)));
        $feasible = 0;
        $missed = [];
        $lines = file(__DIR__ . '/Fixtures/pcre2-testdata.jsonl', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        foreach ($lines as $index => $line) {
            /** @var array{pattern: array{t?: string, b?: string}, flags: string, subjects: list<array{t?: string, b?: string}>} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $pattern = $data['pattern']['t'] ?? (string) base64_decode($data['pattern']['b'] ?? '', true);

            if ($index % 3 !== 0 || @preg_match("\x01" . $pattern . "\x01" . $data['flags'], '') === false) {
                continue;
            }

            $modifiers = 0;

            foreach (str_split($data['flags']) as $flag) {
                $modifiers |= RegularExpression::MODIFIER_MAPPING[$flag] ?? 0;
            }

            $information = RegularExpressionInformation::fromRegularExpression(new RegularExpression("\x01", $pattern, "\x01", $modifiers));
            $whole = "\x01" . implode('', array_map(strval(...), $information->tree->options))
                . '\\A(?:' . $information->tree->body . ")\\z\x01" . $data['flags'];
            $subjects = array_map(static fn (array $subject): string => $subject['t'] ?? (string) base64_decode($subject['b'] ?? '', true), $data['subjects']);

            if (array_filter($subjects, static fn (string $subject): bool => @preg_match($whole, $subject) === 1) === []) {
                continue;
            }

            ++$feasible;

            try {
                $information->generate($generator);
            } catch (RegularExpressionException) {
                $missed[] = $pattern;
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(400, $feasible);
        $this->assertLessThan(0.03 * $feasible, count($missed), implode("\n", $missed));
    }

    #[Test]
    #[DataProvider('provideGeneratesStringsThePatternMatchesWholeCases')]
    public function generatesStringsThePatternMatchesWhole(string $pattern): void
    {
        $information = RegularExpressionInformation::fromPattern($pattern);
        $generator = self::generator();
        $whole = RegularExpression::fromPattern($pattern);

        for ($i = 0; $i < 20; ++$i) {
            $string = $information->generate($generator);
            $match = $whole->match($string);

            $this->assertSame($string, $match[0] ?? null, 'pattern ' . $pattern);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGeneratesStringsThePatternMatchesWholeCases(): iterable
    {
        yield 'literals and classes' => ['/[A-Z]\\d{2,4}-[^\\s\\d]+/'];

        yield 'alternation, case-insensitive' => ['/colou?r|gr[ae]y/i'];

        yield 'case for a part' => ['/a(?i)bc(?-i:D)e/'];

        yield 'backreference' => ['/(?<word>[a-z]{2,5})=\\k<word>/'];

        yield 'recursion' => ['/\\((?:[^()]|(?R))*\\)/'];

        yield 'conditional' => ['/(<)?\\w+(?(1)>)/'];

        yield 'unicode property' => ['/\\p{Cyrillic}{3}\\P{L}/u'];

        yield 'bytes' => ['/[\\x80-\\xff]{2}/'];

        yield 'dot without and with s' => ['/a.b/s'];

        yield 'line breaks' => ['/\\R\\h\\v/'];

        yield 'lookaround checked at the end' => ['/\\w+(?<=x)!/'];

        yield 'extended mode' => ["/a b # comment\n c/x"];
    }

    #[Test]
    public function takesEveryBranch(): void
    {
        $information = RegularExpressionInformation::fromPattern('/a|b|c/');
        $generator = self::generator();
        $seen = [];

        for ($i = 0; $i < 50; ++$i) {
            $seen[$information->generate($generator)] = true;
        }

        ksort($seen);
        $this->assertSame(['a', 'b', 'c'], array_keys($seen));
    }

    #[Test]
    public function repeatsUpToTheLimit(): void
    {
        $generator = new StringGenerator(maxRepetition: 2, randomizer: new Randomizer(new Mt19937(7)));

        for ($i = 0; $i < 30; ++$i) {
            $this->assertLessThanOrEqual(3, strlen(RegularExpressionInformation::fromPattern('/a+/')->generate($generator)));
        }
    }

    #[Test]
    public function isRepeatableWithASeed(): void
    {
        $information = RegularExpressionInformation::fromPattern('/\\w{10}/');

        $this->assertSame($information->generate(self::generator()), $information->generate(self::generator()));
    }

    #[Test]
    #[DataProvider('provideGivesUpOnAPatternNothingMatchesWholeCases')]
    public function givesUpOnAPatternNothingMatchesWhole(string $pattern, string $message): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage($message);

        RegularExpressionInformation::fromPattern($pattern)->generate(new StringGenerator(attempts: 5, maxLength: 1000));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideGivesUpOnAPatternNothingMatchesWholeCases(): iterable
    {
        yield 'anchor in the middle' => ['/a^b/', 'No string matching /a^b/ was found in 5 attempts.'];

        yield 'lookbehind before the start' => ['/(?<=a)b/', 'was found in 5 attempts'];

        yield 'endless recursion' => ['/(a(?1)b)/', 'was found in 5 attempts'];

        yield 'too long' => ['/a{2000}/', 'Every string matching /a{2000}/ is longer than 1000.'];
    }
}
