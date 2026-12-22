<?php

declare(strict_types=1);

namespace Tests\Automata;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Automata\Compiler;
use EugeneErg\RegularExpression\Automata\Explorer;
use EugeneErg\RegularExpression\Automata\Unsupported;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_slice;
use function count;
use function is_int;
use function strlen;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const PREG_OFFSET_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;
use const PREG_UNMATCHED_AS_NULL;

/**
 * @internal
 */
final class ComparerTest extends TestCase
{
    private const TESTDATA = __DIR__ . '/../Fixtures/pcre2-testdata.jsonl';

    #[Test]
    #[DataProvider('provideTheSameCases')]
    public function theSame(string $first, string $second): void
    {
        $answer = (new Comparer())->same(RegularExpression::fromPattern($first), RegularExpression::fromPattern($second));

        $this->assertNull($answer->subject);
        $this->assertNull($answer->reason);
        $this->assertTrue($answer->holds);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideTheSameCases(): iterable
    {
        yield ['/^[0-9]+$/', '/^\\d+$/'];

        yield ['/(a|b)/', '/([ab])/'];

        yield ['/a+?/', '/a/'];

        yield ['/a+?b/', '/a+b/'];

        yield ['/a*+a/', '/(*FAIL)/'];

        yield ['/(?>a|ab)c/', '/ac/'];

        yield ['/(?>ab|a)c/', '/ab?c/'];

        yield ['/\\bfoo\\b/', '/(?<!\\w)foo(?!\\w)/'];

        yield ['/(a*)*/', '/(a*)+/'];

        yield ['/^/m', '/(?:\\A|(?<=\\n)(?!\\z))/'];

        yield ['/$/', '/(?=\\n?\\z)/'];

        yield ['/a{2,4}/', '/aaa?a?/'];

        yield ['/\\R/', '/\\r\\n|[\\n-\\r\\x85]/'];

        yield ['/(?i)k/u', '/[kK\\x{212A}]/u'];

        yield ['/(\\d+)(?1)/', '/(\\d+)\\d+/'];

        yield ['/(?(?=a)ab|cd)/', '/ab|(?!a)cd/'];

        yield ['/a.*?b/U', '/a.*b/'];
    }

    #[Test]
    #[DataProvider('provideNotTheSameCases')]
    public function notTheSame(string $first, string $second, string $subject, int $offset = 0): void
    {
        $answer = (new Comparer())->same(RegularExpression::fromPattern($first), RegularExpression::fromPattern($second));

        $this->assertFalse($answer->holds);
        $this->assertSame([$subject, $offset], [$answer->subject, $answer->offset]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: int}>
     */
    public static function provideNotTheSameCases(): iterable
    {
        yield 'the last line break' => ['/^\\d+$/', '/^\\d+$/D', "0\n"];

        yield 'digits of Unicode' => ['/^\\d+$/u', '/^[0-9]+$/u', "\u{660}"];

        yield 'the order of branches' => ['/a|ab/', '/ab|a/', 'ab'];

        yield 'what a group holds' => ['/(a)|b/', '/(a|b)/', 'b'];

        yield 'the name of a group' => ['/(?<x>a)/', '/(a)/', 'a'];

        yield 'only from an offset' => ['/^a/', '/\\Ga/', 'ba', 1];

        yield 'only in the search after an empty match' => ['/a*?/', '//', 'a'];

        yield 'a group left empty by the last iteration' => ['/(a|b*)*/', '/(a|b)*/', ''];
    }

    #[Test]
    public function theWholeMatchOnly(): void
    {
        [$first, $second] = [RegularExpression::fromPattern('/(?<x>a)|b/'), RegularExpression::fromPattern('/[ab]/')];

        $this->assertFalse((new Comparer())->same($first, $second)->holds);
        $this->assertTrue((new Comparer())->same($first, $second, groups: false)->holds);
    }

    #[Test]
    public function setsOfSubjects(): void
    {
        $comparer = new Comparer();
        [$word, $letters, $digits, $three] = array_map(RegularExpression::fromPattern(...), ['/^\\w+$/D', '/^[a-z]+$/D', '/^\\d+$/D', '/^\\w{3}$/D']);

        $this->assertTrue($comparer->includes($word, $letters)->holds);
        $this->assertFalse($comparer->includes($letters, $three)->holds);
        $this->assertSame(3, strlen((string) $comparer->includes($letters, $three)->subject));
        $this->assertTrue($comparer->disjoint($letters, $digits)->holds);
        $this->assertSame('a', $comparer->disjoint($word, $letters)->subject);
        $this->assertTrue($comparer->matchSame(RegularExpression::fromPattern('/.*foo/s'), RegularExpression::fromPattern('/foo/'))->holds);
        $this->assertFalse($comparer->matchSame($word, $letters)->holds);
    }

    #[Test]
    #[DataProvider('provideWhatCannotBeProvenIsUnknownCases')]
    public function whatCannotBeProvenIsUnknown(string $first, string $second, string $reason, int $steps = 200_000): void
    {
        $answer = (new Comparer($steps))->same(RegularExpression::fromPattern($first), RegularExpression::fromPattern($second));

        $this->assertNull($answer->holds);
        $this->assertStringContainsString($reason, (string) $answer->reason);
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: string, 3?: int}>
     */
    public static function provideWhatCannotBeProvenIsUnknownCases(): iterable
    {
        yield ['/(a)\\1/', '/aa/', '\\g{1}'];

        yield ['/a(?R)?b/', '/ab/', '(?R)'];

        yield ['/(a(?1)?b)/', '/(ab)/', 'recursion'];

        yield ['/(a)?(?(1)b|c)/', '/(a)?b/', 'a condition on a group'];

        yield ['/(?=(a))a/', '/(a)/', 'inside a lookaround'];

        yield ['/a\\Kb/', '/b/', '\\K'];

        yield ['/a(*SKIP)b/', '/ab/', '(*SKIP)'];

        yield ['/(*CRLF)a/', '/a/', 'start options'];

        yield ['/a/u', '/a/', 'the u modifier'];

        yield ['/(?:a{100}){100}/', '/a/', 'this large'];

        yield ['/a.{9}b/', '/a.{9}c/', 'this many states', 100];
    }

    /**
     * What the engine matches in the subjects of PCRE2's own tests is what PCRE does, with every group,
     * from the start and from an offset.
     */
    #[Test]
    public function theEngineMatchesWhatPcreDoes(): void
    {
        $compared = 0;

        foreach ((array) file(self::TESTDATA, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $line) {
            /** @var array{pattern: array{t?: string}, flags: string, subjects: list<array{t?: string}>} $case */
            $case = json_decode((string) $line, true, flags: JSON_THROW_ON_ERROR);

            // a call that gives back groups, (?1(2)), crashes the JIT of PCRE2 10.47–10.49 (GHSA-xp6h-2mfg-88g9)
            if (preg_match('{\\(\\?(?:R|[+-]?\\d++|&\\w++|P>\\w++)\\(}', $case['pattern']['t'] ?? '') === 1) {
                continue;
            }

            try {
                $regex = new RegularExpression($case['pattern']['t'] ?? '(*FAIL)', (string) preg_replace('/[^imsxUnDAJu]/', '', $case['flags']));
                $explorer = new Explorer([Compiler::compile($regex, true)], $regex->isUtf(), true, 100_000);
            } catch (Throwable) {
                continue;
            }

            // how preg_match_all() goes on after an empty match: only at the offset, and not empty
            try {
                $again = RegularExpression::template('\\G{{part}}(?!\\G)', ['part' => $regex], implode('', array_intersect(str_split('uDAJ'), str_split($regex->modifiers))));
            } catch (Throwable) {
                $again = null;
            }

            foreach ([...$case['subjects'], ['t' => "aab b\nba\n"], ['t' => '']] as $subject) {
                $text = $subject['t'] ?? null;

                if ($text === null || strlen($text) > 60) {
                    continue;
                }

                $characters = $regex->isUtf() ? preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) : ($text === '' ? [] : str_split($text));

                if ($characters === false) {
                    continue;
                }

                foreach (array_unique([0, min(1, count($characters))]) as $offset) {
                    $compared += $this->compare($regex, $explorer, $characters, $offset) ? 1 : 0;

                    if ($again !== null) {
                        $compared += $this->compare($again, $explorer, $characters, $offset, true) ? 1 : 0;
                    }
                }
            }
        }

        $this->assertGreaterThan(10_000, $compared);
    }

    /**
     * @param list<string> $characters
     */
    private function compare(RegularExpression $regex, Explorer $explorer, array $characters, int $offset, bool $isAgain = false): bool
    {
        $text = implode('', $characters);
        $found = @preg_match((string) $regex, $text, $match, PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL, strlen(implode('', array_slice($characters, 0, $offset))));

        if ($found === false) {
            return false;
        }

        try {
            $lines = $explorer->match($characters, $offset, $isAgain);
        } catch (Unsupported) {
            return false;
        }

        $bytes = [0];

        foreach ($characters as $character) {
            $bytes[] = $bytes[count($bytes) - 1] + strlen($character);
        }

        $expected = [];

        foreach ($match as $group => [$value, $at]) {
            if (is_int($group) && $value !== null) {
                $expected[2 * $group] = $at;
                $expected[2 * $group + 1] = $at + strlen($value);
            }
        }

        $shown = $regex . ' on ' . json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE) . ' from ' . $offset . ($isAgain ? ' again' : '');
        $this->assertCount(1, $lines, $shown);
        $actual = [];

        foreach ($lines[0][0] ?? [] as $slot => $position) {
            if ($slot >= 0) {
                $actual[$slot] = $bytes[$position];
            }
        }

        ksort($expected);
        ksort($actual);
        $this->assertSame([$found === 1, $expected], [$lines[0][0] !== null, $actual], $shown);

        return true;
    }
}
