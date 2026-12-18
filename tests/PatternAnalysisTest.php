<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_string;
use function ord;

use const FILE_IGNORE_NEW_LINES;
use const JSON_THROW_ON_ERROR;
use const PCRE_VERSION;

/**
 * @internal
 */
final class PatternAnalysisTest extends TestCase
{
    #[Test]
    public function readsAPattern(): void
    {
        $regex = RegularExpression::fromPattern('/(?<year>\\d{4})-(\\d\\d)?/');

        $this->assertSame([1 => 'year', 2 => null], $regex->groups());
        $this->assertSame(5, $regex->minLength());
        $this->assertSame(7, $regex->maxLength());
        $this->assertSame('(?<year>\\d{4})-(\\d\\d)?', (string) $regex->syntaxTree());
    }

    #[Test]
    public function buildsATree(): void
    {
        $tree = RegularExpression::fromPattern('/a|(?<test>b[c-e])+?/')->syntaxTree();

        $this->assertCount(2, $tree->body->branches);
        $quantified = $tree->body->branches[1]->items[0];
        $this->assertInstanceOf(Quantified::class, $quantified);
        $this->assertSame([1, null, Quantified::LAZY], [$quantified->min, $quantified->max, $quantified->mode]);
        $group = $quantified->node;
        $this->assertInstanceOf(Group::class, $group);
        $this->assertSame([Group::CAPTURING, 1, 'test'], [$group->kind, $group->number, $group->name]);
        $class = $group->body->branches[0]->items[1];
        $this->assertInstanceOf(CharacterClass::class, $class);
        $range = $class->items[0];
        $this->assertInstanceOf(Range::class, $range);
        $this->assertSame([99, 101], [$range->from->codePoint, $range->to->codePoint]);
    }

    /**
     * @param array<int, string|null> $groups
     */
    #[Test]
    #[DataProvider('provideNumbersGroupsAsPcreCases')]
    public function numbersGroupsAsPcre(string $pattern, array $groups): void
    {
        $this->assertSame($groups, RegularExpression::fromPattern($pattern)->groups());
    }

    /**
     * @return iterable<string, array{string, array<int, string|null>}>
     */
    public static function provideNumbersGroupsAsPcreCases(): iterable
    {
        yield 'names in every syntax' => ["/(a)(?<b>b)(?'c'c)(?P<d>d)/", [1 => null, 2 => 'b', 3 => 'c', 4 => 'd']];

        yield 'non-capturing kinds' => ['/(?:a)(?>b)(?=c)(?<!d)(?|e)(*pla:f)(g)/', [1 => null]];

        yield 'branch reset' => ['/(?|(a)(b)|(c))(d)/', [1 => null, 2 => null, 3 => null]];

        yield 'n modifier' => ['/(a)(?<b>b)/n', [1 => 'b']];

        yield 'n option for the rest of the group' => ['/(a)((?n)(b)(c))(d)/', [1 => null, 2 => null, 3 => null]];

        yield 'nested' => ['/((a)(b(c)))/', [1 => null, 2 => null, 3 => null, 4 => null]];
    }

    #[Test]
    #[DataProvider('provideCountsLengthsCases')]
    public function countsLengths(string $pattern, int $min, int|null $max): void
    {
        $regex = RegularExpression::fromPattern($pattern);

        $this->assertSame([$min, $max], [$regex->minLength(), $regex->maxLength()]);
    }

    /**
     * @return iterable<string, array{string, int, int|null}>
     */
    public static function provideCountsLengthsCases(): iterable
    {
        yield 'characters' => ['/abc/', 3, 3];

        yield 'alternation' => ['/a|bcd|ef/', 1, 3];

        yield 'quantifiers' => ['/a{2,5}b?c*/', 2, null];

        yield 'nothing repeated' => ['/(?:)*a/', 1, 1];

        yield 'assertions' => ['/^(?=abc)\\bx$/', 1, 1];

        yield 'line break' => ['/\\R/', 1, 2];

        yield 'backreference' => ['/(a)\\1/', 1, null];

        yield 'conditional' => ['/(a)?(?(1)bc|d)/', 1, 3];

        yield 'conditional without no' => ['/(a)?(?(1)bc)/', 0, 3];

        yield 'define' => ['/(?(DEFINE)(?<n>\\d+))x/', 1, 1];

        yield 'utf' => ['/éé/u', 2, 2];

        yield 'bytes' => ['/éé/', 4, 4];
    }

