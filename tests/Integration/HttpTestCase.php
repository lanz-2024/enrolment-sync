<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

/**
 * Talks to a real PHP server process, started for each test.
 */
abstract class HttpTestCase extends ImportTestCase
{
    private const string ROOT = __DIR__ . '/../..';

    protected string $storage;

    private string $address;

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir() . '/enrolment-sync-' . bin2hex(random_bytes(6));
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        $files = glob($this->storage . '/{imports/*/*,app_secret}', GLOB_BRACE);
        array_map(unlink(...), $files === false ? [] : $files);
        $directories = glob($this->storage . '/imports/*');
        array_map(rmdir(...), $directories === false ? [] : $directories);
        @rmdir($this->storage . '/imports');
        @rmdir($this->storage);
        parent::tearDown();
    }

    /**
     * @param array<string, string> $env        overrides
     * @param list<string>          $phpOptions
     */
    protected function startServer(array $env = [], array $phpOptions = []): void
    {
        $this->stopServer();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $this->address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $log = $this->file('');
        // The same error settings as in docker-compose.yml.
        $errorSettings = ['-d', 'display_errors=0', '-d', 'log_errors=1'];
        $server = proc_open(
            [PHP_BINARY, ...$errorSettings, ...$phpOptions, '-S', $this->address, self::ROOT . '/public/index.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            env_vars: $env + ['STORAGE_DIR' => $this->storage] + getenv(),
        );
        self::assertIsResource($server);
        $this->server = $server;

        $deadline = microtime(true) + 20;
        while (($probe = @stream_socket_client('tcp://' . $this->address, timeout: 1)) === false) {
            self::assertLessThan($deadline, microtime(true), 'the server did not start: ' . file_get_contents($log));
            usleep(20_000);
        }
        fclose($probe);
    }

    private function stopServer(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    /**
     * @param list<string> $headers
     *
     * @return array{int, string, string} status, body, raw headers
     */
    protected function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 300,
        ]]);
        $stream = fopen("http://{$this->address}{$path}", 'rb', false, $context);
        self::assertNotFalse($stream);
        $response = (string) stream_get_contents($stream);
        /** @var list<string> $lines */
        $lines = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);

        return [(int) explode(' ', $lines[0])[1], $response, implode("\n", $lines)];
    }

    /**
     * @return array{int, array<string, mixed>} status and decoded body
     */
    protected function get(string $path): array
    {
        [$status, $body] = $this->request('GET', $path);

        return [$status, self::decode($body)];
    }

    /**
     * @param list<string> $headers
     *
     * @return array{int, array<string, mixed>}
     */
    protected function upload(
        string $file,
        bool $keepMissing = false,
        string $name = 'export.csv',
        array $headers = [],
    ): array {
        $boundary = 'b' . bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$name}\"\r\n"
            . "Content-Type: text/csv\r\n\r\n" . file_get_contents($file) . "\r\n";
        if ($keepMissing) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"keepMissing\"\r\n\r\n1\r\n";
        }
        [$status, $response] = $this->request(
            'POST',
            '/api/imports',
            $body . "--{$boundary}--\r\n",
            ["Content-Type: multipart/form-data; boundary={$boundary}", ...$headers],
        );

        return [$status, self::decode($response)];
    }

    /**
     * @param list<string> $headers
     *
     * @return array{int, array<string, mixed>}
     */
    protected function applyPreview(string $id, mixed $token, array $headers = []): array
    {
        [$status, $response] = $this->request(
            'POST',
            "/api/imports/{$id}/apply",
            json_encode(['token' => $token], JSON_THROW_ON_ERROR),
            ['Content-Type: application/json', ...$headers],
        );

        return [$status, self::decode($response)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);
        self::assertIsArray($data, "not JSON: {$json}");

        /** @var array<string, mixed> */
        return $data;
    }
}
