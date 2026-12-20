<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_filter;
use function array_intersect;
use function file;
use function implode;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_split;
use function version_compare;

use const ARRAY_FILTER_USE_KEY;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_THROW_ON_ERROR;
use const PCRE_VERSION;
use const PREG_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

/**
 * RegularExpression::template() with patterns as values: a pattern made of patterns.
 *
 * @internal
 */
final class TemplateTest extends TestCase
{
    private const TESTDATA = __DIR__ . '/Fixtures/pcre2-testdata.jsonl';

    #[Test]
    public function aPatternGoesInAsAPartWithItsGroupsMoved(): void
    {
        $date = RegularExpression::fromPattern('/(\\d{4})-(\\d\\d)-\\2/');
        $time = RegularExpression::fromPattern('/(?<hour>\\d\\d):(\\d\\d)/i');
        $stamp = RegularExpression::template('^(T?){{date}}T{{time}}(Z?)\\1\\2$', ['date' => $date, 'time' => $time]);

        $this->assertSame('/^(T?)(\\d{4})-(\\d\\d)-\\g{3}T(?i:(?<hour>\\d\\d):(\\d\\d))(Z?)\\g{1}\\g{6}$/', (string) $stamp);
        $match = $stamp->match('2024-05-05T10:30ZZ');
        $this->assertNotNull($match);
        $this->assertSame('10', $match->group('hour'));
        $this->assertSame('Z', $match->group(6));
        $this->assertFalse($stamp->matches('2024-05-06T10:30ZZ'));
    }

    #[Test]
    #[DataProvider('provideAPartKeepsItsMeaningCases')]
    public function aPartKeepsItsMeaning(string $template, string $part, string $modifiers, string $expected): void
    {
        $this->assertSame($expected, (string) RegularExpression::template($template, ['p' => RegularExpression::fromPattern($part)], $modifiers));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideAPartKeepsItsMeaningCases(): iterable
    {
        yield 'a quantifier repeats the part whole' => ['^{{p}}+$', '/ab/', '', '/^(?:ab)+$/'];

        yield 'branches stay apart' => ['^{{p}}$', '/ab|c/', '', '/^(?:ab|c)$/'];

        yield 'an inline option stays inside' => ['{{p}}b', '/(?i)a/', '', '/(?:(?i)a)b/'];

        yield 'the template\'s options do not reach in' => ['{{p}}', '/a/', 'i', '/(?-i:a)/i'];

        yield 'nor its inline options' => ['(?s){{p}}.', '/./m', '', '/(?s)(?m-s:.)./'];

        yield 'the part\'s x mode stays its own' => ['a b {{p}}', "/c d # e\n/x", 'x', '/abcd/x'];

        yield 'white space of a part in a template of x mode' => ['a b {{p}}', '/c d/', 'x', '/ab(?-x:c\\ d)/x'];

        yield 'a delimiter in the part' => ['{{p}}', '#a/b#', '', '/a\\/b/'];

        yield 'calls and checks of recursion move' => ['(q){{p}}', '/(a)(?(R1)b)(?1)(?(1)c)/', '', '/(q)(a)(?(R2)b)(?2)(?(2)c)/'];

        yield 'a branch reset in the part' => ['(q){{p}}(e)\\2', '/(?|(c)|(d))\\1/', '', '/(q)(?|(c)|(d))\\g{2}(e)\\g{3}/'];

        yield 'names stay' => ['{{p}}\\k<n>', '/(?<n>a)(?&n)/', '', '/(?<n>a)(?&n)\\k<n>/'];

        yield 'a list of parts and text' => ['{{p}}', '/(a)\\1/', '', '/(a)\\g{1}/'];

        yield 'anchors stay' => ['x{{p}}', '/^\\d$/', '', '/x^\\d$/'];
    }

    #[Test]
    public function aListMayMixPartsAndText(): void
    {
        $regex = RegularExpression::template('{{x}}', ['x' => [RegularExpression::fromPattern('/(a)\\1/'), 'c.d', RegularExpression::fromPattern('/(b)\\1/')]]);

        $this->assertSame('/(?:(a)\\g{1}|c\\.d|(b)\\g{2})/', (string) $regex);
        $this->assertTrue($regex->matches('bb'));
        $this->assertTrue($regex->matches('c.d'));
        $this->assertFalse($regex->matches('cxd'));
    }

    #[Test]
    #[DataProvider('provideAPartThatCannotGoInThrowsCases')]
    public function aPartThatCannotGoInThrows(string $template, RegularExpression $part, string $modifiers, string $message): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage($message);

        RegularExpression::template($template, ['p' => $part], $modifiers);
    }

    /**
     * @return iterable<string, array{string, RegularExpression, string, string}>
     */
    public static function provideAPartThatCannotGoInThrowsCases(): iterable
    {
        yield 'in a class' => ['[{{p}}]', RegularExpression::fromPattern('/a/'), '', 'cannot go into a character class'];

        yield 'in \\Q…\\E' => ['\\Q{{p}}\\E', RegularExpression::fromPattern('/a/'), '', 'cannot go into a character class, \\Q…\\E'];

        yield 'in a branch reset' => ['(?|{{p}}|b)', RegularExpression::fromPattern('/(a)/'), '', 'branch reset'];

        yield 'calling the whole pattern' => ['{{p}}', RegularExpression::fromPattern('/a(?R)?b/'), '', '(?R)'];

        yield 'start options' => ['{{p}}', RegularExpression::fromPattern('/(*CRLF)a$/'), '', 'start options'];

        yield 'u on one side only' => ['{{p}}', RegularExpression::fromPattern('/a/u'), '', 'the u modifier'];

        yield 'D on one side only' => ['{{p}}', RegularExpression::fromPattern('/a$/'), 'D', 'the D modifier'];

        yield 'A on one side only' => ['{{p}}', RegularExpression::fromPattern('/a/A'), '', 'the A modifier'];

        yield 'a name twice' => ['{{p}}-{{p}}', RegularExpression::fromPattern('/(?<h>\\d)/'), '', 'The group name <h> is given twice'];

        yield 'the template refers to a group of a part by number' => ['{{p}}\\2', RegularExpression::fromPattern('/(a)(b)/'), '', 'refers to group 2'];
    }

