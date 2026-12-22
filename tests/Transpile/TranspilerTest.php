<?php

declare(strict_types=1);

namespace Tests\Transpile;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PCRE_VERSION;

/**
 * @internal
 */
final class TranspilerTest extends TestCase
{
    #[Test]
    #[DataProvider('provideWritesCases')]
    public function writes(string $pattern, Dialect $dialect, string $expected): void
    {
        $this->assertSame($expected, (new Transpiler())->transpile(RegularExpression::fromPattern($pattern), $dialect)->pattern);
    }

    /**
     * @return iterable<string, array{string, Dialect, string}>
     */
    public static function provideWritesCases(): iterable
    {
        yield 'ASCII digits' => ['/^\\d+$/D', Dialect::Python, '^[0-9]+\\Z'];

        yield 'Unicode ones' => ['/^\\d+$/Du', Dialect::Python, '^\\d+\\Z'];

        yield 'ASCII ones in Go' => ['/^\\d+$/D', Dialect::Go, '^\\d+\\z'];

        yield 'Unicode ones in Go' => ['/^\\d+$/Du', Dialect::Go, '^\\p{Nd}+\\z'];

        yield 'ASCII ones in Rust' => ['/^\\d+$/D', Dialect::Rust, '^[0-9]+\\z'];

        yield '$ in Python lets a line break through too' => ['/a$/', Dialect::Python, 'a$'];

        yield '$ at the end' => ['/a$|(b$)/', Dialect::Go, 'a\\n?\\z|(b\\n?\\z)'];

        yield 'possessive in Python' => ['/a++b/', Dialect::Python, '(?>a+)b'];

        yield 'possessive, proven greedy' => ['/a++b/', Dialect::Go, 'a+b'];

        yield 'atomic, proven not to matter' => ['/^(?>\\w+)\\s/', Dialect::Go, '^(?:\\w+)[\\t-\\r ]'];

        yield 'a line start, proven not to be after the last line break' => ['/^a/m', Dialect::Rust, '(?m:^)a'];

        yield 'a name and a backreference' => ['/(?<q>[\'"])\\k<q>/i', Dialect::Python, '(?P<q>["\'])(?P=q)'];

        yield 'a lookbehind of two widths' => ['/(?<=a|bc)d/', Dialect::Python, '(?=(?<=a)|(?<=bc))d'];

        yield 'a negative one' => ['/(?<!a|bc)d/', Dialect::Python, '(?<!a)(?<!bc)d'];

        yield 'a condition on a group' => ['/(<)?a(?(1)>)/', Dialect::Python, '(<)?a(?(1)>)'];

        yield 'a condition on what follows' => ['/(?(?=a)ab|c)/', Dialect::Python, '(?:(?=a)ab|(?!a)c)'];

        yield 'a word boundary of ASCII words' => ['/\\ba/', Dialect::Python, '(?a:\\b)a'];

        yield 'in Rust' => ['/\\ba/', Dialect::Rust, '(?-u:\\b)a'];

        yield '\\B of nothing' => ['/\\B/', Dialect::Python, '(?!(?a:\\b))'];

        // since PCRE2 10.43 \\w takes marks too, which Python's does not
        if (preg_match('/\\w/u', "\u{300}") === 0) {
            yield 'of Unicode words' => ['/\\ba/u', Dialect::Python, '\\ba'];
        }

        yield 'letters without case' => ['/kid/i', Dialect::Go, '[Kk](?i:id)'];

        yield 'with u the Kelvin sign too' => ['/kid/iu', Dialect::Go, "[Kk\u{212A}](?i:id)"];

        yield 'JavaScript' => ['/a++$/', Dialect::JavaScript, '(?=(a+))\\1(?=\\n?$)'];

        yield 'characters without u' => ['/^.é$/D', Dialect::Go, '^[^\\n]é\\z'];

        yield 'what never matches' => ['/a|(*FAIL)/', Dialect::Go, 'a|[^\\x00-\\x{10FFFF}]'];
    }

    /**
     * @param list<IssueKind> $kinds
     */
    #[Test]
    #[DataProvider('provideRefusesCases')]
    public function refuses(string $pattern, Dialect $dialect, array $kinds): void
    {
        try {
            $regex = RegularExpression::fromPattern($pattern);
        } catch (InvalidPatternException) {
            // a lookbehind this PCRE does not take either
            $this->expectNotToPerformAssertions();

            return;
        }

        try {
            self::fail((new Transpiler())->transpile($regex, $dialect)->pattern);
        } catch (UntranslatableException $exception) {
            $this->assertSame($kinds, array_map(static fn (Issue $issue): IssueKind => $issue->kind, $exception->issues));
        }
    }

