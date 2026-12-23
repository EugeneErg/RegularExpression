<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Mcp;

use Composer\InstalledVersions;
use EugeneErg\RegularExpression\RegularExpressionException;
use JsonException;
use stdClass;
use Throwable;

use function array_is_list;
use function array_key_exists;
use function class_exists;
use function fflush;
use function fgets;
use function fwrite;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The Model Context Protocol over stdio, one JSON-RPC message a line: the tools a coding agent calls.
 *
 * Two eras of it are spoken: since 2026-07-28 there is no handshake and each request names its version
 * in _meta; clients before it start with initialize.
 *
 * @internal
 */
final class Server
{
    private const NAME = 'eugene-erg/regular-expression';

    private const MODERN = '2026-07-28';

    /**
     * the revisions with a handshake, the latest first.
     */
    private const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const VERSION_KEY = 'io.modelcontextprotocol/protocolVersion';

    private const PARSE_ERROR = -32700;

    private const INVALID_REQUEST = -32600;

    private const METHOD_NOT_FOUND = -32601;

    private const INVALID_PARAMETERS = -32602;

    private const INTERNAL_ERROR = -32603;

    private const UNSUPPORTED_VERSION = -32022;

    private const INSTRUCTIONS = 'PHP regular expressions (PCRE2), answered by running and proving, not by guessing. '
        . 'After writing or changing a pattern call regex_check; after a rewrite that must keep the meaning call regex_compare; '
        . 'for test data call regex_examples; before using a pattern in another language call regex_transpile. '
        . 'A string that is not UTF-8 is given as PHP code: PHP "\\xFF".';

    /**
     * @param resource $input
     * @param resource $output
     */
    public function __construct(private $input, private $output, private readonly Tools $tools = new Tools())
    {
    }

    private static function version(): string
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::NAME)
            ? InstalledVersions::getPrettyVersion(self::NAME) ?? 'dev'
            : 'dev';
    }

    /**
     * The list changes with a release of the library only.
     *
     * @return array{ttlMs: int, cacheScope: string}
     */
    private static function cached(): array
    {
        return ['ttlMs' => 3_600_000, 'cacheScope' => 'public'];
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>|null $data
     *
     * @return array<string, mixed>
     */
    private static function failure(int|string|null $id, int $code, string $message, array|null $data = null): array
    {
        return ['id' => $id, 'error' => ['code' => $code, 'message' => $message, ...$data === null ? [] : ['data' => $data]]];
    }

    /**
     * @return int the exit code: 0, as a client ends by closing the input
     */
    public function run(): int
    {
        while (($line = fgets($this->input)) !== false) {
            if (trim($line) === '') {
                continue;
            }

            try {
                $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->send(self::failure(null, self::PARSE_ERROR, 'Not JSON'));

                continue;
            }

            $answer = $this->handle($message);

            if ($answer !== null) {
                $this->send($answer);
            }
        }

        return 0;
    }

    /**
     * @return array<string, mixed>|null null for what is not answered: a notification
     */
    private function handle(mixed $message): array|null
    {
        if (!is_array($message) || array_is_list($message)) {
            return self::failure(null, self::INVALID_REQUEST, 'Not a request');
        }

        if (!array_key_exists('id', $message)) {
            return null;
        }

        $id = is_int($message['id']) || is_string($message['id']) ? $message['id'] : null;
        $method = $message['method'] ?? null;

        return $id === null || !is_string($method)
            ? self::failure($id, self::INVALID_REQUEST, 'Not a request')
            : $this->answer($id, $method, is_array($message['params'] ?? null) ? $message['params'] : []);
    }

    /**
     * @param array<mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function answer(int|string $id, string $method, array $parameters): array
    {
        $version = is_array($parameters['_meta'] ?? null) ? $parameters['_meta'][self::VERSION_KEY] ?? null : null;

        if ($version !== null && $version !== self::MODERN) {
            return self::failure($id, self::UNSUPPORTED_VERSION, 'Unsupported protocol version', [
                'supported' => [self::MODERN, ...self::LEGACY],
                'requested' => $version,
            ]);
        }

        try {
            $result = $this->result($method, $parameters, $version !== null);
        } catch (Throwable $exception) {
            // one bad call does not take the server down
            return self::failure($id, self::INTERNAL_ERROR, $exception->getMessage());
        }

        if ($result === null) {
            return $method === 'tools/call'
                ? self::failure($id, self::INVALID_PARAMETERS, 'Unknown tool')
                : self::failure($id, self::METHOD_NOT_FOUND, 'Method not found: ' . $method);
        }

        if ($version !== null || $method === 'server/discover') {
            $result = [
                'resultType' => 'complete',
                ...$result,
                '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => self::NAME, 'version' => self::version()]],
            ];
        }

        return ['id' => $id, 'result' => $result === [] ? new stdClass() : $result];
    }

    /**
     * @param array<mixed> $parameters
     * @param bool $modern the client names the revision with each request
     *
     * @return array<string, mixed>|null null: no such method, or no such tool
     */
    private function result(string $method, array $parameters, bool $modern): array|null
    {
        return match ($method) {
            'initialize' => $this->initialize($parameters),
            'server/discover' => [
                'supportedVersions' => [self::MODERN],
                'capabilities' => ['tools' => new stdClass()],
                'instructions' => self::INSTRUCTIONS,
                ...self::cached(),
            ],
            'ping' => [],
            'tools/list' => ['tools' => $this->list(), ...$modern ? self::cached() : []],
            'tools/call' => $this->call($parameters),
            default => null,
        };
    }

    /**
     * @param array<mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function initialize(array $parameters): array
    {
        $asked = $parameters['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($asked, self::LEGACY, true) ? $asked : self::LEGACY[0],
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => self::NAME, 'version' => self::version()],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(): array
    {
        $tools = [];

        foreach (Tools::definitions() as $name => $tool) {
            $tools[] = [
                'name' => $name,
                'title' => $tool['title'],
                'description' => $tool['description'],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $tool['properties'],
                    'required' => $tool['required'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ];
        }

        return $tools;
    }

    /**
     * @param array<mixed> $parameters
     *
     * @return array<string, mixed>|null null: no such tool
     */
    private function call(array $parameters): array|null
    {
        $name = $parameters['name'] ?? null;

        if (!is_string($name) || !isset(Tools::definitions()[$name])) {
            return null;
        }

        try {
            $answer = $this->tools->call($name, new Arguments(is_array($parameters['arguments'] ?? null) ? $parameters['arguments'] : []));
        } catch (InvalidArguments|RegularExpressionException $exception) {
            // the model reads it and may call again
            return ['content' => [['type' => 'text', 'text' => $exception->getMessage()]], 'isError' => true];
        }

        return ['content' => [['type' => 'text', 'text' => self::encode($answer)]], 'structuredContent' => $answer, 'isError' => false];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message): void
    {
        fwrite($this->output, self::encode(['jsonrpc' => '2.0', ...$message]) . "\n");
        fflush($this->output);
    }
}
