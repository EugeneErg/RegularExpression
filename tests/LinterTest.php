<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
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

        foreach (Linter::default()->lint(RegularExpression::fromPattern($pattern)) as $finding) {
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
        yield 'a lookahead that agrees, with i' => ['/(?=a)A/i', 'lookaround.redundant', '(?=a)', null];

        yield 'a negative lookahead that agrees' => ['/(?!a)b/', 'lookaround.redundant', '(?!a)', null];

        yield 'a call that never matches' => ['/(?1)(a^b)?/', 'pattern.impossible', '(?1)(a^b)?', null];

        yield 'parts far apart that contradict' => ['/^(?=.*\\d)[a-z]+$/D', 'pattern.impossible', '^(?=.*\\d)[a-z]+$', null];

        yield 'a lookbehind against what it follows' => ['/(?<=x)y(?<!xy)/', 'pattern.impossible', '(?<=x)y(?<!xy)', null];

        yield 'a branch within another' => ['/(?:\\w|\\d)-/', 'alternation.redundant', '\\d', null];

        yield 'a branch the class takes already' => ['/^(?:[\\w%]|%[0-9A-F]{2})*$/D', 'alternation.redundant', '%[0-9A-F]{2}', null];

        yield 'a branch tried too late' => ['/(?:cat|category)s?/', 'alternation.redundant', 'category', null];

        yield 'a lookahead already true' => ['/foo(?!bar)baz/', 'lookaround.redundant', '(?!bar)', null];

        yield 'a group left with nothing' => ['/^\\w+(\\d*)$/D', 'group.alwaysEmpty', '(\\d*)', null];

        yield 'a family in a class' => ["/[\u{1F468}\u{200D}\u{1F469}]/u", 'class.grapheme', "\u{1F468}\u{200D}\u{1F469}", null];

        yield 'a letter and its accent in a class' => ["/[ae\u{301}]/u", 'class.grapheme', "e\u{301}", null];

        yield 'no least number' => ['/a{,3}/', 'pcre.meaningChanges', '{,3}', '{0,3}'];

        yield 'spaces in braces' => ['/a{ 1, 3 }b/', 'pcre.meaningChanges', '{ 1, 3 }', '{1,3}'];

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

        yield 'a reference before its group' => ['/\\1(a)/', 'backreference.unset', '\\1', null];

        yield 'a reference inside its group' => ['/(a\\1)/', 'backreference.unset', '\\1', null];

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

        yield 'the dot of a host' => ['/^https?:\\/\\/www.example.com\\//', 'dot.unescaped', '.com', '\\.com'];

        yield 'the dot of an extension' => ['/^\\w+.php$/D', 'dot.unescaped', '.php', '\\.php'];

        yield 'the dot of several extensions' => ['/\\w.(?:jpg|png)$/D', 'dot.unescaped', '.(?:jpg|png)', '\\.(?:jpg|png)'];

        yield 'months in a class' => ['/^[1-12]$/D', 'class.numbers', '[1-12]', null];

        yield 'minutes in a class' => ['/^[0-59]$/D', 'class.numbers', '[0-59]', null];

        yield 'a byte in a class' => ['/^[0-255]$/D', 'class.numbers', '[0-255]', null];

        yield 'a count with a hyphen' => ['/^\\d{1-3}$/D', 'quantifier.asText', '\\d', '\\d{1,3}'];

        yield 'the edge of a word in a class' => ['/x[\\s\\b]/', 'class.backspace', '\\b', '\\x08'];

        yield 'a code point without u' => ['/\\x{e9}/', 'unicode.codePointWithoutU', '\\x{e9}', null];

        yield 'spaces in a row' => ['/a   b/', 'literal.spaces', '   ', ' {3}'];

        yield 'a lazy dot before a mark' => ['/"(.*?)"/', 'quantifier.lazyToClass', '.*?', '[^"\\n]*'];

        yield 'the same with s' => ['/".*?"/s', 'quantifier.lazyToClass', '.*?', '[^"]*'];

        yield 'a lazy repeat for nothing' => ['/a+?b/', 'quantifier.uselessLazy', 'a+?', 'a+'];

        yield 'a lazy part in a lookahead' => ['/a(?=b+?)/', 'lookaround.repeat', '(?=b+?)', '(?=b)'];

        yield 'lazy and greedy' => ['/a+?a*/', 'quantifier.uselessLazy', 'a+?', 'a+'];

        yield 'a lazy part in a repeat' => ['/(?:a+?)+/', 'quantifier.uselessLazy', 'a+?', 'a+'];

        yield 'a lookahead that goes on' => ['/^(?=.*\\d.*)[a-z0-9]+z/', 'lookaround.repeat', '(?=.*\\d.*)', '(?=.*\\d)'];

        yield 'a repeat of nothing' => ['/(a*)*b/', 'quantifier.emptyRepeat', '(a*)*', null];

        yield 'a branch twice' => ['/(?:ab|cd|ab)/', 'alternation.duplicate', 'ab', null];

        yield 'é in a class without u' => ['/[éa]/', 'unicode.multibyteWithoutU', '[\\xc3\\xa9a]', null];

        yield 'я repeated without u' => ['/я+/', 'unicode.multibyteWithoutU', '\\x8f+', null];

        yield 'i without letters' => ['/\\d+/i', 'modifier.unused', 'i', ''];

        yield 's without a dot' => ['/^a$/s', 'modifier.unused', 's', ''];

        yield 'm without anchors' => ['/a.b/m', 'modifier.unused', 'm', ''];

        yield 'ReDoS' => ['/^(a+)+$/', 'redos', '(a+)+', '(a+)++'];

        yield 'a possessive repeat before its own character' => ['/a*+a/', 'quantifier.possessiveImpossible', 'a*+', null];

        yield 'a possessive dot' => ['/.*+x/', 'quantifier.possessiveImpossible', '.*+', null];

        yield 'a possessive class with i' => ['/[a-z]*+B/i', 'quantifier.possessiveImpossible', '[a-z]*+', null];

        yield 'a lookahead against what follows' => ['/(?=a)b/', 'lookaround.impossible', '(?=a)', null];

        yield 'a negative lookahead against what follows' => ['/(?!\\d)5/', 'lookaround.impossible', '(?!\\d)', null];

        yield 'a lookbehind against what precedes' => ['/x(?<=b)/', 'lookaround.impossible', '(?<=b)', null];

        yield '\\b between letters' => ['/a\\bb/', 'anchor.impossibleBoundary', '\\b', null];

        yield '\\B between a letter and punctuation' => ['/a\\B!/', 'anchor.impossibleBoundary', '\\B', null];

        yield '$ before a letter' => ['/a$b/', 'anchor.impossible', '$', null];

        yield '^ after a letter in m mode' => ['/a^b/m', 'anchor.impossible', '^', null];

        yield 'a shorter branch first' => ['/(?:dog|dogs)/', 'alternation.unreachable', 'dogs', null];

        yield 'any character as a choice' => ['/(.|\\n)+/', 'alternation.dotNewline', '.|\\n', '[\\s\\S]'];

        yield 'a repeated assertion' => ['/(?=a)+a/', 'quantifier.assertion', '(?=a)+', '(?=a)'];

        yield 'an optional assertion' => ['/(?=a)?b/', 'quantifier.assertion', '(?=a)?', ''];

        yield 'a property without u' => ['/\\p{L}+/', 'unicode.propertyWithoutU', '\\p{L}', null];

        yield 'a reference in a class' => ['/[\\1a]/', 'class.octalReference', '\\1', null];

        yield 'x without spaces' => ['/a+b/x', 'modifier.unused', 'x', ''];

        yield 'an option already on' => ['/(?i)a/i', 'modifier.redundant', '(?i)', null];

        yield '$ that lets a line break through' => ['/^\\d+$/', 'anchor.dollarNewline', '$', '\\z'];

        yield 'an empty branch' => ['/x(?:ab|)/', 'alternation.empty', '(?:ab|)', '(?:ab)?'];

        yield 'an empty branch first' => ['/x(?:|a)/', 'alternation.empty', '(?:|a)', 'a??'];

        yield 'a range of one' => ['/[a-ax]/', 'class.singleRange', 'a-a', 'a'];

        yield 'an empty capture' => ['/x()y/', 'group.emptyCapture', '()', null];

        yield 'an invisible character' => ["/a\u{200B}b/u", 'literal.invisible', '\\x{200b}', '\\x{200b}'];
    }

    #[Test]
    #[DataProvider('provideKeepsQuietCases')]
    public function keepsQuiet(string $pattern): void
    {
        $this->assertSame([], array_map(
            static fn (Finding $finding): string => $finding->rule . ': ' . $finding->part,
            Linter::default()->lint(RegularExpression::fromPattern($pattern)),
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideKeepsQuietCases(): iterable
    {
        yield 'dots that are escaped, or any character' => ['/x\\.com|a.comb|b.c/'];

        yield 'digits in a class' => ['/[02-9][1-35-7]/'];

        yield 'a backspace among control characters' => ['/[^"\\n\\t\\b]x/'];

        yield 'bytes from one to another' => ['/[^\\x{80}-\\x{F7}]/'];

        yield 'a lazy repeat that is needed' => ['/<b>(.*?)<\\/b>/'];

        yield 'branches anchored as meant' => ['/^a_|_b_|_c$|^d$/'];

        yield 'the same at either end' => ['/^[_ ]|[\\r\\n]|[_ ]$/'];

        yield 'characters taken out at the ends and between' => ['/^[0-9_-]+|[^a-z0-9_-]+|[_-]+$/'];

        yield 'never, on purpose' => ['/(?!)/'];

        yield 'an invisible class' => ['/[\\x{200B}\\x{200D}]/u'];

        yield 'letters with accents of their own' => ["/[\u{E1}\u{E9}]/u"];

        yield 'branches that overlap and both count' => ['/(?:ab|a)b/'];

        yield 'a lookahead that decides' => ['/\\w+(?!x)\\w/'];

        yield 'braces as text' => ['/\\{,3\\}/'];

        yield 'braces in a class' => ['/[{,3}]/'];

        yield 'trimming both ends' => ['/^\\s+|\\s+$/'];

        yield 'anchored branches' => ['/^a|^b|c$/'];

        yield '^ in multiline mode' => ['/a\\n^b/m'];

        yield '^ switched to multiline' => ['/a\\n(?m)^b/'];

        yield '\\Z before a line break' => ['/a\\Z\\n/'];

        yield '$ before a line break' => ['/a$\\n/'];

        yield '^ in a lookbehind' => ['/a(?<=^a)/'];

        yield 'a repeated reference' => ['/(?:\\1?(a))+/'];

        yield 'a reference after its group' => ['/(a)\\1/'];

        yield 'a called group' => ['/(?1)?(a^b)?/'];

        yield 'a lazy part followed by more' => ['/a.+?b/'];

        yield 'a lazy part made greedy by U' => ['/a\\d+?/U'];

        yield 'a counted repeat in U mode' => ['/ab{2}/U'];

        yield 'an option in a group' => ['/(?:(?i)a)b/'];

        yield 'a group with an option' => ['/(?i:a)b/'];

        yield 'a needed group' => ['/(?:ab)+/'];

        yield 'a group for a definition' => ['/(?<n>a){0}(?&n)/'];

        yield 'three in a row' => ['/aaa/'];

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

        yield 'a possessive repeat before another character' => ['/a*+b/'];

        yield 'a bounded possessive repeat' => ['/a{1,3}+a/'];

        yield 'a possessive dot before a line break' => ['/.*+\\n/'];

        yield '\\b between a letter and a space' => ['/a\\b /'];

        yield '$ before a line break in m mode' => ['/a$\\n/m'];

        yield '^ after a line break' => ['/a\\n^b/m'];

        yield 'the longer branch first' => ['/(?:dogs|dog)/'];

        yield 'a shorter branch with more after' => ['/(?:dog|dogs)!/'];

        yield 'a property with u' => ['/\\p{L}+/u'];

        yield 'x with spaces' => ['/a + b/x'];

        yield 'an option switched' => ['/(?i)a/'];

        yield '$ with D' => ['/^\\d+$/D'];

        yield 'an empty capture for a condition' => ['/()?(?(1)a|b)/'];
    }

    #[Test]
    public function ofTwoBranchesThatMakeEachOtherNeedlessOneIsReported(): void
    {
        $findings = Linter::default()->without('alternation.characters')->lint(RegularExpression::fromPattern('/^(?:[a-f]|[f-m]|[fa-e])x/'), 0);

        $this->assertSame(['[fa-e]'], array_map(static fn (Finding $finding): string => $finding->part, $findings));
    }

    #[Test]
    public function aMultibyteClassWithoutUIsAnError(): void
    {
        $finding = Linter::default()->lint(RegularExpression::fromPattern('/[é]/'))[0];

        $this->assertSame(Finding::ERROR, $finding->severity);
    }

    #[Test]
    public function saysThePartAsItIsWritten(): void
    {
        $find = static fn (string $pattern): Finding => Linter::default()->lint(RegularExpression::fromPattern($pattern))[0];

        $this->assertSame('(?:[ \\t-])', $find('/a(?:[ \\t-])/')->part);
        $this->assertSame('(\\w\\s?)*', $find('/^(\\w\\s?)*x/')->part);
        // over lines, and what cannot be seen
        $this->assertSame('(?:ab)', $find("/a(?:a # one\n b)c/x")->part);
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
            $findings = Linter::default()->lint($regex, 0);
            $strings = $subjects;

            for ($i = 0; $findings !== [] && $i < 8; ++$i) {
                foreach ([$generator->generate(...), $generator->generateNonMatching(...)] as $make) {
                    try {
                        $strings[] = $make($regex);
                    } catch (Throwable) {
                    }
                }
            }

            $before = null;

            foreach ($findings as $finding) {
                $never = in_array($finding->rule, ['anchor.impossible', 'anchor.impossibleBoundary', 'backreference.unset', 'quantifier.possessiveImpossible', 'lookaround.impossible'], true);
                $same = $finding->fix !== null && ($finding->severity === Finding::INFO || $finding->rule === 'quantifier.zero')
                    && !in_array($finding->rule, ['modifier.unused', 'group.quantifiedCapture', 'anchor.dollarNewline'], true);

                if (!$never && !$same || $finding->offset === null || $finding->length === null) {
                    continue;
                }

                $bytes = static fn (int $characters): int => $regex->isUtf() ? strlen(mb_substr($regex->pattern, 0, $characters)) : $characters;
                $from = $bytes($finding->offset);
                $changed = substr_replace($regex->pattern, $never ? '(*FAIL)' : $finding->fix, $from, $bytes($finding->offset + $finding->length) - $from);
                $before ??= self::results($regex->pattern, $regex->modifiers, $strings);
                ++$checked;

                if (self::results($changed, $regex->modifiers, $strings) !== $before) {
                    $problems[] = json_encode([$finding->rule, $regex->pattern, $changed], JSON_INVALID_UTF8_SUBSTITUTE);
                }
            }
        }

        ini_set('pcre.jit', $jit);

        $this->assertGreaterThan(250, $checked);
        $this->assertSame([], array_slice($problems, 0, 20));
    }
}
