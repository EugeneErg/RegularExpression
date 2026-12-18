<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Generation\NoStringFoundException;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class SimplestTest extends TestCase
{
    #[Test]
    #[DataProvider('provideMakesTheStringAPersonReadsMostEasilyCases')]
    public function makesTheStringAPersonReadsMostEasily(string $pattern, string $simplest): void
    {
        $this->assertSame($simplest, (new StringGenerator())->simplest(RegularExpression::fromPattern($pattern)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideMakesTheStringAPersonReadsMostEasilyCases(): iterable
    {
        yield 'code' => ['/^[A-Z]{3}-\\d{4}$/u', 'AAA-0000'];

        yield 'any character' => ['/^.+$/', 'a'];

        yield 'e-mail' => ['/^[\\w.]+@\\w+\\.com$/D', 'a@a.com'];

        yield 'first branch' => ['/^(cat|dog)s?$/', 'cat'];

        yield 'backreference' => ['/^(a|b)\\1$/', 'aa'];

        yield 'negated class' => ['/^[^a]$/', 'b'];

        yield 'case as written' => ['/^Abc$/i', 'Abc'];

        yield 'property' => ['/^\\p{Lu}\\p{Nd}$/u', 'A0'];

        yield 'lookahead' => ['/^(?!admin)[a-z]{3,}$/', 'aaa'];
    }

    #[Test]
    public function findsAStringALookaroundAllowsWithAFixedSeed(): void
    {
        $regex = RegularExpression::fromPattern('/^(?=.*\\d)(?=.*[A-Z])\\w{8,}$/');
        $found = (new StringGenerator())->simplest($regex);

        $this->assertSame(1, preg_match((string) $regex, $found));
        $this->assertSame($found, (new StringGenerator())->simplest($regex));
    }

    #[Test]
    public function saysWhenNoStringCanMatch(): void
    {
        foreach (['/[^\\s\\S]/', '/a(?!a)a/'] as $pattern) {
            try {
                (new StringGenerator())->simplest(RegularExpression::fromPattern($pattern));
                self::fail($pattern . ' matched something');
            } catch (RegularExpressionException $exception) {
                $this->assertInstanceOf(NoStringFoundException::class, $exception);
            }
        }

        $this->expectException(NoStringFoundException::class);
        (new StringGenerator())->generate(RegularExpression::fromPattern('/[^\\s\\S]/'));
    }

    #[Test]
    public function keepsTheStringOfEveryPatternOfTheCorpus(): void
    {
        $generator = new StringGenerator();
        $changed = [];

        $lines = file(__DIR__ . '/Fixtures/simplest.jsonl', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
        $this->assertNotFalse($lines);

        foreach ($lines as $line) {
            /** @var array{pattern: string, simplest?: string, hex?: string, none?: true} $row */
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $expected = isset($row['none']) ? null : ($row['simplest'] ?? hex2bin($row['hex'] ?? ''));

            try {
                $actual = $generator->simplest(RegularExpression::fromPattern($row['pattern']));
            } catch (NoStringFoundException) {
                $actual = null;
            }

            if ($actual !== $expected) {
                $changed[] = $row['pattern'] . ': ' . var_export($expected, true) . ' became ' . var_export($actual, true);
            }
        }

        $this->assertSame([], $changed, 'simplest() must give the same string in every 3.x release');
    }

    #[Test]
    public function tellsAWrongPatternFromOtherFailures(): void
    {
        foreach ([static fn () => RegularExpression::fromPattern('/(/'), static fn () => new RegularExpression('(')] as $make) {
            try {
                $make();
                self::fail('compiled');
            } catch (InvalidPatternException $exception) {
                $this->assertStringContainsString('missing closing parenthesis', $exception->getMessage());
            }
        }
    }
}
