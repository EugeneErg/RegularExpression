<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\ReDoS\Vulnerability;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function ini_get;

use const PREG_BACKTRACK_LIMIT_ERROR;

/**
 * @internal
 */
final class ReDoSTest extends TestCase
{
    #[Test]
    #[DataProvider('provideFindsAndProvesReDoSCases')]
    public function findsAndProvesReDoS(string $pattern, string $part, string $kind): void
    {
        $vulnerabilities = (new Detector())->find(RegularExpression::fromPattern($pattern));

        $this->assertNotSame([], $vulnerabilities);
        $this->assertSame($part, $vulnerabilities[0]->part);
        $this->assertSame($kind, $vulnerabilities[0]->kind);
        $this->assertNotSame('', $vulnerabilities[0]->reason);
        // where the part is, in the pattern without its delimiters
        $body = RegularExpression::fromPattern($pattern)->pattern;
        $this->assertSame($part, mb_substr($body, $vulnerabilities[0]->offset, $vulnerabilities[0]->length));

        // the input really makes PCRE give up, as PHP runs it or without the JIT, and the possessive repeat does not
        $jit = (string) ini_get('pcre.jit');

        try {
            $plain = '/(*NO_JIT)' . substr($pattern, 1);
            $this->assertFalse(@preg_match($plain, $vulnerabilities[0]->attack));
            $this->assertSame(PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            $fixed = str_replace($part, $vulnerabilities[0]->fix, $pattern);
            $this->assertNotFalse(@preg_match($fixed, $vulnerabilities[0]->attack), $fixed);
        } finally {
            ini_set('pcre.jit', $jit);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideFindsAndProvesReDoSCases(): iterable
    {
        yield 'nested repeats' => ['/^(a+)+$/', '(a+)+', Vulnerability::EXPONENTIAL];

        yield 'overlapping alternatives' => ['/(\\w|\\d)+$/', '(\\w|\\d)+', Vulnerability::EXPONENTIAL];

        yield 'alternatives of different lengths' => ['/^(a|aa)+$/', '(a|aa)+', Vulnerability::EXPONENTIAL];

        yield 'words and optional spaces' => ['/^(\\w+\\s?)*$/', '(\\w+\\s?)*', Vulnerability::EXPONENTIAL];

        yield 'a required character after' => ['/(x+x+)+y/', '(x+x+)+', Vulnerability::EXPONENTIAL];

        yield 'inside an atomic group' => ['/(?>(a+)+b)/', '(a+)+', Vulnerability::EXPONENTIAL];

        yield 'an e-mail pattern from the wild' => [
            '/^([a-zA-Z0-9])(([\\-.]|[_]+)?([a-zA-Z0-9]+))*(@){1}[a-z0-9]+[.]{1}(([a-z]{2,3})|([a-z]{2,3}[.]{1}[a-z]{2,3}))$/',
            '(([\\-.]|[_]+)?([a-zA-Z0-9]+))*',
            Vulnerability::EXPONENTIAL,
        ];

        yield 'a repeat inside two alternatives' => ['/^(?:<a>.*?<i>|<b>[^>]*>)+$/', '(?:<a>.*?<i>|<b>[^>]*>)+', Vulnerability::EXPONENTIAL];

        yield 'two repeats and a mark between' => ['/^(.+)\\[(.+)\\]$/', '.+', Vulnerability::POLYNOMIAL];

        yield 'a mark in a group' => ['/^(.*)(\\.[^,]*?)$/', '.*', Vulnerability::POLYNOMIAL];

        yield 'a text that goes on after it' => ['/^([^?]*)?.*$/', '[^?]*', Vulnerability::POLYNOMIAL];

        yield 'spaces before a word that is not there' => ['/a\\s*.*class/', '\\s*', Vulnerability::POLYNOMIAL];

        yield 'a repeat before that takes the first' => ['/^(\\s*)(.*?)(\\s*)$/s', '.*?', Vulnerability::POLYNOMIAL];

        yield 'words and a date' => ['/^\\w+\\d+\\w$/', '\\w+', Vulnerability::POLYNOMIAL];

        yield 'in the condition of a conditional' => ['/^(?(?=(\\w+\\s?)*$)a|b)/', '(\\w+\\s?)*', Vulnerability::EXPONENTIAL];

        yield 'in a lookahead, with more after it' => ['/^(?=(?:a+)+$)ac/', '(?:a+)+', Vulnerability::EXPONENTIAL];

        yield 'the last character met before the repeat' => ['/x{(.+?),(.+?)}/s', '.+?', Vulnerability::POLYNOMIAL];

        yield 'all that follows can be repeated' => ['/^[a-z0-9_\\-]+--[a-z0-9]+-az\\d+--x-s3(?!.*(?:-s3alias|--ol-s3|\\.mrap))$/', '[a-z0-9_\\-]+', Vulnerability::POLYNOMIAL];

        yield 'a word with edges between' => ['/<input[^>]*\\bchecked\\b[^>]*class/', '[^>]*', Vulnerability::POLYNOMIAL];

        yield 'only the character its class leaves out ends it' => ['/^(.*::[^\\x08]+)( with (.*))?$/', '.*', Vulnerability::POLYNOMIAL];

        yield 'repeats next to each other' => ['/a.*.*.*=.*/', '.*', Vulnerability::POLYNOMIAL];
    }

    #[Test]
    public function tellsHowLongATextHasToBe(): void
    {
        $find = static fn (string $pattern): Vulnerability => (new Detector())->find(RegularExpression::fromPattern($pattern))[0];

        $this->assertLessThan(40, $find('/^(a+)+$/')->shortest);
        $this->assertTrue($find('/^(a+)+$/')->isLikely());
        $this->assertTrue($find('/^(.+)a(.+)a(.+)a$/')->isLikely());

        // the first input found takes 1,500 bytes, this one is shorter
        $this->assertTrue($find('/^(.*)\\[(.*)\\](.*)$/')->isLikely());

        // the square of the length
        $square = $find('/^(.+)\\[(.+)\\]$/');
        $this->assertGreaterThan(1000, $square->shortest);
        $this->assertFalse($square->isLikely());
        $this->assertTrue($square->isLikely(3000));
    }

    #[Test]
    public function doesNotTakeThePatternCompiledBeforeWithTheJit(): void
    {
        // PHP keeps it with its JIT, which gives up on longer texts
        $this->assertSame(0, preg_match('/^x(.+)\\[(.+)\\]$/', 'a'));

        $this->assertLessThan(3000, (new Detector())->find(RegularExpression::fromPattern('/^x(.+)\\[(.+)\\]$/'))[0]->shortest);
    }

    #[Test]
    public function placesThePartInCharacters(): void
    {
        $vulnerability = (new Detector())->find(RegularExpression::fromPattern('/^жж(a+)+$/u'))[0];

        $this->assertSame([3, 5], [$vulnerability->offset, $vulnerability->length]);
    }

    #[Test]
    #[DataProvider('provideLeavesSafePatternsAloneCases')]
    public function leavesSafePatternsAlone(string $pattern): void
    {
        $this->assertSame([], (new Detector())->find(RegularExpression::fromPattern($pattern)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLeavesSafePatternsAloneCases(): iterable
    {
        yield 'no nesting' => ['/^[a-z]+@[a-z]+\\.com$/'];

        yield 'possessive' => ['/(a+)++$/'];

        yield 'separated repeats' => ['/^(?:\\s*,\\s*\\w+)*$/'];

        yield 'a required character PCRE finds missing' => ['/\\d+\\d+x/'];

        yield 'bounded' => ['/^\\d{3}-\\d{2,40}$/'];
    }

    #[Test]
    public function stopsInTime(): void
    {
        $this->assertSame([], (new Detector())->find(RegularExpression::fromPattern('/^(a+)+$/'), 0.0));
    }

    #[Test]
    public function restoresThePcreSettings(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        (new Detector())->find(RegularExpression::fromPattern('/^(a+)+$/'));

        $this->assertSame([$jit, $limit], [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')]);
    }
}
