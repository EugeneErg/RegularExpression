<?php

declare(strict_types=1);

namespace Tests\Cli\Mcp;

use EugeneErg\RegularExpression\Cli\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_column;
use function explode;
use function implode;
use function ini_get;
use function json_decode;
use function json_encode;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PCRE_VERSION;

/**
 * The server spoken to as a client does, in both eras of the protocol.
 *
 * @phpstan-type Message array{
 *     id: int|string|null,
 *     result: array{
 *         protocolVersion: string,
 *         supportedVersions: list<string>,
 *         resultType: string,
 *         ttlMs: int,
 *         tools: list<array{name: string, description: string, inputSchema: array{required: list<string>, properties: array<string, mixed>}}>,
 *         content: list<array{type: string, text: string}>,
 *         structuredContent: array<string, mixed>,
 *         isError: bool,
 *     },
 *     error: array{code: int, message: string, data: array{supported: list<string>, requested: string}},
 * }
 *
 * @internal
 */
final class ServerTest extends TestCase
{
    private const META = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => []]];

    /**
     * @param list<string> $lines
     *
     * @return list<Message>
     */
    private static function converse(array $lines): array
    {
        $streams = [];

        for ($i = 0; $i < 3; ++$i) {
            $stream = fopen('php://memory', 'w+');
            self::assertIsResource($stream);
            $streams[] = $stream;
        }

        [$input, $output, $errors] = $streams;
        fwrite($input, implode("\n", $lines) . "\n");
        rewind($input);
        $display = (string) ini_get('display_errors');
        self::assertSame(0, (new Application($output, $errors, $input))->run(['mcp']));
        ini_set('display_errors', $display);
        rewind($output);
        $answers = [];

        foreach (explode("\n", trim((string) stream_get_contents($output))) as $line) {
            if ($line !== '') {
                /** @var Message $answer */
                $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $answers[] = $answer;
            }
        }

        return $answers;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function request(int|string $id, string $method, array $parameters = []): string
    {
        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $parameters], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $expected
     */
    #[Test]
    #[DataProvider('provideAnswersCases')]
    public function answers(string $tool, array $arguments, array|null $expected): void
    {
        [$answer] = self::converse([self::request(1, 'tools/call', ['name' => $tool, 'arguments' => $arguments])]);

        $this->assertFalse($answer['result']['isError']);
        $this->assertSame($answer['result']['structuredContent'], json_decode($answer['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));

        if ($expected === null) {
            $this->assertSame(['12'], $answer['result']['structuredContent']['matching']);
        } else {
            $this->assertSame($expected, $answer['result']['structuredContent']);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>|null}>
     */
    public static function provideAnswersCases(): iterable
    {
        yield 'check: not a pattern' => ['regex_check', ['pattern' => '/(/'], [
            'valid' => false, 'error' => 'preg_match(): Compilation failed: missing closing parenthesis at offset 1', 'pcre' => PCRE_VERSION,
        ]];

        yield 'check: nothing wrong' => ['regex_check', ['pattern' => '/^a+$/D'], ['valid' => true, 'findings' => [], 'redos' => [], 'pcre' => PCRE_VERSION]];

        yield 'test' => ['regex_test', ['pattern' => '/(?<year>\\d+)(x)?/', 'subjects' => ['in 1984', 'never']], ['results' => [
            ['subject' => 'in 1984', 'matched' => true, 'groups' => [
                0 => ['text' => '1984', 'offset' => 3], 'year' => ['text' => '1984', 'offset' => 3], 1 => ['text' => '1984', 'offset' => 3],
            ]],
            ['subject' => 'never', 'matched' => false],
        ]]];

        yield 'compare: the same' => ['regex_compare', ['first' => '/a|b/', 'second' => '/[ab]/'], ['same' => true, 'proven' => true]];

        yield 'compare: not the same' => ['regex_compare', ['first' => '/^\\d+$/', 'second' => '/^\\d+$/D'], [
            'same' => false, 'example' => "0\n", 'relation' => 'the first finds a match wherever the second does, and in more strings',
        ]];

        yield 'compare: groups aside' => ['regex_compare', ['first' => '/(a)/', 'second' => '/a/', 'groups' => false], ['same' => true, 'proven' => true]];

        yield 'compare: unknown' => ['regex_compare', ['first' => '/(a)\\1/', 'second' => '/aa/'], ['same' => null, 'reason' => 'it cannot be proven with \\g{1}']];

        yield 'examples: numbers stay strings' => ['regex_examples', ['pattern' => '/12/', 'count' => 1, 'seed' => 1, 'max_length' => 2], null];

        yield 'explain' => ['regex_explain', ['pattern' => '/a/'], ['explanation' => '- "a"', 'needs_pcre2' => '10.30']];

        yield 'format' => ['regex_format', ['pattern' => '/^a+$/'], ['pattern' => "/\n    ^   # the start of the string\n    a+  # \"a\" — one or more times\n    \$   # the end of the string, or before a line break at its end\n/x"]];

        yield 'simplify' => ['regex_simplify', ['pattern' => '/[0-9]/'], ['pattern' => '/\\d/', 'changes' => ['[0-9] becomes \\d'], 'proven' => true]];

        yield 'transpile' => ['regex_transpile', ['pattern' => '/^a++$/D', 'to' => 'go'], [
            'possible' => true, 'pattern' => '^a+\\z', 'code' => 'regexp.MustCompile(`^a+\\z`)', 'notes' => [],
        ]];

        yield 'transpile: impossible' => ['regex_transpile', ['pattern' => '/a(?=b)/', 'to' => 'go'], [
            'possible' => false, 'issues' => [['offset' => 1, 'length' => 5, 'construct' => '(?=b)', 'reason' => 'Go has no lookarounds']],
        ]];

        yield 'from JavaScript' => ['regex_from_javascript', ['pattern' => '^\\d+$'], ['possible' => true, 'pattern' => '/^[0-9]+$/Du']];
    }

    #[Test]
    public function findsMistakesAndReDoS(): void
    {
        [$answer] = self::converse([self::request(1, 'tools/call', ['name' => 'regex_check', 'arguments' => ['pattern' => '/^(?:a+)+[A-z]$/D']])]);
        $found = json_encode($answer['result']['structuredContent'], JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('"rule":"class.suspiciousRange","part":"A-z"', $found);
        $this->assertStringContainsString('"kind":"exponential"', $found);
        $this->assertStringContainsString('"attack":"aaaa', $found);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('provideTellsTheModelWhatIsWrongCases')]
    public function tellsTheModelWhatIsWrong(string $tool, array $arguments, string $message): void
    {
        [$answer] = self::converse([self::request(1, 'tools/call', ['name' => $tool, 'arguments' => $arguments])]);

        $this->assertTrue($answer['result']['isError']);
        $this->assertStringContainsString($message, $answer['result']['content'][0]['text']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideTellsTheModelWhatIsWrongCases(): iterable
    {
        yield 'no argument' => ['regex_explain', [], 'pattern: a string is needed'];

        yield 'not a pattern' => ['regex_explain', ['pattern' => '/(/'], 'missing closing parenthesis'];

        yield 'no delimiters' => ['regex_test', ['pattern' => 'abc', 'subjects' => ['a']], 'Delimiter must not be'];

        yield 'not a list' => ['regex_test', ['pattern' => '/a/', 'subjects' => 'a'], 'subjects: a list of 1 to 50 strings is needed'];

        yield 'not strings' => ['regex_test', ['pattern' => '/a/', 'subjects' => [1]], 'subjects: only strings are taken'];

        yield 'too many' => ['regex_examples', ['pattern' => '/a/', 'count' => 1000], 'count: a whole number from 0 to 50 is needed'];

        yield 'lengths' => ['regex_examples', ['pattern' => '/a/', 'min_length' => 3, 'max_length' => 2], 'min_length: more than max_length'];

        yield 'not a boolean' => ['regex_compare', ['first' => '/a/', 'second' => '/a/', 'groups' => 'no'], 'groups: true or false is needed'];

        yield 'no language' => ['regex_transpile', ['pattern' => '/a/', 'to' => 'perl'], 'to: one of javascript, python, go, rust is needed'];
    }

    #[Test]
    public function speaksWithoutAHandshake(): void
    {
        $answers = self::converse([
            self::request('a', 'server/discover', self::META),
            self::request('b', 'tools/list', self::META),
            self::request('c', 'tools/call', ['name' => 'regex_explain', 'arguments' => ['pattern' => '/a/'], ...self::META]),
            self::request('d', 'tools/list', ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '1900-01-01']]),
        ]);

        $this->assertSame(['a', 'b', 'c', 'd'], array_column($answers, 'id'));
        $this->assertSame(['2026-07-28'], $answers[0]['result']['supportedVersions']);
        $this->assertSame(['complete', 'complete', 'complete'], [$answers[0]['result']['resultType'], $answers[1]['result']['resultType'], $answers[2]['result']['resultType']]);
        $this->assertGreaterThan(0, $answers[1]['result']['ttlMs']);
        $this->assertSame([-32022, '1900-01-01'], [$answers[3]['error']['code'], $answers[3]['error']['data']['requested']]);
        $this->assertContains('2026-07-28', $answers[3]['error']['data']['supported']);
    }

    #[Test]
    public function speaksWithAHandshake(): void
    {
        $answers = self::converse([
            self::request(1, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]),
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            self::request(2, 'ping'),
            self::request(3, 'tools/list'),
            self::request(4, 'initialize', ['protocolVersion' => '2099-01-01']),
        ]);

        $this->assertSame([1, 2, 3, 4], array_column($answers, 'id'), 'a notification is not answered');
        $this->assertSame('2025-06-18', $answers[0]['result']['protocolVersion']);
        $this->assertArrayNotHasKey('resultType', $answers[2]['result']);
        $this->assertSame('2025-11-25', $answers[3]['result']['protocolVersion']);

        foreach ($answers[2]['result']['tools'] as $tool) {
            $this->assertMatchesRegularExpression('{^regex_[a-z_]+$}', $tool['name']);
            $this->assertSame([], array_diff($tool['inputSchema']['required'], array_keys($tool['inputSchema']['properties'])));
        }
    }

    #[Test]
    public function outlivesWhatItCannotAnswer(): void
    {
        $answers = self::converse([
            'not JSON',
            '',
            '[]',
            '{"jsonrpc":"2.0","id":1}',
            self::request(2, 'resources/list'),
            self::request(3, 'tools/call', ['name' => 'no_such_tool']),
            self::request(4, 'ping'),
        ]);

        $this->assertSame([-32700, -32600, -32600, -32601, -32602], array_column(array_column($answers, 'error'), 'code'));
        $this->assertSame(4, $answers[5]['id']);
    }
}
