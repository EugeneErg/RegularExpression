<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\MatchResult;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * @internal
 */
final class RegularExpressionsTest extends TestCase
{
    private static function cleanup(): RegularExpressions
    {
        return new RegularExpressions(new RegularExpression('\\s+'), new RegularExpression('^ | $'));
    }

    #[Test]
    public function appliesThePatternsOneAfterAnother(): void
    {
        $this->assertSame('a b', self::cleanup()->replace('  a   b  ', [' ', ''], count: $count));
        // three runs of spaces, then the two spaces at the ends
        $this->assertSame(5, $count);
    }

    #[Test]
    public function takesOneReplacementForAll(): void
    {
        $this->assertSame('_a_b_', self::cleanup()->replace('  a   b  ', '_'));
    }

    #[Test]
    public function mixesStringsAndCallbacks(): void
    {
        $patterns = new RegularExpressions(new RegularExpression('\\d+'), new RegularExpression('[a-z]+'));

        $this->assertSame(
            '<3>-AB',
            $patterns->replace('123-ab', [
                static fn (MatchResult $match): string => '<' . strlen($match->text()) . '>',
                static fn (MatchResult $match): string => strtoupper($match->text()),
            ]),
        );
        $this->assertSame('#-x', $patterns->replace('123-ab', ['#', 'x']));
    }

    #[Test]
    public function replacesInSeveralSubjects(): void
    {
        $this->assertSame(['k' => 'a  b', 'l' => 'c'], self::cleanup()->replace(['k' => ' a  b', 'l' => 'c '], [' ', ''], 1));
    }

    #[Test]
    public function wantsOneReplacementForEachPattern(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('2 replacements are needed, 1 are given.');

        self::cleanup()->replace('a', ['x']);
    }
}
