<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Exception\SyncException;

/**
 * A Model Context Protocol server on stdio: one JSON-RPC message per line.
 *
 * Serves stateless clients, which name the protocol version in the _meta of every request, and
 * clients that open with an initialize handshake. Each request shows which kind it comes from.
 */
final class Server
{
    private const string MODERN = '2026-07-28';

    private const string LEGACY = '2025-11-25';

    private const string META = 'io.modelcontextprotocol/';

    private const array INFO = [
        'name' => 'enrolment-sync',
        'title' => 'Enrolment Sync',
        'version' => '1.0.0',
    ];

    private const string INSTRUCTIONS = 'Call preview_import first and show the user what would change. '
        . 'Call apply_import with the returned token only after they agree.';

    private const int CACHE_MILLISECONDS = 3_600_000;

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Whether a legacy client has introduced itself. */
    private bool $initialized = false;

    /**
     * @param resource $log
     */
    public function __construct(private readonly ImportTools $tools, private $log)
    {
    }

    /**
     * Answers requests until the input ends.
     *
     * @param resource $input
     * @param resource $output
     */
    public function run($input, $output): void
    {
        while (($line = fgets($input)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $response = $this->handle($line);
            if ($response !== null) {
                fwrite($output, json_encode($response, self::JSON) . "\n");
                fflush($output);
            }
        }
    }

    /**
     * @return array<string, mixed>|null null when the message does not get an answer
     */
    private function handle(string $line): ?array
    {
        $id = null;
        try {
            $message = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ProtocolError(ProtocolError::PARSE_ERROR, 'Parse error: ' . json_last_error_msg());
            }
            if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
                throw new ProtocolError(ProtocolError::INVALID_REQUEST, 'Expected one JSON-RPC 2.0 message');
            }
            if (!array_key_exists('id', $message) || !array_key_exists('method', $message)) {
                // Notifications get no answer, and neither does an answer to something never asked.
                return null;
            }
            if (!is_string($message['id']) && !is_int($message['id'])) {
                throw new ProtocolError(ProtocolError::INVALID_REQUEST, 'id must be a string or a whole number');
            }
            $id = $message['id'];
            $params = $message['params'] ?? [];
            if (!is_string($message['method']) || !is_array($params)) {
                throw new ProtocolError(ProtocolError::INVALID_REQUEST, 'method or params has the wrong type');
            }

            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->dispatch($message['method'], $params)];
        } catch (ProtocolError $e) {
            $error = ['code' => $e->getCode(), 'message' => $e->getMessage()];
            if ($e->data !== null) {
                $error['data'] = $e->data;
            }
        } catch (\Throwable $e) {
            fwrite($this->log, $e . "\n");
            $error = ['code' => ProtocolError::INTERNAL_ERROR, 'message' => 'Internal error; see the server log'];
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>|\stdClass
     */
    private function dispatch(string $method, array $params): array|\stdClass
    {
        if ($method === 'initialize') {
            return $this->initialize();
        }

        $modern = $this->isModern($method, $params);
        $result = match (true) {
            $method === 'tools/list' => ['tools' => $this->tools->definitions()] + self::cacheable($modern),
            $method === 'tools/call' => $this->callTool($params),
            $method === 'server/discover' && $modern => $this->discover(),
            $method === 'ping' && !$modern => new \stdClass(),
            default => throw new ProtocolError(ProtocolError::METHOD_NOT_FOUND, "Method not found: {$method}"),
        };
        if (!$modern || !is_array($result)) {
            return $result;
        }

        return ['resultType' => 'complete'] + $result + ['_meta' => [self::META . 'serverInfo' => self::INFO]];
    }

    /**
     * Also rejects requests that fit neither revision.
     *
     * @param array<mixed> $params
     */
    private function isModern(string $method, array $params): bool
    {
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
        $version = $meta[self::META . 'protocolVersion'] ?? null;
        if ($version === null && $this->initialized && $method !== 'server/discover') {
            return false;
        }
        if (!is_string($version)) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, sprintf(
                'Invalid params: _meta needs %sprotocolVersion (or start with initialize for %s)',
                self::META,
                self::LEGACY,
            ));
        }
        if ($version !== self::MODERN) {
            throw new ProtocolError(ProtocolError::UNSUPPORTED_VERSION, 'Unsupported protocol version', [
                'supported' => [self::MODERN, self::LEGACY],
                'requested' => $version,
            ]);
        }
        if (!is_array($meta[self::META . 'clientCapabilities'] ?? null)) {
            throw new ProtocolError(
                ProtocolError::INVALID_PARAMS,
                'Invalid params: _meta needs ' . self::META . 'clientCapabilities',
            );
        }

        return true;
    }

    /**
     * A client that asked for another version learns from the answer which one it gets.
     *
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        $this->initialized = true;

        return [
            'protocolVersion' => self::LEGACY,
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => self::INFO,
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return [
            'supportedVersions' => [self::MODERN, self::LEGACY],
            'capabilities' => ['tools' => new \stdClass()],
            'instructions' => self::INSTRUCTIONS,
        ] + self::cacheable(true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function cacheable(bool $modern): array
    {
        return $modern ? ['ttlMs' => self::CACHE_MILLISECONDS, 'cacheScope' => 'public'] : [];
    }

    /**
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($arguments)) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, 'Invalid params: name or arguments');
        }
        if (!$this->tools->has($name)) {
            throw new ProtocolError(ProtocolError::INVALID_PARAMS, "Unknown tool: {$name}");
        }

        try {
            $result = $this->tools->call($name, $arguments);
        } catch (SyncException $e) {
            return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
        }

        return [
            'content' => [['type' => 'text', 'text' => json_encode($result, self::JSON)]],
            'structuredContent' => $result,
            'isError' => false,
        ];
    }
}