    #[Test]
    #[DataProvider('provideWritesACanonicalPatternCases')]
    public function writesACanonicalPattern(string $pattern, string $expected): void
    {
        $this->assertSame($expected, (string) RegularExpression::fromPattern($pattern)->normalize());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWritesACanonicalPatternCases(): iterable
    {
        yield 'quantifiers' => ['/a{0,}b{1,}c{0,1}?d{2}+e{2,}f{2,3}/', '/a*b+c??d{2}+e{2,}f{2,3}/'];

        yield 'escaped characters' => ['/\\x41\\101\\o{102}\\x{43}\\cA\\e\\./', '/AABC\\x01\\e\\./'];

        yield 'quote' => ['/\\Qa.b*\\E+/', '/a\\.b\\*+/'];

        yield 'class' => ['/[]a\\-z\\w[:alpha:]\\b-]/', '/[\\]a\\-z\\w[:alpha:]\\x08\\-]/'];

        yield 'range across quotes' => ['/[\\Qa\\E-\\Qz\\E]/', '/[a-z]/'];

        yield 'extended mode' => ["/a b # comment\n c/x", '/abc/x'];

        yield 'extended for the rest of the group' => ['/(a b(?x) c d)e f/', '/(a\\ b(?x)cd)e\\ f/'];

        yield 'comments' => ['/a(?#comment)+/', '/a+/'];

        yield 'references' => ["/(?<n>a)(?P=n)\\k'n'\\g{-1}\\g1(?P>n)(?-1)(?R)/", '/(?<n>a)\\k<n>\\k<n>\\g{1}\\g{1}(?&n)(?1)(?R)/'];

        yield 'backreference or octal' => ['/(a)\\1\\12/', '/(a)\\g{1}\\n/'];

        yield 'assertions' => ['/(*positive_lookahead:a)(?<!b)/', '/(?=a)(?<!b)/'];

        yield 'conditionals' => ["/(?<n>a)(?('n')b|c)(?(1)d)(?(?=e)f)/", '/(?<n>a)(?(<n>)b|c)(?(1)d)(?(?=e)f)/'];

        yield 'verbs and options' => ['/(*UTF)a(*SKIP)(*MARK:x)(?i-s)b/u', '/(*UTF)a(*SKIP)(*MARK:x)(?i-s)b/u'];

        yield 'bytes' => ["/\xe9/", '/\\xe9/'];

        yield 'utf' => ['/é\\x{2028}/u', '/é\\x{2028}/u'];
    }

    #[Test]
    #[DataProvider('provideReadsTheSyntaxOfNewerPcreCases')]
    public function readsTheSyntaxOfNewerPcre(string $version, string $pattern, string $expected): void
    {
        if (version_compare(explode(' ', PCRE_VERSION)[0], $version, '<')) {
            // an older PCRE does not know the syntax
            $this->expectException(RegularExpressionException::class);
        }

        $this->assertSame($expected, (string) RegularExpression::fromPattern($pattern)->normalize());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideReadsTheSyntaxOfNewerPcreCases(): iterable
    {
        yield 'spaces in braces' => ['10.43', '/\\x{ 41 }\\p{ ^L }a{ 1 , 2 }b{,3}/', '/A\\P{L}a{1,2}b{0,3}/'];

        yield 'option letters' => ['10.43', '/(?aT)\\d(?r)a(?x-x) b/', '/(?aT)\\d(?r)a(?x-x)\\ b/'];

        yield 'scan substring' => ['10.45', "/(a)(?<n>b)(*scs:(1,'n',-1)ab)/", '/(a)(?<n>b)(*scs:(1,<n>,2)ab)/'];

        yield 'extended class' => ['10.45', '/(?[ [a-z] - [aeiou] ])x/', '/(?[ [a-z] - [aeiou] ])x/'];

        yield 'returned groups' => ['10.47', '/(a)(?1(1,+1))(b)/', '/(a)(?1(1,2))(b)/'];
    }

    #[Test]
    public function resolvesRelativeReferences(): void
    {
        $tree = RegularExpression::fromPattern('/(a)(?+1)(b)\\g{-2}/')->syntaxTree();
        $items = $tree->body->branches[0]->items;

        $this->assertInstanceOf(Subroutine::class, $items[1]);
        $this->assertSame(2, $items[1]->group);
        $this->assertInstanceOf(Backreference::class, $items[3]);
        $this->assertSame(1, $items[3]->group);
    }

    #[Test]
    public function writesBackARegularExpression(): void
    {
        $regularExpression = RegularExpression::fromPattern('#a{1,}/b#i')->normalize();

        $this->assertSame('#a+/b#i', (string) $regularExpression);
    }

    #[Test]
    public function readsBracesAsThePcreVersion(): void
    {
        $read = static fn (string $version): string => (string) (new RegularExpression('a{,3}b{ 1 , 2 }'))->syntaxTree($version);

        // PCRE2 10.43 and later
        $this->assertSame('a{0,3}b{1,2}', $read('10.43'));
        // before: text
        $this->assertSame('a\\{,3\\}b\\{\\ 1\\ ,\\ 2\\ \\}', $read('10.42'));
    }

    #[Test]
    public function readsExtendedMoreMode(): void
    {
        $regex = RegularExpression::fromPattern('/(?xx)[a b]/');

        $class = $regex->syntaxTree()->body->branches[0]->items[1];
        $this->assertInstanceOf(CharacterClass::class, $class);
        $this->assertEquals([new Literal(ord('a')), new Literal(ord('b'))], $class->items);
    }

    #[Test]
    public function rejectsAnInvalidPattern(): void
    {
        $this->expectException(RegularExpressionException::class);
        RegularExpression::fromPattern('/a(/');
    }

    #[Test]
    public function alternationHasAtLeastOneBranch(): void
    {
        $this->assertCount(1, RegularExpression::fromPattern('//')->syntaxTree()->body->branches);
        $this->assertSame(0, RegularExpression::fromPattern('//')->maxLength());
    }

    #[Test]
    #[DataProvider('provideExplainsAPatternCases')]
    public function explainsAPattern(string $pattern, string $explanation): void
    {
        $this->assertSame($explanation, (new Explainer())->explain(RegularExpression::fromPattern($pattern)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideExplainsAPatternCases(): iterable
    {
        yield 'groups and repeats' => ['/(?<year>\\d{4})-(\\d\\d)?/', <<<'EOD'
            - group 1 "year":
              - a digit — 4 times
            - "-"
            - optional group 2:
              - a digit — 2 times
            EOD];

        yield 'classes and anchors' => ['/^[a-z][a-z0-9_]{2,15}$/i', <<<'EOD'
            - the start of the string
            - a character from "a"–"z"
            - a character from "a"–"z", "0"–"9" or "_" — 2 to 15 times
            - the end of the string, or before a line break at its end
            EOD];

        yield 'alternatives' => ['/cat|dog food|(?:x)/', <<<'EOD'
            - one of:
              - "cat"
              - "dog food"
              - "x"
            EOD];

        yield 'lookarounds' => ['/(?<=\\$)\\d+(?![\\d.])/', <<<'EOD'
            - preceded by:
              - "$"
            - a digit — one or more times
            - not followed by:
              - a character from a digit or "."
            EOD];

        yield 'modes' => ['/^.(?s).$/m', <<<'EOD'
            - the start of a line
            - any character except a line break
            - from here on: dot matches line breaks
            - any character
            - the end of a line
            EOD];

        yield 'recursion and conditions' => ['/(a)?(?(1)\\((?R)?\\)|\\p{Lu}\\p{Cyrillic})/u', <<<'EOD'
            - optional group 1:
              - "a"
            - if group 1 has matched, then:
              - "("
              - the whole pattern again (recursion) — optional
              - ")"
            - else:
              - an uppercase letter
              - a character of the Cyrillic script
            EOD];

        yield 'quantifier modes' => ['/x{2,}?y*+z{3}/', <<<'EOD'
            - "x" — 2 or more times, as few as possible
            - "y" — any number of times, as many as possible, never given back
            - "z" — 3 times
            EOD];
    }

    #[Test]
    public function explainsEveryPatternOfThePcreTestSuite(): void
    {
        $count = 0;

        $lines = file(__DIR__ . '/Fixtures/pcre2-testdata.jsonl');

        foreach ($lines === false ? [] : $lines as $line) {
            /** @var array{pattern: array{t?: string, b?: string}, flags: string} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $pattern = $data['pattern']['t'] ?? base64_decode($data['pattern']['b'] ?? '', true);

            if (!is_string($pattern) || @preg_match("\x01" . $pattern . "\x01" . $data['flags'], '') === false) {
                continue;
            }

            $explanation = (new Explainer())->explain(new RegularExpression($pattern, $data['flags'], "\x01"));
            $this->assertMatchesRegularExpression('/^(?:(?: {2})*- .*\\n?)*$/u', $explanation, $pattern);
            ++$count;
        }

        $this->assertGreaterThan(3000, $count);
    }

    /**
     * @param array<string, string> $requirements
     */
    #[Test]
    #[DataProvider('provideListsWhatNeedsANewerPcreCases')]
    public function listsWhatNeedsANewerPcre(string $pattern, array $requirements): void
    {
        $this->assertSame($requirements, (new Requirements())->of(RegularExpression::fromPattern($pattern)));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideListsWhatNeedsANewerPcreCases(): iterable
    {
        yield 'nothing' => ['/^(?<a>\\w+)\\1$/i', []];

        yield 'alphabetic assertions' => ['/(*pla:a)b/', ['alphabetic assertion names: (*pla:…), (*atomic:…)' => '10.33']];

        yield 'not in a class or an escape' => ['/[(*pla:]\\(*pla:/', []];

        yield 'options' => ['/(?^n)a(?x:b)/', ['(?^) to unset the options' => '10.32', 'options n and xx: (?n), (?xx)' => '10.30']];

        yield 'verb names' => ['/a(*COMMIT:x)/', ['names on (*ACCEPT), (*FAIL) and (*COMMIT)' => '10.32']];

        yield 'non-atomic assertions' => ['/(?*a)/', ['(?*…) and (?<*…) for non-atomic assertions' => '10.35', 'non-atomic assertions (*napla:…)' => '10.34']];
    }

    /**
     * Checked on the suite against PCRE2 10.42 itself: what it compiles needs nothing newer, what it
     * rejects and the installed PCRE compiles needs something newer.
     */
    #[Test]
    public function knowsWhatPcre1042Lacks(): void
    {
        $rejects = file(__DIR__ . '/Fixtures/pcre2-10.42-rejects.txt', FILE_IGNORE_NEW_LINES);
        $rejected = array_flip(array_map(intval(...), $rejects === false ? [] : $rejects));
        $lines = file(__DIR__ . '/Fixtures/pcre2-testdata.jsonl');
        $wrong = [];
        $newer = 0;

        foreach ($lines === false ? [] : $lines as $index => $line) {
            /** @var array{pattern: array{t?: string, b?: string}, flags: string} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $pattern = $data['pattern']['t'] ?? base64_decode($data['pattern']['b'] ?? '', true);

            error_clear_last();

            // not compiled: a warning; a failed match (a heap limit of 0) is no rejection
            if (!is_string($pattern) || @preg_match("\x01" . $pattern . "\x01" . $data['flags'], '') === false && error_get_last() !== null) {
                continue;
            }

            $minimum = (new Requirements())->minimum(new RegularExpression($pattern, $data['flags'], "\x01"));
            $needsNewer = version_compare($minimum, '10.42', '>');
            $newer += (int) $needsNewer;

            if ($needsNewer !== isset($rejected[$index])) {
                $wrong[] = $minimum . ' ' . $pattern;
            }
        }

        $this->assertSame([], $wrong);

        if (version_compare(explode(' ', PCRE_VERSION)[0], '10.45', '>=')) {
            // the suite's newer patterns are there to check
            $this->assertGreaterThan(20, $newer);
        }
    }
}
