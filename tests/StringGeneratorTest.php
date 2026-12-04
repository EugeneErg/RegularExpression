<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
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
use const PCRE_VERSION;
use const PHP_INT_MAX;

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
     * @param list<string> $strings
     *
     * @return list<string>
     */
    private static function sorted(array $strings): array
    {
        sort($strings);

        return $strings;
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

            $regex = new RegularExpression($pattern, $data['flags'], "\x01");
            $whole = "\x01" . implode('', array_map(strval(...), $regex->syntaxTree()->options))
                . '\\A(?:' . $regex->syntaxTree()->body . ")\\z\x01" . $data['flags'];
            $subjects = array_map(static fn (array $subject): string => $subject['t'] ?? (string) base64_decode($subject['b'] ?? '', true), $data['subjects']);

            if (array_filter($subjects, static fn (string $subject): bool => @preg_match($whole, $subject) === 1) === []) {
                continue;
            }

            ++$feasible;

            try {
                $regex->generate(generator: $generator);
            } catch (RegularExpressionException) {
                $missed[] = $pattern;
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(400, $feasible);
        $this->assertLessThan(0.01 * $feasible, count($missed), implode("\n", $missed));
    }

    #[Test]
    #[DataProvider('provideGeneratesStringsThePatternMatchesWholeCases')]
    public function generatesStringsThePatternMatchesWhole(string $pattern): void
    {
        $regex = RegularExpression::fromPattern($pattern);
        $generator = self::generator();
        $whole = RegularExpression::fromPattern($pattern);

        for ($i = 0; $i < 20; ++$i) {
            $string = $regex->generate(generator: $generator);
            $match = $whole->match($string);

            $this->assertSame($string, $match?->text(), 'pattern ' . $pattern);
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

        yield 'lookbehind after anything' => ['/(?>.*)(?<=(abcd)|(xyz))/'];

        yield 'lookbehind with a backreference' => ['/([ab])...(?<=\\1)z/'];

        yield 'an end anchor that cannot be taken' => ['/(?:\\d+(?:\\s|$)){30}\\w+/'];

        yield 'recursion into a named group' => ['/(?<A>a) (b)(c)  (?<A>d  (?(R&A)$ | (?4)) )/Jx'];

        yield 'accept ends a call' => ['/(?1)c(?(DEFINE)((*ACCEPT)b))/'];

        yield 'accept in the middle of a call' => ['/(?1)b(?(DEFINE)(a(*ACCEPT)x))/'];
    }

    #[Test]
    #[DataProvider('provideGeneratesForTheSyntaxOfPcre1047Cases')]
    public function generatesForTheSyntaxOfPcre1047(string $pattern): void
    {
        if (version_compare(explode(' ', PCRE_VERSION)[0], '10.47', '<')) {
            // an older PCRE does not know the syntax
            $this->expectException(RegularExpressionException::class);
        }

        $regex = RegularExpression::fromPattern($pattern);
        $string = $regex->generate(generator: self::generator());

        $this->assertSame(1, preg_match('/\\A(?:' . $regex->syntaxTree()->body . ')\\z/', $string), $string);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGeneratesForTheSyntaxOfPcre1047Cases(): iterable
    {
        yield 'scan substring' => ['/([a-z])([a-z]++)(#+)(*scs:(2)(ab.))/'];

        yield 'scan substring that captures' => ['/^([a-z]++)#(*scs:(1)a|ab|abc|abcd|abcde|abcdef|(abcdefg))\\2/'];

        yield 'a call that returns a group' => ['/^(?1(2))\\2(?(DEFINE)(a(.)b(.)c))/'];

        yield 'nested calls that return groups' => ['/^(?1)(?(DEFINE)(<(?2(3,4))><\\4\\3>)((..)(..)))/'];

        yield 'relative call and return' => ['/(?+1(+2)),\\2(?(DEFINE)((Sat)urday))/'];

        yield 'two returned groups' => ['/(?(DEFINE)((Sat)(urday)))(?1(2,3)),\\2,\\3/'];
    }

    #[Test]
    public function takesEveryBranch(): void
    {
        $regex = RegularExpression::fromPattern('/a|b|c/');
        $generator = self::generator();
        $seen = [];

        for ($i = 0; $i < 50; ++$i) {
            $seen[$regex->generate(generator: $generator)] = true;
        }

        ksort($seen);
        $this->assertSame(['a', 'b', 'c'], array_keys($seen));
    }

    #[Test]
    public function repeatsUpToTheLimit(): void
    {
        $generator = new StringGenerator(maxRepetition: 2, randomizer: new Randomizer(new Mt19937(7)));

        for ($i = 0; $i < 30; ++$i) {
            $this->assertLessThanOrEqual(3, strlen(RegularExpression::fromPattern('/a+/')->generate(generator: $generator)));
        }
    }

    #[Test]
    public function isRepeatableWithASeed(): void
    {
        $regex = RegularExpression::fromPattern('/\\w{10}/');

        $this->assertSame($regex->generate(generator: self::generator()), $regex->generate(generator: self::generator()));
    }

    #[Test]
    #[DataProvider('provideGivesUpOnAPatternNothingMatchesWholeCases')]
    public function givesUpOnAPatternNothingMatchesWhole(string $pattern, string $message): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage($message);

        RegularExpression::fromPattern($pattern)->generate(generator: new StringGenerator(attempts: 5, maxLength: 1000));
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

    /**
     * @param int<0, max>|null $minLength
     * @param int<0, max>|null $maxLength
     */
    #[Test]
    #[DataProvider('provideAimsAtALengthCases')]
    public function aimsAtALength(string $pattern, int|null $minLength, int|null $maxLength): void
    {
        $regex = RegularExpression::fromPattern($pattern);
        $whole = '{\\A(?:' . $regex->syntaxTree()->body . ')\\z}' . (str_ends_with($pattern, 'u') ? 'u' : '');
        $generator = self::generator();

        for ($i = 0; $i < 20; ++$i) {
            $string = $regex->generate($minLength, $maxLength, $generator);
            $length = mb_strlen($string, 'UTF-8');

            $this->assertSame(1, preg_match($whole, $string), $string);
            $this->assertGreaterThanOrEqual($minLength ?? 0, $length, $string);
            $this->assertLessThanOrEqual($maxLength ?? PHP_INT_MAX, $length, $string);
        }
    }

    /**
     * @return iterable<string, array{string, int<0, max>|null, int<0, max>|null}>
     */
    public static function provideAimsAtALengthCases(): iterable
    {
        yield 'exact' => ['/\\w+/', 12, 12];

        yield 'a range' => ['/[A-Z]\\d{2,4}-[a-z]+/', 8, 10];

        yield 'only a minimum, far past the usual repeats' => ['/\\d+/', 40, null];

        yield 'only a maximum' => ['/[a-z]*x/', null, 3];

        yield 'branches of different lengths' => ['/(?:a|bb|ccc)+/', 7, 7];

        yield 'a backreference' => ['/(?<w>[a-z]+)=\\k<w>/', 9, 9];

        yield 'recursion' => ['/\\((?:[^()]|(?R))*\\)/', 10, 10];

        yield 'characters, not bytes' => ['/\\p{Cyrillic}+/u', 5, 5];

        yield 'nothing' => ['/x*/', 0, 0];
    }

    /**
     * @param int<0, max>|null $minLength
     * @param int<0, max>|null $maxLength
     */
    #[Test]
    #[DataProvider('provideRefusesALengthThePatternCannotHaveCases')]
    public function refusesALengthThePatternCannotHave(string $pattern, int|null $minLength, int|null $maxLength, string $message): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage($message);

        RegularExpression::fromPattern($pattern)->generate($minLength, $maxLength, self::generator());
    }

    /**
     * @return iterable<string, array{string, int<0, max>|null, int<0, max>|null, string}>
     */
    public static function provideRefusesALengthThePatternCannotHaveCases(): iterable
    {
        yield 'too long' => ['/\\d{2}/', 5, null, 'No string matching /\\d{2}/ of length 5 or more can exist: its strings have 2 to 2 characters.'];

        yield 'too short' => ['/\\d{2,}/', null, 1, 'No string matching /\\d{2,}/ of length 1 or less can exist: its strings have 2 to any number of characters.'];

        yield 'minimum over maximum' => ['/\\d*/', 5, 4, 'of length 5 to 4 can exist'];

        yield 'the length of a backreference is known' => ['/(..)\\1/', 3, 3, 'No string matching /(..)\\1/ of length 3 can exist: its strings have 4 to 4 characters.'];

        yield 'a length between the possible ones' => ['/(?:ab)+/', 3, 3, 'No string matching /(?:ab)+/ of length 3 was found in 100 attempts.'];
    }

    #[Test]
    public function generatesDifferentStrings(): void
    {
        $strings = RegularExpression::fromPattern('/[a-c]{2}/')->generateMany(9, generator: self::generator());

        $this->assertCount(9, $strings);
        $this->assertSame(['aa', 'ab', 'ac', 'ba', 'bb', 'bc', 'ca', 'cb', 'cc'], self::sorted($strings));
    }

    #[Test]
    public function saysWhenThereAreFewerDifferentStrings(): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('Only 2 different strings matching /a|b/ were found, 3 were wanted.');

        RegularExpression::fromPattern('/a|b/')->generateMany(3, generator: self::generator());
    }

    /**
     * @param int<0, max>|null $minLength
     * @param int<0, max>|null $maxLength
     */
    #[Test]
    #[DataProvider('provideGeneratesStringsThePatternDoesNotMatchCases')]
    public function generatesStringsThePatternDoesNotMatch(string $pattern, int|null $minLength, int|null $maxLength): void
    {
        $regex = RegularExpression::fromPattern($pattern);
        $whole = '{\\A(?:' . $regex->syntaxTree()->body . ')\\z}' . (str_ends_with($pattern, 'u') ? 'u' : '');
        $strings = $regex->generateMany(20, $minLength, $maxLength, false, self::generator());

        foreach ($strings as $string) {
            $length = mb_strlen($string, 'UTF-8');

            $this->assertSame(0, preg_match($whole, $string), $string);
            $this->assertGreaterThanOrEqual($minLength ?? 0, $length, $string);
            $this->assertLessThanOrEqual($maxLength ?? PHP_INT_MAX, $length, $string);
        }
    }

    /**
     * @return iterable<string, array{string, int<0, max>|null, int<0, max>|null}>
     */
    public static function provideGeneratesStringsThePatternDoesNotMatchCases(): iterable
    {
        yield 'a date' => ['/\\d{4}-\\d{2}-\\d{2}/', null, null];

        yield 'an e-mail of a length' => ['/[a-z]+@[a-z]+\\.com/', 10, 12];

        yield 'only a character missing' => ['/[^d]*/', null, null];

        yield 'unicode' => ['/\\p{Cyrillic}+/u', 1, 3];
    }

    #[Test]
    public function nearMissesAreCommon(): void
    {
        // many non-matching strings are a matching one changed a little: one character taken out, put in or changed
        $strings = RegularExpression::fromPattern('/\\d{6}/')->generateMany(50, matching: false, generator: self::generator());
        $near = array_filter($strings, static fn (string $string): bool => preg_match('{^(?=.{5,7}$)\\d*+\\D?\\d*+$}s', $string) === 1);

        $this->assertGreaterThan(10, count($near));
    }

    #[Test]
    public function nonMatchingStringsOfABytePatternAreValidUtf8(): void
    {
        // no byte beyond ASCII is made up without the u modifier
        foreach (RegularExpression::fromPattern('/[a-z]+é\\d/')->generateMany(50, matching: false, generator: self::generator()) as $string) {
            $this->assertTrue(mb_check_encoding($string, 'UTF-8'), bin2hex($string));
        }
    }

    #[Test]
    public function givesUpOnAPatternThatMatchesEverything(): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('No string that /.*/s does not match was found in 5 attempts.');

        RegularExpression::fromPattern('/.*/s')->generateNonMatching(generator: new StringGenerator(attempts: 5));
    }

    #[Test]
    #[DataProvider('provideFindsAMatchInTheStringCases')]
    public function findsAMatchInTheString(string $pattern): void
    {
        $regex = RegularExpression::fromPattern($pattern);

        for ($i = 0; $i < 10; ++$i) {
            $string = $regex->generateContaining(generator: self::generator());
            $this->assertSame(1, preg_match($pattern, $string), $string);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFindsAMatchInTheStringCases(): iterable
    {
        yield 'a lookahead at the end' => ['/(And|Or)(?=[A-Z])/'];

        yield 'only a lookahead' => ['/(?=\\p{Lu})/u'];

        yield 'a lookbehind at the start' => ['~(?<=\\w)([A-Z])~u'];

        yield 'both' => ['/(?<={).*?(?=})/'];

        yield 'a group in a lookbehind' => ['#(?<=(.))\\(([\\w\\x80-\\xFF]++)!?\\)(?=(.?))#'];

        yield 'no lookaround' => ['/\\d+-\\d+/'];
    }

    #[Test]
    public function saysWhenNoStringContainsAMatch(): void
    {
        $this->expectException(RegularExpressionException::class);

        RegularExpression::fromPattern('/a(?=b)c/')->generateContaining(generator: new StringGenerator(attempts: 3));
    }
}
