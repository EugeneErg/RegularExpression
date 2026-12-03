<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\OffsetCapture;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\ResultCount;
use EugeneErg\RegularExpression\ResultsCount;
use EugeneErg\RegularExpression\Strings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RegularExpressionTest extends TestCase
{
    /**
     * @throws RegularExpressionException
     */
    #[Test]
    public function fromPatternMirrorSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{test{2}/.}A');

        $this->assertEquals(
            new RegularExpression('{', 'test{2}/.', '}', RegularExpression::MODIFIER_MAPPING['A']),
            $actual,
        );
    }

    /**
     * @throws RegularExpressionException
     */
    #[Test]
    public function fromPatternSuccess(): void
    {
        $actual = RegularExpression::fromPattern('/test{2}\\/./A');

        $this->assertEquals(
            new RegularExpression('/', 'test{2}/.', '/', RegularExpression::MODIFIER_MAPPING['A']),
            $actual,
        );
    }

    /**
     * @throws RegularExpressionException
     */
    #[Test]
    public function fromPatternFail(): void
    {
        $this->expectException(RegularExpressionException::class);

        RegularExpression::fromPattern('invalid pattern');
    }

    #[Test]
    public function fromStringSuccess(): void
    {
        $actual = RegularExpression::fromString('/test{2}\\/./A');

        $this->assertEquals(new RegularExpression('{', '/test\\{2\\}\\\\/\\./A', '}'), $actual);
    }

    #[Test]
    public function toStringSuccess(): void
    {
        $actual = new RegularExpression('{', 'test{2}/.', '}', RegularExpression::MODIFIER_MAPPING['A']);

        $this->assertSame('{test{2}/.}A', (string) $actual);
    }

    #[Test]
    public function matchSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->match('test', 2);

        $this->assertEquals(['s'], $actual);
    }

    #[Test]
    public function matchOffsetCaptureSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->matchOffsetCapture('test', 2);

        $this->assertEquals([new OffsetCapture('s', 2)], $actual);
    }

    #[Test]
    public function matchAllSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->matchAll('test', 2);

        $this->assertEquals([['s', 't']], $actual);
    }

    #[Test]
    public function matchAllSuccessSetOrder(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->matchAll('test', 2, true);

        $this->assertEquals([['s'], ['t']], $actual);
    }

    #[Test]
    public function matchOffsetCaptureAllSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->matchOffsetCaptureAll('test', 2);

        $this->assertEquals([[new OffsetCapture('s', 2), new OffsetCapture('t', 3)]], $actual);
    }

    #[Test]
    public function matchOffsetCaptureAllSuccessSetOrder(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->matchOffsetCaptureAll('test', 2, true);

        $this->assertEquals([[new OffsetCapture('s', 2)], [new OffsetCapture('t', 3)]], $actual);
    }

    #[Test]
    public function replaceSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->replace('test', 'Q', 2);

        $this->assertEquals(new ResultCount(2, 'QQst'), $actual);
    }

    #[Test]
    public function replaceSuccessFilter(): void
    {
        $actual = RegularExpression::fromPattern('{^.$}')->replace('test', 'Q', 2, true);

        $this->assertNull($actual);
    }

    #[Test]
    public function replaceCallbackSuccess(): void
    {
        $step = 0;

        $actual = RegularExpression::fromPattern('{.}')
            ->replaceCallback(
                'test',
                function (array $match) use (&$step): string {
                    $this->assertEquals([['t', 'e'][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                2,
            );

        $this->assertEquals(new ResultCount(2, 'QQst'), $actual);
    }

    #[Test]
    public function replaceCallbackSuccessOffsetCapture(): void
    {
        $step = 0;

        $actual = RegularExpression::fromPattern('{.}')
            ->replaceCallback(
                'test',
                function (array $match) use (&$step): string {
                    $this->assertEquals([[new OffsetCapture('t', 0), new OffsetCapture('e', 1)][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                2,
                true,
            );

        $this->assertEquals(new ResultCount(2, 'QQst'), $actual);
    }

    #[Test]
    public function multiReplaceSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')
            ->multiReplace(new Strings('test'), 'Q', 2);

        $this->assertEquals(new ResultsCount(2, new Strings('QQst')), $actual);
    }

    #[Test]
    public function multiReplaceSuccessFilter(): void
    {
        $actual = RegularExpression::fromPattern('{^.$}')
            ->multiReplace(new Strings('test'), 'Q', 2, true);

        $this->assertEquals(new ResultsCount(0, new Strings()), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccess(): void
    {
        $step = 0;

        $actual = RegularExpression::fromPattern('{.}')
            ->multiReplaceCallback(
                new Strings('test'),
                function (array $match) use (&$step): string {
                    $this->assertEquals([['t', 'e'][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                2,
            );

        $this->assertEquals(new ResultsCount(2, new Strings('QQst')), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccessOffsetCapture(): void
    {
        $step = 0;

        $actual = RegularExpression::fromPattern('{.}')
            ->multiReplaceCallback(
                new Strings('test'),
                function (array $match) use (&$step): string {
                    $this->assertEquals([[new OffsetCapture('t', 0), new OffsetCapture('e', 1)][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                2,
                true,
            );

        $this->assertEquals(new ResultsCount(2, new Strings('QQst')), $actual);
    }

    #[Test]
    public function splitSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->split('test', 2);

        $this->assertEquals(['', 'est'], $actual);
    }

    #[Test]
    public function splitSuccessWithoutEmpty(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->split('test', 2, true);

        $this->assertEquals([], $actual);
    }

    #[Test]
    public function splitSuccessDelimiterCapture(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->split('test', 2, false, true);

        $this->assertEquals(['', 't', 'est'], $actual);
    }

    #[Test]
    public function splitSuccessWithoutEmptyDelimiterCapture(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->split('test', 2, true, true);

        $this->assertEquals(['t', 'e', 's', 't'], $actual);
    }

    #[Test]
    public function splitOffsetCaptureSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->splitOffsetCapture('test', 2);

        $this->assertEquals([new OffsetCapture('', 0), new OffsetCapture('est', 1)], $actual);
    }

    #[Test]
    public function splitOffsetCaptureSuccessWithoutEmpty(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->splitOffsetCapture('test', 2, true);

        $this->assertEquals([], $actual);
    }

    #[Test]
    public function splitOffsetCaptureSuccessDelimiterCapture(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->splitOffsetCapture('test', 2, false, true);

        $this->assertEquals([
            new OffsetCapture('', 0),
            new OffsetCapture('t', 0),
            new OffsetCapture('est', 1),
        ], $actual);
    }

    #[Test]
    public function splitOffsetCaptureSuccessWithoutEmptyDelimiterCapture(): void
    {
        $actual = RegularExpression::fromPattern('{(.)}')->splitOffsetCapture('test', 2, true, true);

        $this->assertEquals([
            new OffsetCapture('t', 0),
            new OffsetCapture('e', 1),
            new OffsetCapture('s', 2),
            new OffsetCapture('t', 3),
        ], $actual);
    }

    #[Test]
    public function grepSuccess(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->grep(new Strings('test'));

        $this->assertEquals(['test'], $actual);
    }

    #[Test]
    public function grepSuccessInvert(): void
    {
        $actual = RegularExpression::fromPattern('{.}')->grep(new Strings('test'), true);

        $this->assertEquals([], $actual);
    }

    #[Test]
    public function invalidPatternThrows(): void
    {
        $this->expectException(RegularExpressionException::class);

        new RegularExpression('/', 'a(', '/');
    }

    #[Test]
    public function delimiterIsEscapedOnlyWhereItIsNot(): void
    {
        // a/b\/c\\/d: a plain delimiter, an escaped one, and one after an escaped backslash
        $pattern = 'a/b\\/c\\\\/d';

        $this->assertSame('/a\\/b\\/c\\\\\\/d/', (string) new RegularExpression('/', $pattern, '/'));
    }

    #[Test]
    public function modifiers(): void
    {
        $actual = RegularExpression::fromPattern('/(a)(?<b>b)/nJSX');

        $this->assertSame('/(a)(?<b>b)/SXJn', (string) $actual);
        $this->assertSame(['ab', 'b' => 'b', 1 => 'b'], $actual->match('ab'));
    }

    #[Test]
    public function patternWithLineBreaks(): void
    {
        $actual = RegularExpression::fromPattern("/a # comment\n b/x");

        $this->assertSame("a # comment\n b", $actual->pattern);
    }
}
