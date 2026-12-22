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
                $this->send(['id' => null, 'error' => ['code' => self::PARSE_ERROR, 'message' => 'Not JSON']]);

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
            return ['id' => null, 'error' => ['code' => self::INVALID_REQUEST, 'message' => 'Not a request']];
        }

        if (!array_key_exists('id', $message)) {
            return null;
        }

        $id = is_int($message['id']) || is_string($message['id']) ? $message['id'] : null;
        $method = $message['method'] ?? null;

        if ($id === null || !is_string($method)) {
            return ['id' => $id, 'error' => ['code' => self::INVALID_REQUEST, 'message' => 'Not a request']];
        }

        $parameters = is_array($message['params'] ?? null) ? $message['params'] : [];
        $meta = is_array($parameters['_meta'] ?? null) ? $parameters['_meta'] : [];
        $version = $meta[self::VERSION_KEY] ?? null;

        if ($version !== null && $version !== self::MODERN) {
            return ['id' => $id, 'error' => ['code' => self::UNSUPPORTED_VERSION, 'message' => 'Unsupported protocol version', 'data' => [
                'supported' => [self::MODERN, ...self::LEGACY],
                'requested' => $version,
            ]]];
        }

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($parameters),
                'server/discover' => [
                    'supportedVersions' => [self::MODERN],
                    'capabilities' => ['tools' => new stdClass()],
                    'instructions' => self::INSTRUCTIONS,
                    ...self::cached(),
                ],
                'ping' => [],
                'tools/list' => ['tools' => $this->list(), ...$version === null ? [] : self::cached()],
                'tools/call' => $this->call($parameters),
                default => null,
            };
        } catch (Throwable $exception) {
            // one bad call does not take the server down
            return ['id' => $id, 'error' => ['code' => self::INTERNAL_ERROR, 'message' => $exception->getMessage()]];
        }

        if ($result === null) {
            return $method === 'tools/call'
                ? ['id' => $id, 'error' => ['code' => self::INVALID_PARAMETERS, 'message' => 'Unknown tool']]
                : ['id' => $id, 'error' => ['code' => self::METHOD_NOT_FOUND, 'message' => 'Method not found: ' . $method]];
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
