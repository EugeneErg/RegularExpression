<?php

declare(strict_types=1);

namespace Tests\Cli\Lsp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The language server spoken to as an editor does.
 *
 * @phpstan-type Range array{start: array{line: int, character: int}, end: array{line: int, character: int}}
 * @phpstan-type Diagnostic array{range: Range, severity: int, code: string}
 * @phpstan-type Message array{
 *     id: int|string,
 *     params: array{version: int, diagnostics: list<Diagnostic>},
 *     error: array{code: int},
 *     result: mixed,
 * }
 *
 * @internal
 */
final class ServerTest extends TestCase
{
    use Conversation;

    /**
     * @param array{start: array{line: int, character: int}, end: array{line: int, character: int}} $range
     */
    private static function cut(string $code, array $range): string
    {
        self::assertSame([1, 1], [$range['start']['line'], $range['end']['line']]);

        return self::units($code, $range['start']['character'], $range['end']['character'] - $range['start']['character']);
    }

    /**
     * A part of a line as the protocol counts it: in UTF-16 code units.
     */
    private static function units(string $line, int $from, int $length): string
    {
        return (string) iconv('UTF-16LE', 'UTF-8', substr((string) iconv('UTF-8', 'UTF-16LE', $line), 2 * $from, 2 * $length));
    }

    #[Test]
    #[DataProvider('provideFindsCases')]
    public function finds(string $code, string $rule, int $severity, string $at): void
    {
        [, $published] = self::talk($code);
        $found = array_values(array_filter($published['params']['diagnostics'], static fn (array $diagnostic): bool => $diagnostic['code'] === $rule));

        $this->assertCount(1, $found);
        $this->assertSame([$severity, $at], [$found[0]['severity'], self::cut($code, $found[0]['range'])]);
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function provideFindsCases(): iterable
    {
        yield 'after characters of two and four bytes' => ['$ж = "😀"; preg_match(\'/^[A-z]/\', $x);', 'class.suspiciousRange', 2, 'A-z'];

        yield 'with escapes of a string in double quotes' => ['preg_match("/\\\\\\\\\\u{e9}\\x41[A-z]/u", $x);', 'class.suspiciousRange', 2, 'A-z'];

        yield 'with an escaped quote' => ['preg_match(\'/it\\\'s[A-z]/\', $x);', 'class.suspiciousRange', 2, 'A-z'];

        yield 'a pattern without delimiters' => ['new \\EugeneErg\\RegularExpression\\RegularExpression(\'[A-z]\');', 'class.suspiciousRange', 2, 'A-z'];

        yield 'a pattern that does not compile' => ['preg_match(\'/ab)c/\', $x);', 'invalid', 1, ')'];

        yield 'a quantifier of nothing' => ['preg_match("/a**+/", $x);', 'invalid', 1, '*'];

        yield 'a range the wrong way' => ['preg_match("/[b-a]/", $x);', 'invalid', 1, 'a'];

        yield 'a name used twice' => ['preg_match("/(?<n>a)(?<m>b)(?<n>c)/", $x);', 'invalid', 1, '>'];

        yield 'a rule of Laravel' => ['[\'a\' => \'required|regex:/^[A-z]$/D\'];', 'class.suspiciousRange', 2, 'A-z'];

        yield 'a replacement' => ['preg_replace(\'/(a)/\', \'$2\', $x);', 'replacement', 2, '\'$2\''];

        yield 'a note' => ['preg_match(\'/a[.]/\', $x);', 'class.single', 4, '[.]'];

        yield 'a concatenation: the call' => ['preg_match(\'/[A\' . \'-z]/\', $x);', 'class.suspiciousRange', 2, 'preg_match(\'/[A\' . \'-z]/\', $x)'];

        yield 'code not finished' => ['preg_match(\'/[A-z]/\', $x); foo(', 'class.suspiciousRange', 2, 'A-z'];
    }

    #[Test]
    #[DataProvider('provideFixesCases')]
    public function fixes(string $code, string $title, string $fixed): void
    {
        $messages = self::talk($code, [['id' => 2, 'method' => 'textDocument/codeAction', 'params' => [
            'textDocument' => ['uri' => self::URI],
            'range' => ['start' => ['line' => 1, 'character' => 0], 'end' => ['line' => 1, 'character' => 500]],
        ]]]);

        /** @var list<array{title: string, edit: array{changes: array<string, list<array{range: Range, newText: string}>>}}> $result */
        $result = $messages[2]['result'];
        $actions = array_column($result, null, 'title');

        $this->assertArrayHasKey($title, $actions);
        $edit = $actions[$title]['edit']['changes'][self::URI][0];

        $this->assertSame($fixed, self::units($code, 0, $edit['range']['start']['character']) . $edit['newText'] . self::units($code, $edit['range']['end']['character'], 1000));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideFixesCases(): iterable
    {
        yield 'a part' => ['preg_match(\'/^[A-z]+/\', $x);', 'Replace A-z with A-Za-z', 'preg_match(\'/^[A-Za-z]+/\', $x);'];

        yield 'in double quotes' => ['preg_match("/^a$/", $x);', 'Replace $ with \\z', 'preg_match("/^a\\\\z/", $x);'];

        yield 'after an escaped delimiter' => ['preg_match(\'/^é\\/\\/[A-z]+/u\', $x);', 'Replace A-z with A-Za-z', 'preg_match(\'/^é\\/\\/[A-Za-z]+/u\', $x);'];

        yield 'after letters, without u' => ['preg_match(\'/^é[A-z]+/\', $x);', 'Replace A-z with A-Za-z', 'preg_match(\'/^é[A-Za-z]+/\', $x);'];

        yield 'the whole pattern' => ['preg_match(\'/(?:a|b)[.]/\', $x);', 'Simplify, proven to match the same: /[ab]\\./', 'preg_match(\'/[ab]\\./\', $x);'];

        yield 'over lines' => [
            'preg_match(\'/^https?:\\/\\/(?<host>[a-z0-9.-]+)\\/(?<rest>.*)$/D\', $x);',
            'Lay the pattern out over lines, with comments',
            "preg_match('/\n    ^                     # the start of the string\n    http\n    s?                    # \"s\" — optional\n    :\\/\\/\n    (?<host>[a-z0-9.-]+)  # group 1 \"host\": a character from \"a\"–\"z\", \"0\"–\"9\", \".\" or \"-\" — one or more times\n    \\/\n    (?<rest>.*)           # group 2 \"rest\": any character except a line break — any number of times\n    \$                     # the end of the string, or before a line break at its end\n/Dx', \$x);",
        ];
    }

    #[Test]
    public function tellsAPatternInWords(): void
    {
        $hover = static fn (int $character): array => ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
            'textDocument' => ['uri' => self::URI],
            'position' => ['line' => 1, 'character' => $character],
        ]];
        $messages = self::talk('preg_match(\'/^ab?$/\', $x);', [$hover(14), $hover(1)]);

        $words = json_encode($messages[2]['result'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('the start of the string', $words);
        $this->assertStringContainsString('**Matches**', $words);
        $this->assertStringContainsString('**Does not**', $words);
        $this->assertNull($messages[3]['result']);
    }

    #[Test]
    public function completesWhatIsBeingWritten(): void
    {
        $messages = self::talk('preg_match(\'/\\/\', $x);', [['id' => 2, 'method' => 'textDocument/completion', 'params' => [
            'textDocument' => ['uri' => self::URI],
            'position' => ['line' => 1, 'character' => 14],
        ]]]);

        /** @var list<array{label: string, detail: string}> $items */
        $items = $messages[2]['result'];

        $this->assertSame(['\\d', 'a digit'], [$items[0]['label'], $items[0]['detail']]);
    }

    #[Test]
    public function followsTheFileAsItChanges(): void
    {
        $messages = self::talk('preg_match(\'/[A-z]/\', $x);', [
            ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => self::URI, 'version' => 2],
                'contentChanges' => [['text' => "<?php\npreg_match('/a+/', \$x);"]],
            ]],
            ['method' => 'textDocument/didClose', 'params' => ['textDocument' => ['uri' => self::URI]]],
        ]);

