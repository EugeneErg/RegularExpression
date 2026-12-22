<?php

declare(strict_types=1);

namespace Tests\Cli\Lsp;

use EugeneErg\RegularExpression\Cli\Application;

use function ini_get;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * An editor that speaks to the language server.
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
trait Conversation
{
    private const URI = 'file:///code.php';

    /**
     * An editor opens a file: the answers after the first are the diagnostics and what the messages bring.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $options
     *
     * @return list<Message>
     */
    private static function talk(string $code, array $messages = [], array $options = []): array
    {
        [$exit, $answers] = self::converse([
            ['id' => 1, 'method' => 'initialize', 'params' => ['initializationOptions' => $options]],
            ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => self::URI, 'version' => 1, 'text' => "<?php\n" . $code]]],
            ...$messages,
            ['id' => 99, 'method' => 'shutdown'],
            ['method' => 'exit'],
        ]);
        self::assertSame(0, $exit);

        return $answers;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param string $kind a stream in memory never tells that more is waiting, a temporary one always does
     *
     * @return array{int, list<Message>}
     */
    private static function converse(array $messages, string $kind = 'php://memory'): array
    {
        $streams = [];

        for ($i = 0; $i < 3; ++$i) {
            $stream = fopen($kind, 'w+');
            self::assertIsResource($stream);
            $streams[] = $stream;
        }

        [$input, $output, $errors] = $streams;

        foreach ($messages as $message) {
            $body = json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR);
            fwrite($input, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        }

        rewind($input);
        $display = (string) ini_get('display_errors');
        $exit = (new Application($output, $errors, $input))->run(['lsp']);
        ini_set('display_errors', $display);
        rewind($output);
        $answers = [];

        while (preg_match('{^Content-Length: (\\d+)}', (string) fgets($output), $length) === 1) {
            fgets($output);

            /** @var Message $answer */
            $answer = json_decode((string) stream_get_contents($output, max(0, (int) $length[1])), true, flags: JSON_THROW_ON_ERROR);
            $answers[] = $answer;
        }

        return [$exit, $answers];
    }
}
