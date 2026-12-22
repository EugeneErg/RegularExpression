<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\Integration\PatternCalls;
use JsonException;
use Throwable;
use ValueError;

use function count;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function strlen;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * vendor/bin/regex lsp: a language server over the standard input and output, for editors to show
 * the findings of the linter as the code is written, a pattern in words under the cursor, and fixes.
 *
 * @internal
 */
final class Server
{
    private const METHOD_NOT_FOUND = -32601;

    private const INTERNAL_ERROR = -32603;

    private const NOT_INITIALIZED = -32002;

    private const INVALID_REQUEST = -32600;

    /**
     * microseconds given to the editor after a change: it asks for completions right away, which should not
     * wait for the file to be checked.
     */
    private const PAUSE = 40_000;

    /**
     * @var array<string, Document>
     */
    private array $documents = [];

    /**
     * @var array<string, true> the files changed since they were last checked
     */
    private array $changed = [];

    private Adviser $adviser;

    private PatternCalls $calls;

    private bool $initialized = false;

    private bool $shutDown = false;

    private readonly Completer $completer;

    /**
     * @param resource $input
     * @param resource $output
     */
    public function __construct(private $input, private $output)
    {
        $this->adviser = new Adviser();
        $this->calls = new PatternCalls();
        $this->completer = new Completer();
    }

    /**
     * @param array<mixed> $parameters
     */
    private static function offset(Document $document, array $parameters, string ...$path): int
    {
        $line = self::value($parameters, ...[...array_values($path), 'line']);
        $character = self::value($parameters, ...[...array_values($path), 'character']);

        return $document->text->offset(is_int($line) ? $line : 0, is_int($character) ? $character : 0);
    }

    /**
     * @param array<mixed> $from
     */
    private static function string(array $from, string ...$path): string
    {
        $value = self::value($from, ...$path);

        return \is_string($value) ? $value : '';
    }

    /**
     * @param array<mixed> $from
     */
    private static function value(array $from, string ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($from) || !isset($from[$key])) {
                return null;
            }

