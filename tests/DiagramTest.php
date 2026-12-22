<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use EugeneErg\RegularExpression\Diagram\Diagram;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Ecma262\Corpora;

use function array_slice;
use function count;

use const ENT_QUOTES;
use const ENT_XML1;
use const LIBXML_PARSEHUGE;
use const PREG_SET_ORDER;

/**
 * @internal
 */
final class DiagramTest extends TestCase
{
    /**
     * @return list<string> the texts drawn, in order
     */
    private static function texts(string $svg): array
    {
        preg_match_all('{<text[^>]*>(.*?)</text>}', $svg, $texts);

        return array_map(static fn (string $text): string => html_entity_decode($text, ENT_QUOTES|ENT_XML1), $texts[1]);
    }

    /**
     * @param list<string> $texts
     */
    #[Test]
    #[DataProvider('provideDrawsCases')]
    public function draws(string $pattern, array $texts): void
    {
        $this->assertSame($texts, self::texts((new Diagram())->svg(RegularExpression::fromPattern($pattern))));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideDrawsCases(): iterable
    {
        yield 'letters together' => ['/abc/', ['"abc"']];

        yield 'nothing' => ['//', []];

        yield 'a branch of nothing' => ['/a|/', ['"a"']];

        yield 'groups' => ['/(?<year>\\d{4})-(\\d)?/', ['group 1 "year"', 'digit', '4 times', '"-"', 'group 2', 'digit']];

        yield 'repeats' => ['/a*?b++c{2,}d{0,3}e{2,3}+/', [
            '"a"', 'as few as possible', '"b"', 'never given back', '"c"', '2 or more times', '"d"', 'up to 3 times', '"e"', '2 to 3 times, never given back',
        ]];

        yield 'lazy by U' => ['/a*b*?/U', ['"a"', 'as few as possible', '"b"']];

        yield 'ends' => ['/^a$/', ['start', '"a"', 'end, \\n allowed']];

        yield 'with D' => ['/^a$/D', ['start', '"a"', 'end']];

        yield 'of lines' => ['/^a$/m', ['start of line', '"a"', 'end of line']];

        yield 'a dot' => ['/.(?s:.)/', ['any but line break', 'with s', 'any character']];

        yield 'classes' => ['/[a-z\\d_][^"]/', ['one of', 'a–z, digit, "_"', 'any but """']];

        yield 'what is not seen' => ['/\\n\\x{A0}\\x{200B}/u', ['"\\n\\x{A0}\\x{200B}"']];

        yield 'bytes' => ['/\\xFF/', ['"\\xFF"']];

        yield 'lookarounds' => ['/(?=a)(?<!b)/', ['followed by', '"a"', 'not preceded by', '"b"']];

        yield 'calls' => ['/(a)\\1(?1)(?R)?/', ['group 1', '"a"', 'same text as group 1', 'as group 1', 'the whole pattern']];

        yield 'conditions' => ['/(a)?(?(1)b|c)(?(?=d)e)/', [
            'group 1', '"a"', 'if group 1 is set', 'then', '"b"', 'else', '"c"', 'if', 'followed by', '"d"', 'then', '"e"', 'else',
        ]];

        yield 'definitions' => ['/(?(DEFINE)(?<x>a))(?&x)/', ['definitions, passed by', 'group 1 "x"', '"a"', 'as group "x"']];

        yield 'in any case' => ['/a/i', ['"a"', 'i: letters in any case']];

        yield 'a verb and an option' => ['/(*UTF)a(*SKIP)b/', ['(*UTF)', '"a"', '(*SKIP)', '"b"']];
    }

    #[Test]
    public function tellsInWordsWhatABoxTakes(): void
    {
        $svg = (new Diagram())->svg(RegularExpression::fromPattern('/[a-f]/'));

        $this->assertStringContainsString('<title>a character from &quot;a&quot;–&quot;f&quot;</title>', $svg);
        $this->assertStringContainsString('<title>/[a-f]/</title>', $svg);
    }

    #[Test]
    public function goesOnInTheNextRow(): void
    {
        $regex = RegularExpression::fromPattern('/' . str_repeat('\\d[a-z]', 10) . '/');
        $size = static fn (string $svg): array => preg_match('{width="(\\d+)" height="(\\d+)"}', $svg, $match) === 1 ? [(int) $match[1], (int) $match[2]] : [0, 0];
        $wide = $size((new Diagram(width: 5000))->svg($regex));
        $narrow = $size((new Diagram(width: 500))->svg($regex));

        $this->assertLessThan(700, $narrow[0]);
        $this->assertGreaterThan(1500, $wide[0]);
        $this->assertGreaterThan(2 * $wide[1], $narrow[1]);
    }

    /**
     * Every pattern of both corpora gives an SVG that is XML, with every box inside it.
     */
    #[Test]
    public function drawsEveryPattern(): void
    {
        $diagram = new Diagram();
        $wrong = [];
        $drawn = 0;

        foreach (Corpora::patterns() as [$regex]) {
            $svg = $diagram->svg($regex);
            ++$drawn;

            if ($svg === '' || !@(new DOMDocument())->loadXML($svg, LIBXML_PARSEHUGE) || preg_match('{width="(\\d+)" height="(\\d+)"}', $svg, $size) !== 1) {
                $wrong[] = 'not XML: ' . $regex;

                continue;
            }

            preg_match_all('{<rect (?:class="frame" )?x="(-?\\d+)" y="(-?\\d+)" width="(\\d+)" height="(\\d+)"}', $svg, $boxes, PREG_SET_ORDER);

            foreach ($boxes as $box) {
                if ($box[1] < 0 || $box[2] < 0 || (int) $box[1] + (int) $box[3] > (int) $size[1] || (int) $box[2] + (int) $box[4] > (int) $size[2]) {
                    $wrong[] = 'a box outside: ' . $regex;

                    break;
                }
            }
        }

        $this->assertGreaterThan(3000, $drawn);
        $this->assertSame([], array_slice($wrong, 0, 10), count($wrong) . ' wrong');
    }
}
