<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class FormatterTest extends TestCase
{
    #[Test]
    #[DataProvider('provideLaysOutCases')]
    public function laysOut(string $pattern, string $expected): void
    {
        $formatter = new Formatter(width: 48);
        $formatted = $formatter->format(RegularExpression::fromPattern($pattern));

        $this->assertSame($expected, (string) $formatted);
        $this->assertSame($expected, (string) $formatter->format($formatted));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLaysOutCases(): iterable
    {
        yield 'groups and branches' => ['/^(?<month>0[1-9]|1[0-2])-(?:one|two|three|four){2,}$/D', <<<'EOD'
            /
                ^(?<month>0[1-9]|1[0-2])-
                (?:
                      one
                    | two
                    | three
                    | four
                ){2,}
                $
            /Dx
            EOD];

        yield 'spaces, # and what is written otherwise' => ['/a b#\\x41(?P<n>a long text here){1,}(?:another text here)?/', <<<'EOD'
            /
                a\ b\#\x41(?P<n>a\ long\ text\ here){1,}
                (?:another\ text\ here)?
            /x
            EOD];

        yield 'a # for a delimiter' => ['#^/users/(?<id>\\d+)/(?<what>posts|comments)/edit/?$#', <<<'EOD'
            ~
                ^/users/(?<id>\d+)/(?<what>posts|comments)
                /edit/?$
            ~x
            EOD];
    }

    #[Test]
    #[DataProvider('provideLeavesAloneCases')]
    public function leavesAlone(string $pattern): void
    {
        $this->assertSame($pattern, (string) (new Formatter(width: 20))->format(RegularExpression::fromPattern($pattern)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLeavesAloneCases(): iterable
    {
        yield 'a short one' => ['/^\\d+$/'];

        yield 'x switched off inside' => ['/a (?-x) b c d e f g h i j k l m n o p q r s t u v/x'];

        yield 'spaces of classes that mean nothing' => ['/[ a b c ] d e f g h i j k l m n o p q r s t/xx'];

        yield 'comments that do not end where lines do' => ["/(*CRLF)a # a\r\n b c d e f g h i j k l m n o p q/x"];
    }

    #[Test]
    public function saysEachLineInWords(): void
    {
        $this->assertSame(<<<'EOD'
            /
                ^               # the start of the string
                (?<year>\d{4})  # group 1 "year": a digit — 4 times
                -
                (?:             # optional group
                      0[1-9]    # "0", a character from "1"–"9"
                    | 1[0-2]    # "1", a character from "0"–"2"
                )?
            /x
            EOD, (string) (new Formatter(comments: true))->format(RegularExpression::fromPattern('/^(?<year>\\d{4})-(?:0[1-9]|1[0-2])?/')));
    }

    #[Test]
    public function keepsTheCommentsOfThePattern(): void
    {
        $pattern = "/^ (?: # start — of it\n  a+ (?# inner) b # after b\n # own line\n | c\\ d )+ \\#x # last\n/x";

        $this->assertSame(<<<'EOD'
            /
                ^
                (?:         # start — of it
                        a+  # inner
                        b   # after b
                    # own line
                    | c\ d
                )+
                \#x         # last
            /x
            EOD, (string) (new Formatter(comments: true))->format(RegularExpression::fromPattern($pattern)));
    }

    #[Test]
    public function indentsForTheCodeAround(): void
    {
        $this->assertSame("/\n            a{2}\n            b{2}\n        /x", (string) (new Formatter(width: 10, margin: 8))->format(new RegularExpression("a{2}\nb{2}", 'x')));
    }

    #[Test]
    public function matchesTheSame(): void
    {
        $lines = file(__DIR__ . '/../benchmarks/generators/corpus/corpus.jsonl');
        $this->assertIsArray($lines);
        $strings = new StringGenerator(attempts: 5, randomizer: new Randomizer(new Mt19937(1)), maxLength: 200);
        $laidOut = 0;

        foreach ($lines as $line) {
            /** @var array{pattern: string} $entry */
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $regex = RegularExpression::fromPattern($entry['pattern']);

            foreach ([new Formatter(width: 20), new Formatter(comments: true)] as $formatter) {
                $formatted = $formatter->format($regex);
                $laidOut += (string) $formatted === (string) $regex ? 0 : 1;

                try {
                    foreach ([$strings->generate($regex), $strings->generateNonMatching($regex)] as $string) {
                        preg_match((string) $regex, $string, $expected);
                        preg_match((string) $formatted, $string, $match);
                        $this->assertSame($expected, $match, "{$regex} and {$formatted} on " . json_encode($string, JSON_INVALID_UTF8_SUBSTITUTE));
                    }
                } catch (RegularExpressionException) {
                    // no such string
                }
            }
        }

        $this->assertGreaterThan(900, $laidOut);
    }
}