            $from = $from[$key];
        }

        return $from;
    }

    /**
     * @return int the exit code: 0 after a shutdown, 1 when the editor went away without one
     */
    public function run(): int
    {
        while (($message = $this->receive()) !== null) {
            if (($message['method'] ?? null) === 'exit') {
                return $this->shutDown ? 0 : 1;
            }

            $this->handle($message);

            // while keys are being pressed only the last state of a file is worth checking
            if (!$this->waiting()) {
                $this->check();
            }
        }

        return 1;
    }

    /**
     * @param array<mixed> $message
     */
    private function handle(array $message): void
    {
        $method = \is_string($message['method'] ?? null) ? $message['method'] : null;
        $id = $message['id'] ?? null;

        if ($method === null) {
            return;
        }

        $parameters = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            if ($id === null) {
                $this->notified($method, $parameters);

                return;
            }

            $error = match (true) {
                $this->shutDown => self::INVALID_REQUEST,
                !$this->initialized && $method !== 'initialize' => self::NOT_INITIALIZED,
                !in_array($method, ['initialize', 'shutdown', 'textDocument/hover', 'textDocument/codeAction', 'textDocument/completion'], true) => self::METHOD_NOT_FOUND,
                default => null,
            };
            $this->send(['id' => $id, ...$error === null
                ? ['result' => $this->answer($method, $parameters)]
                : ['error' => ['code' => $error, 'message' => $method . ' cannot be answered']]]);
        } catch (Throwable $exception) {
            // one bad pattern does not take the server down
            if ($id !== null) {
                $this->send(['id' => $id, 'error' => ['code' => self::INTERNAL_ERROR, 'message' => $exception->getMessage()]]);
            }
        }
    }

    /**
     * @param array<mixed> $parameters
     */
    private function answer(string $method, array $parameters): mixed
    {
        if ($method === 'initialize') {
            return $this->initialize($parameters);
        }

        if ($method === 'shutdown') {
            $this->shutDown = true;

            return null;
        }

        $document = $this->documents[self::string($parameters, 'textDocument', 'uri')] ?? null;

        if ($method === 'textDocument/hover') {
            return $document === null ? null : $this->adviser->hover($document, self::offset($document, $parameters, 'position'));
        }

        if ($method === 'textDocument/completion') {
            return $document === null ? [] : $this->completer->complete($document, self::offset($document, $parameters, 'position'));
        }

        return $document === null ? [] : $this->adviser->actions(
            $document,
            self::offset($document, $parameters, 'range', 'start'),
            self::offset($document, $parameters, 'range', 'end'),
        );
    }

    /**
     * @param array<mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function initialize(array $parameters): array
    {
        $this->initialized = true;
        $options = is_array($parameters['initializationOptions'] ?? null) ? $parameters['initializationOptions'] : [];
        $seconds = $options['reDoSSeconds'] ?? 0.3;
        $without = is_array($options['lintWithout'] ?? null) ? $options['lintWithout'] : [];
        $calls = is_array($options['calls'] ?? null) ? $options['calls'] : [];
        $this->calls = new PatternCalls(array_values(array_filter($calls, is_string(...))));
        $this->adviser = new Adviser(
            ($options['lintSimplifications'] ?? true) !== false,
            ($options['reDoS'] ?? true) === false || !is_int($seconds) && !is_float($seconds) ? 0.0 : (float) $seconds,
            array_values(array_filter($without, is_string(...))),
            \is_string($options['php'] ?? null) ? $options['php'] : null,
        );

        return [
            'capabilities' => [
                // the whole text at each change
                'textDocumentSync' => ['openClose' => true, 'change' => 1],
                'hoverProvider' => true,
                'completionProvider' => ['triggerCharacters' => ['\\', '{', ':', '?', '<', '&', '*', '/', '#', '~']],
                'codeActionProvider' => ['codeActionKinds' => ['quickfix', 'refactor.rewrite']],
            ],
            'serverInfo' => ['name' => 'eugene-erg/regular-expression'],
        ];
    }

    /**
     * @param array<mixed> $parameters
     */
    private function notified(string $method, array $parameters): void
    {
        $uri = self::string($parameters, 'textDocument', 'uri');
        $version = self::value($parameters, 'textDocument', 'version');

        if ($method === 'textDocument/didOpen') {
            $this->open($uri, self::string($parameters, 'textDocument', 'text'), $version);
        } elseif ($method === 'textDocument/didChange') {
            $changes = is_array($parameters['contentChanges'] ?? null) ? array_values($parameters['contentChanges']) : [];
            $last = $changes[count($changes) - 1] ?? null;

            if (is_array($last) && \is_string($last['text'] ?? null)) {
                $this->open($uri, $last['text'], $version);
            }
        } elseif ($method === 'textDocument/didClose') {
            unset($this->documents[$uri], $this->changed[$uri]);
            $this->send(['method' => 'textDocument/publishDiagnostics', 'params' => ['uri' => $uri, 'diagnostics' => []]]);
        }
    }

    private function open(string $uri, string $text, mixed $version): void
    {
        $this->documents[$uri] = new Document($uri, $text, is_int($version) ? $version : null, $this->calls);
        $this->changed[$uri] = true;
    }

    private function check(): void
    {
        foreach (array_keys($this->changed) as $uri) {
            unset($this->changed[$uri]);
            $document = $this->documents[$uri];

            try {
                $diagnostics = $this->adviser->diagnostics($document);
            } catch (Throwable) {
                continue;
            }

            $this->send(['method' => 'textDocument/publishDiagnostics', 'params' => [
                'uri' => $uri,
                ...$document->version === null ? [] : ['version' => $document->version],
                'diagnostics' => $diagnostics,
            ]]);
        }
    }

    /**
     * Whether the editor has sent more already.
     */
    private function waiting(): bool
    {
        $read = [$this->input];
        $write = $except = null;

        try {
            return @stream_select($read, $write, $except, 0, $this->changed === [] ? 0 : self::PAUSE) > 0 && !feof($this->input);
        } catch (ValueError) {
            // a stream in memory cannot be waited for
            return false;
        }
    }

    /**
     * @return array<mixed>|null null at the end of the input
     */
    private function receive(): array|null
    {
        $length = null;

        while (true) {
            $line = fgets($this->input);

            if ($line === false) {
                return null;
            }

            $line = rtrim($line, "\r\n");

            if ($line === '') {
                if ($length === null) {
                    continue;
                }

                break;
            }

            if (preg_match('{^Content-Length:\\s*(\\d+)}i', $line, $match) === 1) {
                $length = (int) $match[1];
            }
        }

        $body = $length === 0 ? '' : (string) stream_get_contents($this->input, $length);

        try {
            $message = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($message) ? $message : [];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message): void
    {
        $body = json_encode(['jsonrpc' => '2.0', ...$message], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        fwrite($this->output, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        fflush($this->output);
    }
}