        $this->assertNotSame([], $messages[1]['params']['diagnostics']);
        $this->assertSame([2, []], [$messages[2]['params']['version'], $messages[2]['params']['diagnostics']]);
        $this->assertSame([], $messages[3]['params']['diagnostics']);
    }

    #[Test]
    public function doesNotCheckWhatIsOutdatedAlready(): void
    {
        $change = static fn (int $version, string $pattern): array => ['method' => 'textDocument/didChange', 'params' => [
            'textDocument' => ['uri' => self::URI, 'version' => $version],
            'contentChanges' => [['text' => "<?php\npreg_match('/" . $pattern . "/', \$x);"]],
        ]];
        [, $messages] = self::converse([
            ['id' => 1, 'method' => 'initialize', 'params' => []],
            ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => self::URI, 'version' => 1, 'text' => '<?php']]],
            $change(2, '[A-z]'),
            $change(3, 'a+'),
        ], 'php://temp');

        $this->assertCount(2, $messages);
        $this->assertSame([3, []], [$messages[1]['params']['version'], $messages[1]['params']['diagnostics']]);
    }

    #[Test]
    public function takesTheSettings(): void
    {
        [, $published] = self::talk('preg_match(\'/^(a+)+[.][A-z]$/\', $x);', options: ['lintSimplifications' => false, 'reDoS' => false, 'lintWithout' => ['class.suspiciousRange']]);

        $this->assertSame([], $published['params']['diagnostics']);
    }

    #[Test]
    public function keepsToTheProtocol(): void
    {
        [$exit, $messages] = self::converse([
            ['id' => 1, 'method' => 'textDocument/hover', 'params' => []],
            ['id' => 2, 'method' => 'initialize', 'params' => []],
            ['id' => 'three', 'method' => 'textDocument/definition', 'params' => []],
            ['method' => '$/cancelRequest', 'params' => ['id' => 9]],
            ['id' => 4, 'method' => 'shutdown'],
            ['id' => 5, 'method' => 'textDocument/hover', 'params' => []],
            ['method' => 'exit'],
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame([1, 2, 'three', 4, 5], array_column($messages, 'id'));
        $this->assertSame([-32002, -32601, -32600], [$messages[0]['error']['code'], $messages[2]['error']['code'], $messages[4]['error']['code']]);
        $this->assertStringContainsString('"hoverProvider":true', json_encode($messages[1]['result'], JSON_THROW_ON_ERROR));
        $this->assertSame(1, self::converse([['method' => 'exit']])[0], 'without a shutdown');
        $this->assertSame(1, self::converse([])[0], 'the editor went away');
    }
}
