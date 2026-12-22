<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Capture;
use EugeneErg\RegularExpression\MatchResult;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RegularExpressionTest extends TestCase
{
    protected function tearDown(): void
    {
        ini_restore('pcre.backtrack_limit');
        ini_restore('pcre.jit');
    }

    #[Test]
    public function readsWhiteSpaceAroundAPatternAsPhpDoes(): void
    {
        $this->assertSame('/a b/xi', (string) RegularExpression::fromPattern("\n\t /a b/x\n i"));
        $this->assertSame('{a}', (string) RegularExpression::fromPattern("\v{a}\r\n"));
    }

    #[Test]
    public function readsAPatternWithMirroredDelimiters(): void
    {
        $regex = RegularExpression::fromPattern('{test{2}/.}A');

        $this->assertSame('test{2}/.', $regex->pattern);
        $this->assertSame('A', $regex->modifiers);
        $this->assertSame('{', $regex->openDelimiter);
        $this->assertSame('}', $regex->closeDelimiter);
        $this->assertSame('{test{2}/.}A', (string) $regex);
    }

    #[Test]
    public function readsAPatternWithEscapedDelimiters(): void
    {
        $regex = RegularExpression::fromPattern('/test{2}\\/./A');

        $this->assertSame('test{2}/.', $regex->pattern);
        $this->assertSame('/test{2}\\/./A', (string) $regex);
    }

    #[Test]
    public function readsAPatternWithLineBreaks(): void
    {
        $regex = RegularExpression::fromPattern("/a # comment\n b/x");

        $this->assertSame("a # comment\n b", $regex->pattern);
        $this->assertSame('x', $regex->modifiers);
    }

    #[Test]
    public function keepsModifiers(): void
    {
        $this->assertSame('/(a)(?<b>b)/nJSX', (string) RegularExpression::fromPattern('/(a)(?<b>b)/nJSX'));
    }

    #[Test]
    public function escapesTheDelimiterOnlyWhereItIsNot(): void
    {
        // a/b\/c\\/d: the first and the last slash need a backslash, the second has one
        $this->assertSame('/a\\/b\\/c\\\\\\/d/', (string) new RegularExpression('a/b\\/c\\\\/d'));
    }

    #[Test]
    public function aLiteralMatchesExactlyItsText(): void
    {
        $regex = RegularExpression::literal('a.b/c(d)', 'i');

        $this->assertTrue($regex->matches('xA.B/C(D)x'));
        $this->assertFalse($regex->matches('axb/c(d)'));
    }

    #[Test]
    public function changesModifiers(): void
    {
        $regex = new RegularExpression('abc');

        $this->assertFalse($regex->matches('ABC'));
        $this->assertTrue($regex->withModifiers('i')->matches('ABC'));
    }

    /**
     * @param callable(): mixed $make
     */
    #[Test]
    #[DataProvider('provideRefusesAPatternThatDoesNotCompileCases')]
    public function refusesAPatternThatDoesNotCompile(callable $make): void
    {
        $this->expectException(RegularExpressionException::class);

        $make();
    }

    /**
     * @return iterable<string, array{callable(): mixed}>
     */
    public static function provideRefusesAPatternThatDoesNotCompileCases(): iterable
    {
        yield 'no delimiters' => [static fn (): RegularExpression => RegularExpression::fromPattern('invalid pattern')];

        yield 'unclosed group' => [static fn (): RegularExpression => new RegularExpression('a(')];

        yield 'unknown modifier' => [static fn (): RegularExpression => new RegularExpression('a', 'iq')];
    }

    #[Test]
    public function matchesGroupsByNumberAndName(): void
    {
        $match = RegularExpression::fromPattern('/(?<year>\\d{4})-(\\d\\d)?(x)?/')->match('on 2024-05!');

        $this->assertInstanceOf(MatchResult::class, $match);
        $this->assertSame('2024-05', $match->text());
        $this->assertSame('2024-05', (string) $match);
        $this->assertSame(3, $match->offset());
        $this->assertSame('2024', $match->group('year'));
        $this->assertSame('2024', $match->group(1));
        $this->assertSame('05', $match->group(2));
        $this->assertEquals(new Capture('05', 8), $match->capture(2));
        $this->assertFalse($match->has(3));
        $this->assertNull($match->group(3));
        $this->assertSame([0 => '2024-05', 'year' => '2024', 1 => '2024', 2 => '05'], $match->groups());
    }

    #[Test]
    public function aGroupThatDidNotTakePartIsMissing(): void
    {
        $match = RegularExpression::fromPattern('/(a)?b/')->match('b');

        $this->assertNotNull($match);
        $this->assertFalse($match->has(1));
        $this->assertSame([0 => 'b'], $match->groups());
    }

    #[Test]
    public function aGroupThatMatchedNothingIsThere(): void
    {
        $match = RegularExpression::fromPattern('/(a*)b/')->match('b');

        $this->assertNotNull($match);
        $this->assertTrue($match->has(1));
        $this->assertSame('', $match->group(1));
    }

    #[Test]
    public function noMatchIsNull(): void
    {
        $regex = new RegularExpression('\\d');

        $this->assertNull($regex->match('abc'));
        $this->assertFalse($regex->matches('abc'));
        $this->assertSame([], $regex->matchAll('abc'));
    }

    #[Test]
    public function matchesFromAnOffset(): void
    {
        $regex = new RegularExpression('.');

        $this->assertSame('s', $regex->match('test', 2)?->text());
        $this->assertSame(
            [['s', 2], ['t', 3]],
            array_map(static fn (MatchResult $match): array => [$match->text(), $match->offset()], $regex->matchAll('test', 2)),
        );
    }

    #[Test]
    public function replacesWithAString(): void
    {
        $regex = new RegularExpression('(\\d+)-(\\d+)');

        $this->assertSame('a 2-1 b 4-3', $regex->replace('a 1-2 b 3-4', '$2-$1', count: $count));
        $this->assertSame(2, $count);
        $this->assertSame('a 2-1 b 3-4', $regex->replace('a 1-2 b 3-4', '$2-$1', 1, $count));
        $this->assertSame(1, $count);
    }

    #[Test]
    public function replacesWithACallback(): void
    {
        $result = (new RegularExpression('(?<n>\\d)'))->replace(
            'a1b2',
            static fn (MatchResult $match): string => '[' . $match->group('n') . '@' . $match->offset() . ']',
            count: $count,
        );

        $this->assertSame('a[1@1]b[2@3]', $result);
        $this->assertSame(2, $count);
    }

    #[Test]
    public function replacesInSeveralSubjectsKeepingTheirKeys(): void
    {
        $this->assertSame(
            ['x' => 'Q', 'y' => 'bb'],
            (new RegularExpression('^a$'))->replace(['x' => 'a', 'y' => 'bb'], 'Q'),
        );
    }

    #[Test]
    public function filtersSubjects(): void
    {
        $regex = new RegularExpression('^\\d+$');

        $this->assertSame([0 => '12', 2 => '3'], $regex->filter(['12', 'ab', '3']));
        $this->assertSame([1 => 'ab'], $regex->filter(['12', 'ab', '3'], invert: true));
    }

    #[Test]
    public function splits(): void
    {
        $regex = new RegularExpression('(,)');

        $this->assertSame(['a', 'b', '', 'c'], $regex->split('a,b,,c'));
        $this->assertSame(['a', 'b,,c'], $regex->split('a,b,,c', 2));
        $this->assertSame(['a', 'b', 'c'], $regex->split('a,b,,c', withoutEmpty: true));
        $this->assertSame(['a', ',', 'b'], $regex->split('a,b', withDelimiters: true));
        $this->assertEquals(
            [new Capture('a', 0), new Capture('b', 2), new Capture('c', 5)],
            $regex->splitWithOffsets('a,b,,c', withoutEmpty: true),
        );
    }

    /**
     * A failure is never taken for "no match": the backtrack limit is reached here.
     *
     * @param callable(RegularExpression, string): mixed $call
     */
    #[Test]
    #[DataProvider('provideThrowsWhenPcreFailsCases')]
    public function throwsWhenPcreFails(callable $call): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1000');

        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');

        $call(new RegularExpression('(?:\\D+|<\\d+>)*[!?]'), 'foobar foobar foobar foobar');
    }

    /**
     * @return iterable<string, array{callable(RegularExpression, string): mixed}>
     */
    public static function provideThrowsWhenPcreFailsCases(): iterable
    {
        yield 'matches' => [static fn (RegularExpression $regex, string $subject): bool => $regex->matches($subject)];

        yield 'match' => [static fn (RegularExpression $regex, string $subject): MatchResult|null => $regex->match($subject)];

        yield 'matchAll' => [static fn (RegularExpression $regex, string $subject): array => $regex->matchAll($subject)];

        yield 'replace' => [static fn (RegularExpression $regex, string $subject): string => $regex->replace($subject, 'x')];

        yield 'replace with a callback' => [static fn (RegularExpression $regex, string $subject): string => $regex->replace($subject, static fn (): string => 'x')];

        yield 'filter' => [static fn (RegularExpression $regex, string $subject): array => $regex->filter([$subject])];

        yield 'split' => [static fn (RegularExpression $regex, string $subject): array => $regex->split($subject)];
    }

    #[Test]
    public function throwsOnBrokenUtf8(): void
    {
        $this->expectException(RegularExpressionException::class);

        (new RegularExpression('.', 'u'))->match("\xff");
    }

    #[Test]
    public function isJsonSerializable(): void
    {
        $this->assertSame('"\\/a\\/i"', json_encode(new RegularExpression('a', 'i')));
    }

    #[Test]
    public function aTemplateMatchesValuesAsText(): void
    {
        $regex = RegularExpression::template('^{{user}}@{{domain}}$', ['user' => 'a.b+c', 'domain' => 'example.com']);

        $this->assertSame('/^a\\.b\\+c@example\\.com$/', (string) $regex);
        $this->assertTrue($regex->matches('a.b+c@example.com'));
        $this->assertFalse($regex->matches('aXbbc@example.com'));
    }

    #[Test]
    #[DataProvider('provideAValueCannotChangeThePatternCases')]
    public function aValueCannotChangeThePattern(string $value): void
    {
        foreach (['', 'x', 'xx'] as $modifiers) {
            $whole = RegularExpression::template('^{{value}}$', ['value' => $value], $modifiers . 's');

            $this->assertTrue($whole->matches($value), $modifiers);
            $this->assertFalse($whole->matches($value . 'x'), $modifiers);

            // in a class every character of the value is just a member
            $class = RegularExpression::template('^[{{value}}]+$', ['value' => $value], $modifiers . 's');
            $this->assertTrue($class->matches($value), $modifiers);
            $this->assertFalse($class->matches('Q'), $modifiers);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAValueCannotChangeThePatternCases(): iterable
    {
        yield 'a group' => ['(a|'];

        yield 'a quantifier' => ['.*'];

        yield 'the delimiter' => ['a/b'];

        yield 'a comment in x mode' => ['a # b'];

        yield 'white space in x mode' => ["a b\tc\nd"];

        yield 'a class' => [']^-['];

        yield 'a backslash at the end' => ['a\\'];

        yield 'a null byte' => ["a\0b"];

        yield 'a placeholder' => ['{{other}}'];
    }

    #[Test]
    public function aListIsAnyOneOfItsValues(): void
    {
        $regex = RegularExpression::template('\\b{{word}}\\b', ['word' => ['cat', 'c.t', 2]], 'i');

        $this->assertSame('/\\b(?:cat|c\\.t|2)\\b/i', (string) $regex);
        $this->assertTrue($regex->matches('a CAT here'));
        $this->assertTrue($regex->matches('c.t'));
        $this->assertFalse($regex->matches('cut'));
        $this->assertFalse(RegularExpression::template('{{word}}', ['word' => []])->matches('anything'));
    }

    #[Test]
    public function escapedBracesAreNoPlaceholder(): void
    {
        $regex = RegularExpression::template('\\{{a}}-\\\\{{a}}', ['a' => 'x']);

        $this->assertSame('/\\{{a}}-\\\\x/', (string) $regex);
        $this->assertTrue($regex->matches('{{a}}-\\x'));
    }

    #[Test]
    public function aMissingValueThrows(): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('No value for {{user}}.');

        RegularExpression::template('{{user}}@{{domain}}', ['domain' => 'x']);
    }

    #[Test]
    public function anUnusedValueThrows(): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('No placeholder for usr.');

        RegularExpression::template('{{user}}', ['user' => 'a', 'usr' => 'b']);
    }

    #[Test]
    public function aLiteralWorksInExtendedMode(): void
    {
        $regex = RegularExpression::literal('a b # c', 'x');

        $this->assertTrue($regex->matches('a b # c'));
        $this->assertFalse($regex->matches('abc'));
    }
}
