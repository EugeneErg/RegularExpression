<?php

declare(strict_types=1);

namespace Tests\Ecma262;

use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\InvalidPatternException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ToPcreTest extends TestCase
{
    #[Test]
    #[DataProvider('provideWritesTheSamePatternInPcreCases')]
    public function writesTheSamePatternInPcre(string $ecma, string $flags, string $pcre): void
    {
        $this->assertSame($pcre, (string) (new Translator())->toPcre($ecma, $flags));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideWritesTheSamePatternInPcreCases(): iterable
    {
        yield '\\d is ASCII' => ['^\\d+$', 'u', '/^[0-9]+$/Du'];

        yield '\\w and i' => ['^\\w+$', 'iu', "/^[0-9A-Z_a-z\u{17F}\u{212A}]+$/Du"];

        yield 'i without u leaves the Kelvin sign out' => ['k', 'i', '/[Kk]/Du'];

        yield 'dot' => ['a.b', 'u', '/a[^\\n\\r\\x{2028}\\x{2029}]b/Du'];

        yield 'dot with s' => ['a.b', 'su', '/a(?s:.)b/Du'];

        yield 'm' => ['^a$', 'mu', '/(?:^|(?<=[\\n\\r\\x{2028}\\x{2029}]))a(?=[\\n\\r\\x{2028}\\x{2029}]|$)/Du'];

        yield 'a backreference to a group not set matches nothing' => ['(a)?b\\1', 'u', '/(a)?b(?(1)\\g{1})/Du'];

        yield 'named' => ['(?<y>\\d{4})-\\k<y>', 'u', '/(?<y>[0-9]{4})-(?(<y>)\\k<y>)/Du'];

        yield 'a property' => ['\\p{Script=Greek}+', 'u', '/\\p{sc:Greek}+/Du'];

        yield 'a character beyond U+FFFF' => ['\\u{1F600}|\\uD83D\\uDE00', 'u', '/😀|😀/Du'];

        yield 'modifiers' => ['(?i:ab)c', 'u', '/(?:[Aa][Bb])c/Du'];

        yield 'sticky' => ['a', 'y', '/a/DuA'];

        yield 'lookbehind' => ['(?<=ab|c)d', 'u', '/(?<=ab|c)d/Du'];

        yield 'a repeated lookahead, without u' => ['(?=a)*b', '', '/b/Du'];

        yield 'names in two branches' => ['(?<n>a)|(?<n>b)', 'u', '/(?J)(?<n>a)|(?<n>b)/Du'];
    }

    #[Test]
    public function writesTheCasesOfAPropertyUnderI(): void
    {
        $pcre = (new Translator())->toPcre('^\\p{Lu}$', 'iu');

        $this->assertTrue($pcre->matches('a'));
        $this->assertFalse($pcre->matches('1'));
    }

    #[Test]
    #[DataProvider('provideRefusesWhatRegExpRefusesCases')]
    public function refusesWhatRegExpRefuses(string $ecma, string $flags): void
    {
        $this->expectException(InvalidPatternException::class);
        (new Translator())->toPcre($ecma, $flags);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusesWhatRegExpRefusesCases(): iterable
    {
        yield 'a lone {' => ['a{', 'u'];

        yield 'nothing to repeat' => ['*a', 'u'];

        yield 'a group not closed' => ['(a', 'u'];

        yield 'a backreference to no group' => ['\\2(a)', 'u'];

        yield 'a name twice in one branch' => ['(?<a>x)(?<a>y)', 'u'];

        yield 'no such property' => ['\\p{Nope}', 'u'];

        yield 'a range out of order' => ['[z-a]', 'u'];

        yield 'a repeated lookbehind' => ['(?<=a)*', ''];

        yield 'no such flag' => ['a', 'x'];

        yield 'u and v' => ['a', 'uv'];
    }

    #[Test]
    public function refusesWhatPcreCannotDoAtOnce(): void
    {
        $this->assertSame(
            [[10, 2, '\\1', IssueKind::RepeatedBackreference], [13, 7, '(?<=a+)', IssueKind::Lookbehind], [22, 7, '(?<é>d)', IssueKind::GroupName]],
            array_map(static fn (Issue $issue): array => [$issue->offset, $issue->length, $issue->construct, $issue->kind], $this->issues('(?:(a)|b)+\\1|(?<=a+)c|(?<é>d)', 'u')),
        );
    }

    #[Test]
    public function saysWhenPcreCannotCompileIt(): void
    {
        $this->assertSame([[0, 9, IssueKind::Limit]], array_map(
            static fn (Issue $issue): array => [$issue->offset, $issue->length, $issue->kind],
            $this->issues('x{100000}', 'u'),
        ));
    }

    #[Test]
    public function refusesWhatTakesHalfACharacterWithoutU(): void
    {
        $this->assertSame(
            [IssueKind::CodeUnits, IssueKind::CodeUnits, IssueKind::LegacySyntax],
            array_map(static fn (Issue $issue): IssueKind => $issue->kind, $this->issues('.[^a]\\10', '')),
        );
        $this->assertSame([IssueKind::UnicodeSets], array_map(static fn (Issue $issue): IssueKind => $issue->kind, $this->issues('[[a]&&[ab]]', 'v')));
    }

    /**
     * @return list<Issue>
     */
    private function issues(string $ecma, string $flags): array
    {
        try {
            (new Translator())->toPcre($ecma, $flags);
        } catch (UntranslatableException $exception) {
            return $exception->issues;
        }

        self::fail('/' . $ecma . '/' . $flags . ' was translated');
    }
}