    #[Test]
    public function aNameMayStandTwiceWhereTheTemplateAllowsIt(): void
    {
        $regex = RegularExpression::template('{{p}}-{{p}}', ['p' => RegularExpression::fromPattern('/(?<h>\\d)/')], 'J');

        $this->assertSame('2', $regex->match('1-2')?->group('h'));
    }

    #[Test]
    public function aNameTwiceWithinOnePartIsItsOwnAffair(): void
    {
        $regex = RegularExpression::template('x{{p}}', ['p' => RegularExpression::fromPattern('/(?J)(?<a>b)|(?<a>c)/')]);

        $this->assertTrue($regex->matches('xc'));
    }

    #[Test]
    public function prefixedRenamesTheGroupsAndTheReferencesToThem(): void
    {
        $regex = RegularExpression::fromPattern('/(?<x>a)(?(<x>)b)(?(R&x)c)\\k<x>(?&x)(?(DEFINE)(?<Rate>d))(?(<Rate>)e)/');

        $this->assertSame(
            '/(?<p_x>a)(?(<p_x>)b)(?(R&p_x)c)\\k<p_x>(?&p_x)(?(DEFINE)(?<p_Rate>d))(?(<p_Rate>)e)/',
            (string) $regex->prefixed('p_'),
        );

        $time = RegularExpression::fromPattern('/(?<h>\\d\\d)/');
        $span = RegularExpression::template('{{from}}-{{to}}', ['from' => $time->prefixed('from_'), 'to' => $time->prefixed('to_')]);
        $this->assertSame('12', $span->match('10-12')?->group('to_h'));
    }

    #[Test]
    public function aPrefixMustStartAName(): void
    {
        $this->expectException(RegularExpressionException::class);

        RegularExpression::fromPattern('/(?<a>b)/')->prefixed('1');
    }

    #[Test]
    public function aConditionOnAGroupWhoseNameStartsWithRStaysOne(): void
    {
        $this->assertSame('/(?<Rate>a)(?(<Rate>)b|c)/', (string) RegularExpression::fromPattern('/(?<Rate>a)(?(<Rate>)b|c)/')->normalize());
    }

    /**
     * Every pattern of PCRE2's tests, put into a template alone and after a group, matches what it
     * matched alone and captures what it captured, at the moved numbers.
     */
    #[Test]
    public function aPartMatchesWhatThePatternMatches(): void
    {
        $compared = 0;

        foreach ((array) file(self::TESTDATA, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
            /** @var array{pattern: array{t?: string}, flags: string, subjects: list<array{t?: string}>} $case */
            $case = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);

            try {
                $part = new RegularExpression($case['pattern']['t'] ?? '(*FAIL)', (string) preg_replace('/[^imsxUnDAJu]/', '', $case['flags']));
            } catch (Throwable) {
                continue;
            }

            // what (*COMMIT), (*PRUNE), (*SKIP) and (*THEN) do hangs on PCRE's start-of-match optimizations, which
            // anything before the part changes: /a?(?=b(*COMMIT)c|)d/ finds "d" in "bd", and with (*NO_START_OPT) not
            if (preg_match('{\\(\\*(?:COMMIT|PRUNE|SKIP|THEN)\\b}', $part->pattern) === 1) {
                continue;
            }

            // a call that gives back groups, (?1(2)), crashes the JIT of PCRE2 10.47–10.49 (GHSA-xp6h-2mfg-88g9)
            if (version_compare(PCRE_VERSION, '10.50', '<') && preg_match('{\\(\\?(?:R|[+-]?\\d++|&\\w++|P>\\w++)\\(}', $part->pattern) === 1) {
                continue;
            }

            $global = implode('', array_intersect(str_split('uDAJ'), str_split($part->modifiers))) . ($part->isUtf() && !str_contains($part->modifiers, 'u') ? 'u' : '');

            foreach (['{{p}}' => 0, '(?<before>(*FAIL))?{{p}}' => 1] as $template => $moved) {
                try {
                    $whole = RegularExpression::template($template, ['p' => $part], $global);
                } catch (RegularExpressionException) {
                    // (?R), start options: what cannot go in
                    continue;
                }

                foreach ($case['subjects'] as $subject) {
                    if (!is_string($subject['t'] ?? null)) {
                        continue;
                    }

                    $alone = @preg_match((string) $part, $subject['t'], $expected, PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL);
                    $inside = @preg_match((string) $whole, $subject['t'], $actual, PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL);

                    if ($alone === false || $inside === false) {
                        // a limit of the matcher, as for a call that loops
                        continue;
                    }

                    $numbered = [];

                    foreach (array_filter($actual, is_int(...), ARRAY_FILTER_USE_KEY) as $number => $group) {
                        if ($number === 0 || $number > $moved) {
                            $numbered[$number === 0 ? 0 : $number - $moved] = $group;
                        }
                    }

                    $this->assertSame([$alone, array_filter($expected, is_int(...), ARRAY_FILTER_USE_KEY)], [$inside, $numbered], $part . ' as ' . $whole . ' on ' . $subject['t']);
                    ++$compared;
                }
            }
        }

        $this->assertGreaterThan(5000, $compared);
    }
}
