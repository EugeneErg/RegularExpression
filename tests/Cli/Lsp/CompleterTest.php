<?php

declare(strict_types=1);

namespace Tests\Cli\Lsp;

use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * What is offered where the cursor, written ¦, is.
 *
 * @internal
 */
final class CompleterTest extends TestCase
{
    use Conversation;

    /**
     * @return array<string, string> the code after each item is taken, by label
     */
    private static function complete(string $code): array
    {
        $at = (int) strpos($code, '¦');
        $line = substr($code, 0, $at) . substr($code, $at + strlen('¦'));

        /** @var list<array{label: string, detail: string, textEdit: array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}}> $items */
        $items = self::talk($line, [['id' => 2, 'method' => 'textDocument/completion', 'params' => [
            'textDocument' => ['uri' => self::URI],
            'position' => ['line' => 1, 'character' => $at],
        ]]], ['reDoS' => false])[2]['result'];
        $taken = [];

        foreach ($items as $item) {
            ['start' => $start, 'end' => $end] = $item['textEdit']['range'];
            self::assertSame([1, 1], [$start['line'], $end['line']]);
            self::assertNotSame('', $item['detail'], $item['label']);
            $taken[$item['label']] = substr($line, 0, $start['character']) . $item['textEdit']['newText'] . substr($line, $end['character']);
        }

        return $taken;
    }

    #[Test]
    #[DataProvider('provideCompletesCases')]
    public function completes(string $code, string $label, string $expected): void
    {
        $taken = self::complete($code);

        $this->assertArrayHasKey($label, $taken);
        $this->assertSame($expected, $taken[$label]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideCompletesCases(): iterable
    {
        yield 'an escape' => ['preg_match(\'/^\\¦/\', $x);', '\\d', 'preg_match(\'/^\\d/\', $x);'];

        yield 'an escape that takes the quote' => ['preg_match(\'\\¦\')', '\\w', 'preg_match(\'\\w\')'];

        yield 'in double quotes' => ['preg_match("/\\¦/", $x);', '\\d', 'preg_match("/\\\\d/", $x);'];

        yield 'a property' => ['preg_match(\'/\\p{L¦/u\', $x);', 'Lu', 'preg_match(\'/\\p{Lu}/u\', $x);'];

        yield 'a property closed already' => ['preg_match(\'/\\P{^¦}/u\', $x);', 'Greek', 'preg_match(\'/\\P{^Greek}/u\', $x);'];

        yield 'a POSIX class' => ['preg_match(\'/[[:a¦]/\', $x);', 'alpha', 'preg_match(\'/[[:alpha:]]/\', $x);'];

        yield 'a group' => ['preg_match(\'/(?¦)/\', $x);', '(?:', 'preg_match(\'/(?:)/\', $x);'];

        yield 'a verb' => ['preg_match(\'/a(*S¦/\', $x);', '(*SKIP)', 'preg_match(\'/a(*SKIP)/\', $x);'];

        yield 'a verb closed already' => ['preg_match(\'/a(*¦)/\', $x);', '(*SKIP)', 'preg_match(\'/a(*SKIP)/\', $x);'];

        yield 'a name' => ['preg_match(\'/(?<year>\\d)\\k<¦/\', $x);', 'year', 'preg_match(\'/(?<year>\\d)\\k<year>/\', $x);'];

        yield 'a name in \\g{}' => ['preg_match(\'/(?P<year>\\d)\\g{y¦}/\', $x);', 'year', 'preg_match(\'/(?P<year>\\d)\\g{year}/\', $x);'];

        yield 'a call' => ['preg_match(\'/(?<year>\\d)(?&¦/\', $x);', 'year', 'preg_match(\'/(?<year>\\d)(?&year)/\', $x);'];

        yield 'a condition' => ['preg_match(\'/(?<year>\\d)?(?(<¦a|b)/\', $x);', 'year', 'preg_match(\'/(?<year>\\d)?(?(<year>)a|b)/\', $x);'];

        yield 'a group by its number' => ['preg_match(\'/(a)[(](?:b)(?<c>c)\\¦/\', $x);', '\\2', 'preg_match(\'/(a)[(](?:b)(?<c>c)\\2/\', $x);'];

        yield 'a modifier' => ['preg_match(\'/a/i¦\', $x);', 'u', 'preg_match(\'/a/iu\', $x);'];

        yield 'a modifier after a brace' => ['preg_match(\'{a}¦\', $x);', 'D', 'preg_match(\'{a}D\', $x);'];

        yield 'a pattern without delimiters' => ['new \\EugeneErg\\RegularExpression\\RegularExpression(\'a\\¦\');', '\\d', 'new \\EugeneErg\\RegularExpression\\RegularExpression(\'a\\d\');'];

        yield 'a rule of Laravel' => ['[\'a\' => \'required|regex:/^\\¦/\'];', '\\d', '[\'a\' => \'required|regex:/^\\d/\'];'];
    }

    #[Test]
    #[DataProvider('provideOffersNothingCases')]
    public function offersNothing(string $code): void
    {
        $this->assertSame([], self::complete($code));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOffersNothingCases(): iterable
    {
        yield 'after a letter' => ['preg_match(\'/a¦/\', $x);'];

        yield 'after a backslash that is escaped' => ['preg_match(\'/a\\\\\\\\¦/\', $x);'];

        yield 'in another string' => ['$s = \'a\\¦\';'];

        yield 'outside the string' => ['preg_match(\'/a/\', ¦$x);'];

        yield 'a group in a class' => ['preg_match(\'/[(?¦]/\', $x);'];

        yield 'a call where no group has a name' => ['preg_match(\'/(a)(?&¦)/\', $x);'];
    }

    #[Test]
    public function offersInAClassWhatAClassTakes(): void
    {
        $taken = self::complete('preg_match(\'/[a\\¦]/\', $x);');

        $this->assertArrayHasKey('\\d', $taken);
        $this->assertArrayNotHasKey('\\b', $taken);
        $this->assertArrayNotHasKey('\\1', $taken);
    }

    #[Test]
    public function doesNotOfferAModifierTwice(): void
    {
        $this->assertArrayNotHasKey('i', self::complete('preg_match(\'/a/i¦\', $x);'));
    }

    /**
     * What is taken compiles, where it is whole as it stands.
     */
    #[Test]
    public function offersWhatCompiles(): void
    {
        $tried = 0;

        foreach (['/\\¦/u', '/[\\¦]/u', '/\\p{¦}/u', '/\\p{¦/u', '/[[:¦]/', '/a(*¦/', '/a/¦', '/(?<n>a)\\k<¦/', '/(?<n>a)(?&¦/', '/(?<n>a)\\¦/'] as $pattern) {
            foreach (self::complete('preg_match(\'' . $pattern . '\', $x);') as $label => $code) {
                if (preg_match('/[{<]$/', $label) === 1) {
                    // \p{ and \k< go on
                    continue;
                }

                ++$tried;
                RegularExpression::fromPattern(substr($code, strlen('preg_match(\''), -strlen('\', $x);')));
            }
        }

        $this->assertGreaterThan(200, $tried);
    }
}
