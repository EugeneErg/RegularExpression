<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Callables;
use EugeneErg\RegularExpression\OffsetCapture;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressions;
use EugeneErg\RegularExpression\ResultCount;
use EugeneErg\RegularExpression\ResultsCount;
use EugeneErg\RegularExpression\Strings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RegularExpressionsTest extends TestCase
{
    #[Test]
    public function replaceSuccess(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replace('test', '$1Q', 2);

        $this->assertEquals(new ResultCount(4, 'QQsQ'), $actual);
    }

    #[Test]
    public function replaceSuccessReplacements(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replace('test', new Strings('$1Q'), 2);

        $this->assertEquals(new ResultCount(4, ''), $actual);
    }

    #[Test]
    public function replaceSuccessFilterReplacements(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replace('test', new Strings('$1Q'), 2, true);

        $this->assertEquals(new ResultCount(4, ''), $actual);
    }

    #[Test]
    public function replaceCallbackSuccess(): void
    {
        $step = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replaceCallback(
            'test',
            function (array $match) use (&$step): string {
                $this->assertEquals([['t'], ['e'], ['QQ', 'Q'], ['st', 's']][$step], $match);
                ++$step;

                return 'Q';
            },
            2,
        );

        $this->assertEquals(new ResultCount(4, 'QQ'), $actual);
    }

    #[Test]
    public function replaceCallbackSuccessReplacements(): void
    {
        $step = 0;
        $second = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replaceCallback(
            'test',
            new Callables(
                function (array $match) use (&$step): string {
                    $this->assertEquals([['t'], ['e']][$step], $match);
                    ++$step;

                    return 'Q';
                },
                function (array $match) use (&$second): string {
                    $this->assertEquals([['QQ', 'Q'], ['st', 's']][$second], $match);
                    ++$second;

                    return 'Z';
                },
            ),
            2,
        );

        $this->assertEquals(new ResultCount(4, 'ZZ'), $actual);
    }

    #[Test]
    public function replaceCallbackSuccessOffsetCapture(): void
    {
        $step = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replaceCallback(
            'test',
            function (array $match) use (&$step): string {
                $this->assertEquals([
                    [new OffsetCapture('t', 0)],
                    [new OffsetCapture('e', 1)],
                    [new OffsetCapture('QQ', 0), new OffsetCapture('Q', 0)],
                    [new OffsetCapture('st', 2), new OffsetCapture('s', 2)],
                ][$step], $match);
                ++$step;

                return 'Q';
            },
            2,
            true,
        );

        $this->assertEquals(new ResultCount(4, 'QQ'), $actual);
    }

    #[Test]
    public function replaceCallbackSuccessOffsetCaptureReplacements(): void
    {
        $step = 0;
        $second = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->replaceCallback(
            'test',
            new Callables(
                function (array $match) use (&$step): string {
                    $this->assertEquals([
                        [new OffsetCapture('t', 0)],
                        [new OffsetCapture('e', 1)],
                    ][$step], $match);
                    ++$step;

                    return 'Q';
                },
                function (array $match) use (&$second): string {
                    $this->assertEquals([
                        [new OffsetCapture('QQ', 0), new OffsetCapture('Q', 0)],
                        [new OffsetCapture('st', 2), new OffsetCapture('s', 2)],
                    ][$second], $match);
                    ++$second;

                    return 'Z';
                },
            ),
            2,
            true,
        );

        $this->assertEquals(new ResultCount(4, 'ZZ'), $actual);
    }

    #[Test]
    public function multiReplaceSuccess(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplace(new Strings('test'), 'Q', 4);

        $this->assertEquals(new ResultsCount(6, new Strings('QQ')), $actual);
    }

    #[Test]
    public function multiReplaceSuccessReplacements(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplace(new Strings('test'), new Strings('Q'), 4);

        $this->assertEquals(new ResultsCount(6, new Strings('')), $actual);
    }

    #[Test]
    public function multiReplaceSuccessFilter(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplace(new Strings('test'), 'Q', 2, true);

        $this->assertEquals(new ResultsCount(4, new Strings('QQ')), $actual);
    }

    #[Test]
    public function multiReplaceSuccessFilterReplacements(): void
    {
        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplace(new Strings('test'), new Strings('Q'), 2, true);

        $this->assertEquals(new ResultsCount(4, new Strings('')), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccess(): void
    {
        $step = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplaceCallback(
            new Strings('test'),
            function (array $match) use (&$step): string {
                $this->assertEquals([['t'], ['e'], ['QQ', 'Q'], ['st', 's']][$step], $match);
                ++$step;

                return 'Q';
            },
            2,
        );

        $this->assertEquals(new ResultsCount(4, new Strings('QQ')), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccessReplacements(): void
    {
        $step = 0;
        $second = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplaceCallback(
            new Strings('test'),
            new Callables(
                function (array $match) use (&$step): string {
                    $this->assertEquals([['t', 'e'][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                function (array $match) use (&$second): string {
                    $this->assertEquals([['QQ', 'Q'], ['st', 's']][$second], $match);
                    ++$second;

                    return 'Z';
                },
            ),
            2,
        );

        $this->assertEquals(new ResultsCount(4, new Strings('ZZ')), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccessOffsetCapture(): void
    {
        $step = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplaceCallback(
            new Strings('test'),
            function (array $match) use (&$step): string {
                $this->assertEquals([
                    [new OffsetCapture('t', 0)],
                    [new OffsetCapture('e', 1)],
                    [new OffsetCapture('QQ', 0), new OffsetCapture('Q', 0)],
                    [new OffsetCapture('st', 2), new OffsetCapture('s', 2)],
                ][$step], $match);
                ++$step;

                return 'Q';
            },
            2,
            true,
        );

        $this->assertEquals(new ResultsCount(4, new Strings('QQ')), $actual);
    }

    #[Test]
    public function multiReplaceCallbackSuccessOffsetCaptureReplacements(): void
    {
        $step = 0;
        $second = 0;

        $actual = (new RegularExpressions(
            RegularExpression::fromPattern('{.}'),
            RegularExpression::fromPattern('{(.).}'),
        ))->multiReplaceCallback(
            new Strings('test'),
            new Callables(
                // fn (): int => 12,
                function (array $match) use (&$step): string {
                    $this->assertEquals([[new OffsetCapture('t', 0), new OffsetCapture('e', 1)][$step]], $match);
                    ++$step;

                    return 'Q';
                },
                function (array $match) use (&$second): string {
                    $this->assertEquals([
                        [new OffsetCapture('QQ', 0), new OffsetCapture('Q', 0)],
                        [new OffsetCapture('st', 2), new OffsetCapture('s', 2)],
                    ][$second], $match);
                    ++$second;

                    return 'Z';
                },
            ),
            2,
            true,
        );

        $this->assertEquals(new ResultsCount(4, new Strings('ZZ')), $actual);
    }
}
