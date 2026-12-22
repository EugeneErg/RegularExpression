<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_slice;
use function base64_decode;
use function file;
use function ini_get;
use function ini_set;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const PREG_OFFSET_CAPTURE;

/**
 * @internal
 */
final class OptimizerTest extends TestCase
{
    /**
     * @return iterable<array{RegularExpression, list<string>}>
     */
    private static function cases(): iterable
    {
        $lines = file(__DIR__ . '/Fixtures/pcre2-testdata.jsonl');

        foreach ($lines === false ? [] : $lines as $line) {
            /** @var array{pattern: array{t?: string, b?: string}, flags: string, subjects?: list<array{t?: string, b?: string}>} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $pattern = $data['pattern']['t'] ?? base64_decode($data['pattern']['b'] ?? '', true);

            if (!is_string($pattern) || @preg_match("\x01" . $pattern . "\x01" . $data['flags'], '') === false) {
                continue;
            }

            $subjects = array_map(static fn (array $subject): string => $subject['t'] ?? (string) base64_decode($subject['b'] ?? '', true), $data['subjects'] ?? []);

            yield [new RegularExpression($pattern, $data['flags'], "\x01"), $subjects];
        }

        $lines = file(__DIR__ . '/../benchmarks/generators/corpus/corpus.jsonl');

        foreach ($lines === false ? [] : $lines as $line) {
            /** @var array{pattern: string} $data */
            $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            yield [RegularExpression::fromPattern($data['pattern']), ['', 'a', 'ab12 cd', "line\nnext\n", 'https://example.com/a?b=1#c']];
        }
    }

    #[Test]
    #[DataProvider('provideOptimizesCases')]
    public function optimizes(string $pattern, string $expected): void
    {
        $optimization = Optimizer::default()->optimize(RegularExpression::fromPattern($pattern));

        $this->assertSame($expected, (string) $optimization->optimized);
        $this->assertTrue($optimization->changed());
        $this->assertNotSame([], $optimization->changes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideOptimizesCases(): iterable
    {
        yield 'digits' => ['/[0-9]+/', '/\\d+/'];

        yield 'not digits' => ['/[^0-9]/', '/\\D/'];

        yield 'a run' => ['/[0-9][0-9][0-9][0-9]-x/', '/\\d{4}-x/'];

        yield 'a and a*' => ['/xaa*/', '/xa+/'];

        yield 'one character from a class' => ['/(?:a|b|c)d/', '/[abc]d/'];

        yield 'in a capturing group' => ['/(a|b)\\1/', '/([ab])\\1/'];

        yield 'a plain group' => ['/(?:ab)c/', '/abc/'];

        yield 'a repeated plain group' => ['/(?:a)+b/', '/a+b/'];

        yield 'an empty group' => ['/a(?:)b/', '/ab/'];

        yield '{1}' => ['/ab{1}c/', '/abc/'];

        yield '{0}' => ['/ab{0}c/', '/ac/'];

        yield 'a lazy end' => ['/a\\d+?/', '/a\\d/'];

        yield 'a lazy end of nothing' => ['/ab*?/', '/a/'];

        yield 'a member twice' => ['/[abca]/', '/[abc]/'];

        yield 'covered members' => ['/[a-z_\\d0-9]/', '/[a-z_\\d]/'];

        yield 'one member' => ['/[.]/', '/\\./'];

        yield 'a range of one' => ['/[a-ax]/', '/[ax]/'];

        yield 'a branch twice' => ['/x(?:ab|cd|ab)/', '/x(?:ab|cd)/'];

        yield 'unused modifiers' => ['/^\\d+$/is', '/^\\d+$/'];

        yield 'spaces stay plain' => ['/[0-9] [a-]#/', '/\\d [a-]#/'];

        yield 'the delimiter is kept' => ['#[0-9]/#', '#\\d/#'];

        yield 'braces when they balance' => ['{[0-9]}', '{\\d}'];

        yield 'a slash when they do not' => ['{[^;\\{]+[0-9]}', '/[^;{]+\\d/'];

        yield 'x mode keeps its escapes' => ['/[0-9] \\  a/x', '/\\d\\ a/x'];

        yield 'invisible characters escaped' => ['~(\\s|\\x{3164})+~u', '~([\\s\\x{3164}])+~u'];
    }

    #[Test]
    #[DataProvider('provideKeepsCases')]
    public function keeps(string $pattern): void
    {
        $optimization = Optimizer::default()->optimize(RegularExpression::fromPattern($pattern));

        $this->assertSame($pattern, (string) $optimization->optimized);
        $this->assertSame([], $optimization->changes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeepsCases(): iterable
    {
        yield 'nothing to do' => ['/abc/'];

        yield 'digits with u' => ['/[0-9]/u'];

        yield 'a group with an option' => ['/(?:(?i)a)b/'];

        yield 'a capturing group' => ['/(a)b/'];

        yield 'a capture repeated no times' => ['/(a){0}b/'];

        yield 'a lazy part in a called group' => ['/(a+?)(?1)b/'];

        yield 'three in a row' => ['/aaa/'];

        yield 'not shorter' => ['/\\s\\s+/'];

        yield 'lazy and greedy' => ['/a+?a*b/'];
    }

    #[Test]
    public function tellsDifferentPatternsApart(): void
    {
        $this->assertFalse(Optimizer::equivalent(RegularExpression::fromPattern('/a(b)/'), RegularExpression::fromPattern('/a(?:b)/')));
        $this->assertFalse(Optimizer::equivalent(RegularExpression::fromPattern('/[a-z]+/'), RegularExpression::fromPattern('/[a-y]+/')));
        $this->assertTrue(Optimizer::equivalent(RegularExpression::fromPattern('/a|b/'), RegularExpression::fromPattern('/[ab]/')));
    }

    #[Test]
    public function saysWhetherARewriteIsProven(): void
    {
        $this->assertTrue(Optimizer::default()->optimize(RegularExpression::fromPattern('/[0-9][0-9]+(?:a|b)/'))->proven);
        $this->assertFalse(Optimizer::default()->optimize(RegularExpression::fromPattern('/(x)\\1[0-9]/'))->proven);
    }

    /**
     * Every pattern of the PCRE2 test suite and the corpus, optimized, matches the suite's
     * subjects as before: strings the optimizer's own check did not make.
     */
    #[Test]
    public function keepsTheMatchesOfThePcreTestSuite(): void
    {
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        $problems = [];
        $changed = 0;

        foreach (self::cases() as [$regex, $subjects]) {
            $optimization = Optimizer::default()->optimize($regex);

            if (!$optimization->changed()) {
                continue;
            }

            ++$changed;

            foreach ($subjects as $subject) {
                $before = @preg_match_all(Optimizer::withoutJit($regex), $subject, $old, PREG_OFFSET_CAPTURE);
                $after = @preg_match_all(Optimizer::withoutJit($optimization->optimized), $subject, $new, PREG_OFFSET_CAPTURE);

                if ($before !== $after || $old !== $new) {
                    $problems[] = json_encode([(string) $regex, (string) $optimization->optimized, $subject], JSON_INVALID_UTF8_SUBSTITUTE);

                    break;
                }
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(300, $changed);
        $this->assertSame([], array_slice($problems, 0, 20));
    }
}
