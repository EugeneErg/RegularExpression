<?php

declare(strict_types=1);

namespace Tests\Ecma262;

use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class TranslatorTest extends TestCase
{
    #[Test]
    #[DataProvider('provideWritesTheSamePatternInEcma262Cases')]
    public function writesTheSamePatternInEcma262(string $pcre, string $ecma): void
    {
        $this->assertSame($ecma, (new Translator())->fromPcre(RegularExpression::fromPattern($pcre))->pattern);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWritesTheSamePatternInEcma262Cases(): iterable
    {
        yield '$ lets a final line break through' => ['/^\\d+$/', '^\\d+(?=\\n?$)'];

        yield 'D' => ['/^\\d+$/D', '^\\d+$'];

        yield 'u makes \\d Unicode' => ['/^\\d+$/Du', '^\\p{Nd}+$'];

        yield 'i written out' => ['/^abc$/Di', '^[Aa][Bb][Cc]$'];

        yield 'k and s under iu' => ['/^ks$/Diu', "^[Kk\u{212A}][Ss\u{17F}]$"];

        yield 'm' => ['/^a$/m', '(?:^|(?<=\\n)(?!$))a(?=\\n|$)'];

        yield '\\A \\z \\Z' => ['/\\Aa\\z|b\\Z/', '^a$|b(?=\\n?$)'];

        yield 'a class as written' => ['/^[A-Z0-9-]+$/D', '^[A-Z0-9\\-]+$'];

        yield 'a negated class as written' => ['/[^a-z.]/u', '[^a-z.]'];

        yield 'dot' => ['/a.b/u', 'a[^\\n]b'];

        yield 'dot with s' => ['/a.b/su', 'a[\\s\\S]b'];

        yield 'possessive' => ['/a++b/', '(?=(a+))\\1b'];

        yield 'atomic group, groups after it renumbered' => ['/(?>a|ab)(c)\\1/', '(?=(a|ab))\\1(c)\\2'];

        yield 'named backreference' => ['/(?<y>\\d{4})-\\k<y>/', '(?<y>\\d{4})-\\k<y>'];

        yield 'ungreedy' => ['/a+?b*/U', 'a+b*?'];

        yield 'anchored' => ['/a|b/A', '^(?:a|b)'];

        yield 'quoted' => ['/\\Qa.b\\E+/', 'a\\.b+'];

        yield 'fail' => ['/a(*FAIL)|b/', 'a(?!)|b'];

        yield 'atomic \\R' => ['/\\R/u', '(?:\\r\\n|(?!\\r\\n)[\\n-\\r\\u0085\\u2028\\u2029])'];

        yield 'beyond U+FFFF' => ['/\\x{1F600}/u', '\\u{1F600}'];

        yield 'a repeated assertion' => ['/a(?=b)*c(?!d)+/', 'ac(?!d)'];

        yield 'a backreference, then a digit' => ['/(a)\\1 0/x', '(a)\\1(?:)0'];

        yield 'x' => ["/a b # c\n/x", 'ab'];
    }

    #[Test]
    public function writesUnicodeWordCharactersAsProperties(): void
    {
        $pattern = (new Translator())->fromPcre(RegularExpression::fromPattern('/^[\\w.-]+$/Du'))->pattern;

        // \p{L}\p{N}_ in PCRE2 10.42; 10.43 adds the non-spacing marks and the connector punctuation
        $this->assertMatchesRegularExpression('{^\\^\\[\\\\p\\{L\\}(?:\\\\p\\{\\w+\\}|\\\\-|\\.|_)+\\]\\+\\$$}', $pattern);
    }

    #[Test]
    public function saysWhatTheTranslationNeeds(): void
    {
        $translator = new Translator();
        $plain = $translator->fromPcre(RegularExpression::fromPattern('/^[a-z]+$/D'));
        $unicode = $translator->fromPcre(RegularExpression::fromPattern('/^\\w+$/um'));

        $this->assertFalse($plain->unicodeOnly);
        $this->assertFalse($plain->needsLookbehind);
        $this->assertFalse($plain->assumedUtf8);
        $this->assertTrue($unicode->unicodeOnly);
        $this->assertTrue($unicode->needsLookbehind);
    }

    #[Test]
    public function refusesEveryConstructWithoutEquivalentAtOnce(): void
    {
        $issues = $this->issues('/(a)(?R)|(?(1)a)|\\G|\\K|(?C1)|(*SKIP)|(?|(b))|(a)?\\1|(?i)(c)\\3/u');

        $this->assertSame([
            [3, 4, '(?R)', IssueKind::Recursion],
            [8, 7, '(?(1)a)', IssueKind::Conditional],
            [16, 2, '\\G', IssueKind::MatchStart],
            [19, 2, '\\K', IssueKind::Keep],
            [22, 5, '(?C1)', IssueKind::Callout],
            [28, 7, '(*SKIP)', IssueKind::BacktrackingVerb],
            [36, 7, '(?|(b))', IssueKind::BranchReset],
            [48, 2, '\\1', IssueKind::UnsetBackreference],
            [58, 2, '\\3', IssueKind::CaselessBackreference],
        ], array_map(static fn (Issue $issue): array => [$issue->offset, $issue->length, $issue->construct, $issue->kind], $issues));
        $this->assertSame([IssueKind::Grapheme, IssueKind::SingleByte], array_map(static fn (Issue $issue): IssueKind => $issue->kind, $this->issues('/\\X\\C/')));
    }

    #[Test]
    public function countsOffsetsInCharacters(): void
    {
        $issues = $this->issues('/жж(?R)/u');

        $this->assertSame([2, 4, '(?R)'], [$issues[0]->offset, $issues[0]->length, $issues[0]->construct]);
    }

    #[Test]
    public function refusesWhatReadsBytesWithoutU(): void
    {
        $issues = $this->issues('/^.é[^a]$/');

        $this->assertSame([
            [1, 1, '.', IssueKind::ByteSemantics],
            [2, 2, 'é', IssueKind::Bytes],
            [4, 4, '[^a]', IssueKind::ByteSemantics],
        ], array_map(static fn (Issue $issue): array => [$issue->offset, $issue->length, $issue->construct, $issue->kind], $issues));
    }

    #[Test]
    public function readsAPatternWithoutUAsUtf8WhenAsked(): void
    {
        $translation = (new Translator(assumeUtf8: true))->fromPcre(RegularExpression::fromPattern('/^.é$/D'));

        $this->assertSame('^[^\\n]é$', $translation->pattern);
        $this->assertTrue($translation->assumedUtf8);
    }

    #[Test]
    public function refusesWhatALookbehindReadsBackwards(): void
    {
        foreach (['/(?<=(?>a))d/', '/(?<=b{2}+)d/', '/(?<=(c))\\1/'] as $pattern) {
            $this->assertSame([IssueKind::Lookbehind], array_map(static fn (Issue $issue): IssueKind => $issue->kind, $this->issues($pattern)), $pattern);
        }
    }

    #[Test]
    public function readsUtfWithoutUnicodeClasses(): void
    {
        $translate = static fn (string $pattern): string => (new Translator())->fromPcre(RegularExpression::fromPattern($pattern))->pattern;

        // (*UTF) alone reads characters, but \\d, \\w and \\b stay ASCII; u is (*UTF)(*UCP)
        $this->assertSame('^\\d\\b$', $translate('/(*UTF)^\\d\\b$/D'));
        $this->assertSame($translate('/^\\d\\b$/Du'), $translate('/(*UTF)(*UCP)^\\d\\b$/D'));
    }

    #[Test]
    public function translatesACaselessBackreferenceToWhatHasNoCase(): void
    {
        $this->assertSame('(["\'])[Aa]\\1', (new Translator())->fromPcre(RegularExpression::fromPattern('/(["\'])a\\1/i'))->pattern);
    }

    #[Test]
    public function refusesStartOptionsThatChangeTheMatch(): void
    {
        $this->assertSame([IssueKind::StartOption, IssueKind::StartOption], array_map(
            static fn (Issue $issue): IssueKind => $issue->kind,
            $this->issues('/(*UTF)(*CRLF)(*NO_JIT)(*NOTEMPTY)a/'),
        ));
        $this->assertSame('(?:\\r\\n|(?!\\r\\n)[\\n\\r])', (new Translator())->fromPcre(RegularExpression::fromPattern('/(*BSR_ANYCRLF)\\R/'))->pattern);
    }

    #[Test]
    public function writesPlainLettersInModifierGroupsWhenAsked(): void
    {
        $this->assertSame(
            "(?i:ab)[Kk\u{212A}]\\p{Nd}",
            (new Translator(modifiers: true))->fromPcre(RegularExpression::fromPattern('/abk\\d/iu'))->pattern,
        );
    }

    #[Test]
    public function isARegularExpressionException(): void
    {
        $this->expectException(RegularExpressionException::class);
        $this->expectExceptionMessage('/(?R)/ has no ECMA-262 equivalent: (?R) at 0: ECMA-262 has no recursion or subroutine calls.');
        (new Translator())->fromPcre(RegularExpression::fromPattern('/(?R)/'));
    }

    /**
     * @return list<Issue>
     */
    private function issues(string $pattern): array
    {
        try {
            (new Translator())->fromPcre(RegularExpression::fromPattern($pattern));
        } catch (UntranslatableException $exception) {
            return $exception->issues;
        }

        self::fail($pattern . ' was translated');
    }
}