    /**
     * @return iterable<string, array{string, Dialect, list<IssueKind>}>
     */
    public static function provideRefusesCases(): iterable
    {
        yield 'all of it at once' => ['/(a)(?=b)\\1/', Dialect::Go, [IssueKind::Lookaround, IssueKind::Backreference]];

        yield 'a possessive repeat that matters' => ['/a++ab|a/', Dialect::Rust, [IssueKind::Atomic]];

        yield 'an atomic group that matters' => ['/(?>a|ab)c/', Dialect::Go, [IssueKind::Atomic]];

        yield '\\R that may give back' => ['/\\R\\n/u', Dialect::Go, [IssueKind::Atomic]];

        yield 'a line start at the very end' => ['/^/m', Dialect::Go, [IssueKind::LineBoundary]];

        yield '$ before something' => ['/(?:,|$)\\s*/', Dialect::Go, [IssueKind::LineBoundary]];

        yield 'Unicode words' => ['/\\ba/u', Dialect::Rust, [IssueKind::WordBoundary]];

        yield 'a group that may match nothing' => ['/(a?)+b/', Dialect::Go, [IssueKind::EmptyRepeat]];

        yield 'long repeats' => ['/(?:a{40}){40}/', Dialect::Go, [IssueKind::Limit]];

        yield 'a lookbehind of many widths' => ['/(?<=x(?:a|bc))d/', Dialect::Python, [IssueKind::Lookbehind]];

        yield 'letters in any case again' => ['/(\\w)\\1/i', Dialect::Python, [IssueKind::CaselessBackreference]];

        yield 'a group not ended' => ['/(a|b\\1)+/', Dialect::Python, [IssueKind::Backreference]];

        yield 'recursion' => ['/\\((?R)?\\)/', Dialect::Python, [IssueKind::Recursion]];
    }

    #[Test]
    public function refusesTheAsciiOptions(): void
    {
        if (version_compare(PCRE_VERSION, '10.43') < 0) {
            // PCRE2 before 10.43
            $this->expectNotToPerformAssertions();

            return;
        }

        $regex = RegularExpression::fromPattern('/(?a:\\d)(?aD)\\d/u');
        // that it is the same as \\d would be proven were they not told apart
        $this->assertNull((new Comparer())->same($regex, RegularExpression::fromPattern('/(?:\\d)\\d/u'))->holds);
        $this->expectExceptionMessage('(?a:\\d) at 0: Go has no (?a:…) and (?r:…); (?aD) at 7');
        (new Transpiler())->transpile($regex, Dialect::Go);
    }

    #[Test]
    public function writesTheCodeOfTheLanguage(): void
    {
        $code = static fn (string $pattern, Dialect $dialect): string => (new Transpiler())->transpile(RegularExpression::fromPattern($pattern), $dialect)->code;

        $this->assertSame('/a\\/b/u', $code('{a/b}', Dialect::JavaScript));
        $this->assertSame('/(?:)/u', $code('//', Dialect::JavaScript));
        $this->assertSame('re.compile(r\'a"\')', $code('/a"/', Dialect::Python));
        $this->assertSame('re.compile(r"a\'")', $code('/a\'/', Dialect::Python));
        $this->assertSame('re.compile(r"\\x22\'")', $code('/"\'/', Dialect::Python));
        $this->assertSame('regexp.MustCompile(`a\\x60`)', $code('/a`/', Dialect::Go));
        $this->assertSame('Regex::new(r"a").unwrap()', $code('/a/', Dialect::Rust));
        $this->assertSame('Regex::new(r##"a"#"##).unwrap()', $code('/a"#/', Dialect::Rust));
    }

    #[Test]
    public function saysWhatToKnow(): void
    {
        $transpiler = new Transpiler();
        $transpilation = $transpiler->transpile(RegularExpression::fromPattern('/^.+$/'), Dialect::Go);

        $this->assertTrue($transpilation->assumedUtf8);
        $this->assertCount(2, $transpilation->notes);
        $this->assertSame([], $transpiler->transpile(RegularExpression::fromPattern('/^\\w+$/D'), Dialect::Go)->notes);
    }

    #[Test]
    public function readsBytesOnlyWhenAllowed(): void
    {
        $this->expectExceptionMessage('/^.$/D has no ECMA-262 equivalent');

        (new Transpiler(assumeUtf8: false))->transpile(RegularExpression::fromPattern('/^.$/D'), Dialect::JavaScript);
    }

    #[Test]
    public function countsOffsetsInThePatternGiven(): void
    {
        try {
            (new Transpiler())->transpile(RegularExpression::fromPattern('/.é(?=a)/'), Dialect::Go);
            self::fail('no lookaheads in Go');
        } catch (UntranslatableException $exception) {
            $this->assertSame([2, 5, '(?=a)'], [$exception->issues[0]->offset, $exception->issues[0]->length, $exception->issues[0]->construct]);
        }
    }
}
