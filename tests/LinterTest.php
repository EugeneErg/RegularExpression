<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Analysis\Finding;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_map;
use function array_slice;
use function base64_decode;
use function file;
use function in_array;
use function ini_get;
use function ini_set;
use function is_string;
use function json_decode;
use function json_encode;
use function strlen;
use function strpos;
use function substr_count;
use function substr_replace;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class LinterTest extends TestCase
{
    /**
     * @param list<string> $subjects
     *
     * @return list<mixed>
     */
    private static function results(string $pattern, string $modifiers, array $subjects): array
    {
        $results = [];

        foreach ($subjects as $subject) {
            $count = @preg_match_all("\x01(*NO_JIT)" . $pattern . "\x01" . $modifiers, $subject, $found);
            $results[] = [$count, $found];
        }

        return $results;
    }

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

            yield [RegularExpression::fromPattern($data['pattern']), []];
        }
    }

    #[Test]
    #[DataProvider('provideFindsCases')]
    public function finds(string $pattern, string $rule, string $part, string|null $fix): void
    {
        $found = [];

        foreach (RegularExpression::fromPattern($pattern)->lint() as $finding) {
            if ($finding->rule === $rule) {
                $found[] = [$finding->part, $finding->fix];
                $this->assertNotSame('', $finding->message);
            }
        }

        $this->assertSame([[$part, $fix]], $found);
    }

    /**
     * @return iterable<string, array{string, string, string, string|null}>
     */
    public static function provideFindsCases(): iterable
    {
        yield 'anchors of the outer branches' => ['/^a|b|c$/', 'anchor.alternation', '^a|b|c$', '^(?:a|b|c)$'];

        yield 'a range across punctuation' => ['/[A-z]+/', 'class.suspiciousRange', 'A-z', 'A-Za-z'];

        yield 'digits to letters' => ['/[0-z]/', 'class.suspiciousRange', '0-z', '0-9A-Za-z'];

        yield 'words in a class' => ['/\\.[jpg|png]$/', 'class.alternation', '[jpg|png]', '(?:jpg|png)'];

        yield 'a repeated group' => ['/(\\d)+/', 'group.quantifiedCapture', '(\\d)+', '(\\d+)'];

        yield 'a named repeated group' => ['/(?<x>ab)*/', 'group.quantifiedCapture', '(?<x>ab)*', '(?<x>(?:ab)*)'];

        yield '^ after a character' => ['/a^b/', 'anchor.impossible', '^', null];

        yield '\\A in a group after a character' => ['/a(?:b|\\Ac)/', 'anchor.impossible', '\\A', null];

        yield '\\z before a character' => ['/a\\zb/', 'anchor.impossible', '\\z', null];

        yield '$ with D before a character' => ['/a$b/D', 'anchor.impossible', '$', null];

        yield 'a reference before its group' => ['/\\1(a)/', 'backreference.unset', '\\g{1}', null];

        yield 'a reference inside its group' => ['/(a\\1)/', 'backreference.unset', '\\g{1}', null];

        yield 'a reference to a later name' => ['/\\k<n>(?<n>a)/', 'backreference.unset', '\\k<n>', null];

        yield 'a covered member' => ['/[a-z_\\d0-9]/', 'class.duplicate', '[a-z_\\d0-9]', '[a-z_\\d]'];

        yield 'a member twice' => ['/[abca]/', 'class.duplicate', '[abca]', '[abc]'];

        yield 'both cases with i' => ['/[aA]/i', 'class.duplicate', '[aA]', '[a]'];

        yield 'one member' => ['/[.]/', 'class.single', '[.]', '\\.'];

        yield 'digits' => ['/[0-9]+/', 'class.digits', '[0-9]', '\\d'];

        yield 'single characters' => ['/(?:a|b|\\d)/', 'alternation.characters', 'a|b|\\d', '[ab\\d]'];

        yield 'a lazy end' => ['/a.+?/', 'quantifier.lazyAtEnd', '.+?', '.'];

        yield 'a lazy end with a minimum' => ['/a\\d{2,}?/', 'quantifier.lazyAtEnd', '\\d{2,}?', '\\d{2}'];

        yield 'a lazy end in a group' => ['/a(b*?)/', 'quantifier.lazyAtEnd', 'b*?', ''];

        yield 'U makes it lazy' => ['/a\\d+/U', 'quantifier.lazyAtEnd', '\\d+', '\\d'];

        yield 'four in a row' => ['/\\d\\d\\d\\d/', 'quantifier.mergeable', '\\d\\d\\d\\d', '\\d{4}'];

        yield 'a and a*' => ['/xaa*y/', 'quantifier.mergeable', 'aa*', 'a+'];

        yield 'counted parts' => ['/a{2}a{3,}/', 'quantifier.mergeable', 'a{2}a{3,}', 'a{5,}'];

        yield 'a plain group' => ['/(?:ab)c/', 'group.redundant', '(?:ab)', 'ab'];

        yield 'a repeated plain group' => ['/(?:a)+/', 'group.redundant', '(?:a)+', 'a+'];

        yield 'an empty group' => ['/a(?:)b/', 'group.empty', '(?:)', ''];

        yield '{1}' => ['/ab{1}/', 'quantifier.redundant', 'b{1}', 'b'];

        yield '{0}' => ['/ab{0}c/', 'quantifier.zero', 'b{0}', ''];

        yield 'a repeat of nothing' => ['/(a*)*b/', 'quantifier.emptyRepeat', '(a*)*', null];

        yield 'a branch twice' => ['/(?:ab|cd|ab)/', 'alternation.duplicate', 'ab', null];

        yield 'é in a class without u' => ['/[éa]/', 'unicode.multibyteWithoutU', '[\\xc3\\xa9a]', null];

        yield 'я repeated without u' => ['/я+/', 'unicode.multibyteWithoutU', '\\x8f+', null];

        yield 'i without letters' => ['/\\d+/i', 'modifier.unused', 'i', ''];

        yield 's without a dot' => ['/^a$/s', 'modifier.unused', 's', ''];

        yield 'm without anchors' => ['/a.b/m', 'modifier.unused', 'm', ''];

        yield 'ReDoS' => ['/^(a+)+$/', 'redos', '(a+)+', '(a+)++'];
    }

    #[Test]
    #[DataProvider('provideKeepsQuietCases')]
    public function keepsQuiet(string $pattern): void
    {
        $this->assertSame([], array_map(
            static fn (Finding $finding): string => $finding->rule . ': ' . $finding->part,
            RegularExpression::fromPattern($pattern)->lint(),
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeepsQuietCases(): iterable
    {
        yield 'trimming both ends' => ['/^\\s+|\\s+$/'];

        yield 'anchored branches' => ['/^a|^b|c$/'];

        yield '^ in multiline mode' => ['/a\\n^b/m'];

        yield '^ switched to multiline' => ['/a\\n(?m)^b/'];

        yield '\\Z before a line break' => ['/a\\Z\\n/'];

        yield '$ before a line break' => ['/a$\\n/'];

        yield '^ in a lookbehind' => ['/a(?<=^a)/'];

        yield 'a repeated reference' => ['/(?:\\1?(a))+/'];

        yield 'a reference after its group' => ['/(a)\\1/'];

        yield 'a called group' => ['/(?1)(a^b)?/'];

        yield 'a lazy part followed by more' => ['/a.+?b/'];

        yield 'a lazy part in a lookahead' => ['/a(?=b+?)/'];

        yield 'a lazy part in a repeat' => ['/(?:a+?)+/'];

        yield 'a lazy part made greedy by U' => ['/a\\d+?/U'];

        yield 'a counted repeat in U mode' => ['/ab{2}/U'];

        yield 'an option in a group' => ['/(?:(?i)a)b/'];

        yield 'a group with an option' => ['/(?i:a)b/'];

        yield 'a needed group' => ['/(?:ab)+/'];

        yield 'a group for a definition' => ['/(?<n>a){0}(?&n)/'];

        yield 'three in a row' => ['/aaa/'];

        yield 'lazy and greedy' => ['/a+?a*/'];

        yield 'a negative class' => ['/[^a]/'];

        yield 'digits with u' => ['/[0-9]/u'];

        yield 'é with u' => ['/[éa]+é+/u'];

        yield 'é not repeated' => ['/é/'];

        yield 'a bar between other characters' => ['/[|,;]/'];

        yield 'a plain range' => ['/[a-zA-Z0-9_-]/'];

        yield 'i with letters' => ['/\\d+x/i'];

        yield 'i with a reference' => ['/(\\d)\\1/i'];

        yield 'D with $' => ['/^a$/D'];

        yield 'a capture repeated once at most' => ['/(a)?/'];

        yield 'different branches' => ['/(?:ab|c)d/'];
    }

    #[Test]
    public function aMultibyteClassWithoutUIsAnError(): void
    {
        $finding = RegularExpression::fromPattern('/[é]/')->lint()[0];

        $this->assertSame(Finding::ERROR, $finding->severity);
    }

    /**
     * The rules are tried on every pattern of the PCRE2 test suite and of the corpus of real
     * patterns, against the suite's subjects and strings made from each pattern:
     * - a part said never to match changes nothing when it is (*FAIL);
     * - the fix of a simplification matches all the same, groups included.
     */
    #[Test]
    public function keepsItsWordOnThePcreTestSuite(): void
    {
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        $generator = new StringGenerator(attempts: 20, randomizer: new Randomizer(new Mt19937(7)), maxLength: 2000);
        $problems = [];
        $checked = 0;

        foreach (self::cases() as [$regex, $subjects]) {
            $findings = $regex->lint(0);
            $canonical = (string) $regex->syntaxTree();
            $strings = $subjects;

            for ($i = 0; $findings !== [] && $i < 8; ++$i) {
                foreach ([$regex->generate(...), $regex->generateNonMatching(...)] as $make) {
                    try {
                        $strings[] = $make(generator: $generator);
                    } catch (Throwable) {
                    }
                }
            }

            $before = null;

            foreach ($findings as $finding) {
                $never = in_array($finding->rule, ['anchor.impossible', 'backreference.unset'], true);
                $same = $finding->fix !== null && ($finding->severity === Finding::INFO || $finding->rule === 'quantifier.zero')
                    && !in_array($finding->rule, ['modifier.unused', 'group.quantifiedCapture'], true);

                // a part written twice cannot be told apart in the text
                if (!$never && !$same || substr_count($canonical, $finding->part) !== 1) {
                    continue;
                }

                $changed = substr_replace($canonical, $never ? '(*FAIL)' : $finding->fix, (int) strpos($canonical, $finding->part), strlen($finding->part));
                $before ??= self::results($canonical, $regex->modifiers, $strings);
                ++$checked;

                if (self::results($changed, $regex->modifiers, $strings) !== $before) {
                    $problems[] = json_encode([$finding->rule, $canonical, $changed], JSON_INVALID_UTF8_SUBSTITUTE);
                }
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(250, $checked);
        $this->assertSame([], array_slice($problems, 0, 20));
    }
}
