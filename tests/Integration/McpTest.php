<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use PHPUnit\Framework\Attributes\TestWith;

/**
 * Drives bin/mcp over its standard streams, like an MCP client.
 */
final class McpTest extends ImportTestCase
{
    private const string META = 'io.modelcontextprotocol/';

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stderr = '';

    private int $lastId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startServer();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    public function testLegacyHandshake(): void
    {
        $result = $this->initialize()['result'];
        self::assertSame('2025-11-25', $result['protocolVersion']);
        self::assertSame(['tools' => []], $result['capabilities']);
        self::assertSame('enrolment-sync', $result['serverInfo']['name']);

        $this->send('{"jsonrpc":"2.0","method":"notifications/initialized"}');

        // The notification got no answer, so the next message answers the ping.
        self::assertSame([], $this->request('ping')['result']);
        $list = $this->request('tools/list')['result'];
        self::assertSame(['tools'], array_keys($list));
        $this->assertTools($list['tools']);
    }

    public function testAnotherLegacyVersionIsAnsweredWithTheSupportedOne(): void
    {
        self::assertSame('2025-11-25', $this->initialize('2024-11-05')['result']['protocolVersion']);
    }

    public function testModernClientsNeedNoHandshake(): void
    {
        $discovered = $this->request('server/discover', self::modern())['result'];
        self::assertSame('complete', $discovered['resultType']);
        self::assertSame(['2026-07-28', '2025-11-25'], $discovered['supportedVersions']);
        self::assertSame(['public', 3_600_000], [$discovered['cacheScope'], $discovered['ttlMs']]);
        self::assertSame('enrolment-sync', $discovered['_meta'][self::META . 'serverInfo']['name']);

        $list = $this->request('tools/list', self::modern())['result'];
        self::assertSame(['complete', 'public'], [$list['resultType'], $list['cacheScope']]);
        $this->assertTools($list['tools']);

        // ping was removed in this revision.
        self::assertSame(-32601, $this->request('ping', self::modern())['error']['code']);
    }

    public function testUnsupportedAndMissingVersions(): void
    {
        self::assertSame(
            [
                'code' => -32022,
                'message' => 'Unsupported protocol version',
                'data' => ['supported' => ['2026-07-28', '2025-11-25'], 'requested' => '1900-01-01'],
            ],
            $this->request('tools/list', self::modern('1900-01-01'))['error'],
        );
        self::assertSame(-32602, $this->request('tools/list')['error']['code']);
        $withoutCapabilities = ['_meta' => [self::META . 'protocolVersion' => '2026-07-28']];
        self::assertSame(-32602, $this->request('tools/list', $withoutCapabilities)['error']['code']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testPreviewThenApply(bool $modern): void
    {
        $this->apply($this->csv(self::row(), self::row(email: 'gone@example.com')));
        if (!$modern) {
            $this->initialize();
        }
        $file = $this->csv(self::row(status: 'suspended'), self::row(email: 'x'));

        $result = $this->call('preview_import', ['path' => $file], $modern);
        self::assertFalse($result['isError']);
        self::assertSame($modern, isset($result['resultType']));
        $preview = $result['structuredContent'];
        self::assertSame($preview, json_decode($result['content'][0]['text'], true));
        self::assertSame([1, 1], [$preview['summary']['byAction']['update'], $preview['summary']['removals']]);
        self::assertSame(
            [['email' => 'gone@example.com', 'courseCode' => 'CS101', 'role' => 'student']],
            $preview['removals'],
        );
        self::assertSame([2, 'invalid_email'], [
            $preview['problemRows'][0]['line'],
            $preview['problemRows'][0]['reason'],
        ]);
        self::assertSame(2, $this->countRows('enrolments'));

        $result = $this->call('apply_import', ['path' => $file, 'token' => $preview['token']], $modern);

        self::assertFalse($result['isError']);
        self::assertSame(2, $result['structuredContent']['importRunId']);
        self::assertSame([['status' => 'suspended']], $this->query('SELECT status FROM enrolments'));
        self::assertSame('mcp', $this->query('SELECT source FROM import_runs ORDER BY id DESC')[0]['source']);
    }

    public function testApplyIsRefusedWithoutATokenForExactlyThisImport(): void
    {
        $this->apply($this->csv(self::row()));
        $file = $this->csv(self::row(), self::row(email: 'ben@example.com'));
        $other = $this->csv(self::row(), self::row(email: 'cy@example.com'));
        $token = $this->preview($file);

        $this->assertRefused('needs the token', ['path' => $file]);
        $this->assertRefused('needs the token', ['path' => $file, 'token' => '']);
        $this->assertRefused('malformed', ['path' => $file, 'token' => 'yes']);
        $this->assertRefused('does not belong', ['path' => $other, 'token' => $token]);
        $this->assertRefused('does not belong', ['path' => $file, 'token' => $token, 'keepMissing' => true]);

        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace('ben@', 'eve@', $contents));
        $this->assertRefused('does not belong', ['path' => $file, 'token' => $token]);

        file_put_contents($file, $contents);
        $this->apply($this->csv(self::row(status: 'suspended', updated: '2026-02-02T08:00:00')));
        $runs = $this->countRows('import_runs');
        $this->assertRefused('does not belong', ['path' => $file, 'token' => $token]);

        self::assertSame($runs, $this->countRows('import_runs'));
        self::assertSame(1, $this->countRows('enrolments'));
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $this->startServer(['PREVIEW_TOKEN_TTL' => '1']);
        $file = $this->csv(self::row());
        $token = $this->preview($file);
        sleep(2);

        $this->assertRefused('expired', ['path' => $file, 'token' => $token]);
        self::assertSame(0, $this->countRows('enrolments'));
    }

    public function testAPreviewShowsAtMostFiftyRowsAndRemovals(): void
    {
        $stored = $broken = [];
        for ($i = 0; $i < 60; $i++) {
            $stored[] = self::row(email: "user{$i}@example.com");
            $broken[] = self::row(email: "broken{$i}");
        }
        $this->apply($this->csv(...$stored));

        $preview = $this->call('preview_import', ['path' => $this->csv(self::row(), ...$broken)])['structuredContent'];

        self::assertSame([60, 60], [$preview['summary']['byAction']['skip'], $preview['summary']['removals']]);
        self::assertCount(50, $preview['problemRows']);
        self::assertCount(50, $preview['removals']);
    }

    public function testToolProblemsAreResultsThatTheModelCanRead(): void
    {
        $file = $this->csv(self::row());
        $problems = [
            'file not found' => ['path' => '/no/such.csv'],
            'missing required columns' => ['path' => $this->file("a,b\n")],
            'path must be' => [],
            'keepMissing must be' => ['path' => $file, 'keepMissing' => 'yes'],
            'unknown argument "dryRun"' => ['path' => $file, 'dryRun' => true],
        ];
        foreach ($problems as $message => $arguments) {
            $result = $this->call('preview_import', $arguments);
            self::assertTrue($result['isError']);
            self::assertStringContainsString($message, $result['content'][0]['text']);
        }
    }

    public function testAUrlIsNotAPath(): void
    {
        // PHP would open these itself: ftp fetches from another machine, phar reads inside an archive.
        foreach (['ftp://127.0.0.1/export.csv', 'phar:///tmp/a.phar/export.csv', 'file:///etc/hosts'] as $url) {
            $result = $this->call('preview_import', ['path' => $url]);
            self::assertTrue($result['isError'], $url);
            self::assertStringContainsString('not a URL', $result['content'][0]['text'], $url);
        }
    }

    public function testFilesOutsideTheImportRootAreRefused(): void
    {
        $outside = $this->csv(self::row());
        $root = sys_get_temp_dir() . '/import-root-' . bin2hex(random_bytes(6));
        mkdir($root);
        copy($outside, "{$root}/inside.csv");
        symlink($outside, "{$root}/link.csv");
        try {
            $this->startServer(['IMPORT_ROOT' => $root]);

            self::assertFalse($this->call('preview_import', ['path' => 'inside.csv'])['isError']);
            self::assertFalse($this->call('preview_import', ['path' => "{$root}/inside.csv"])['isError']);
            foreach ([$outside, '../' . basename($outside), 'link.csv', 'missing.csv', '.'] as $path) {
                $result = $this->call('preview_import', ['path' => $path]);
                self::assertTrue($result['isError'], $path);
                self::assertStringContainsString('not a file in the import directory', $result['content'][0]['text']);
            }
        } finally {
            unlink("{$root}/inside.csv");
            unlink("{$root}/link.csv");
            rmdir($root);
        }
    }

    public function testBrokenMessagesAreAnsweredAndDoNotStopTheServer(): void
    {
        $broken = [
            ['{not json', -32700],
            ["\"\xFF\"", -32700],
            ['[]', -32600],
            ['"text"', -32600],
            ['{"id":1,"method":"ping"}', -32600],
            ['{"jsonrpc":"2.0","id":null,"method":"ping"}', -32600],
        ];
        foreach ($broken as [$line, $code]) {
            $this->send($line);
            $answer = $this->receive();
            self::assertSame([null, $code], [$answer['id'], $answer['error']['code']], $line);
        }

        $unknown = $this->request('tools/call', ['name' => 'drop_everything'] + self::modern());
        self::assertSame([-32602, 'Unknown tool: drop_everything'], array_values($unknown['error']));
        self::assertSame(-32601, $this->request('resources/list', self::modern())['error']['code']);
        self::assertArrayHasKey('result', $this->request('tools/list', self::modern()));
    }

    public function testTheServerEndsWithItsInputAndSaysNothingElse(): void
    {
        $this->request('tools/list', self::modern());
        fclose($this->pipes[0]);

        self::assertSame('', stream_get_contents($this->pipes[1]));
        fclose($this->pipes[1]);
        self::assertNotNull($this->process);
        self::assertSame(0, proc_close($this->process));
        $this->process = null;
        self::assertSame('', file_get_contents($this->stderr));
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    private function assertTools(array $tools): void
    {
        self::assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));
        self::assertSame(['path', 'token'], $tools[1]['inputSchema']['required']);
        self::assertTrue($tools[0]['annotations']['readOnlyHint']);
        self::assertTrue($tools[1]['annotations']['destructiveHint']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertRefused(string $message, array $arguments): void
    {
        $result = $this->call('apply_import', $arguments);
        self::assertTrue($result['isError']);
        self::assertStringContainsString($message, $result['content'][0]['text']);
    }

    private function preview(string $file): string
    {
        return $this->call('preview_import', ['path' => $file])['structuredContent']['token'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments, bool $modern = true): array
    {
        $params = ['name' => $tool, 'arguments' => (object) $arguments] + ($modern ? self::modern() : []);

        return $this->request('tools/call', $params)['result'];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(string $version = '2025-11-25'): array
    {
        return $this->request('initialize', [
            'protocolVersion' => $version,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function modern(string $version = '2026-07-28'): array
    {
        return ['_meta' => [
            self::META . 'protocolVersion' => $version,
            self::META . 'clientCapabilities' => new \stdClass(),
        ]];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the answer
     */
    private function request(string $method, array $params = []): array
    {
        $id = ++$this->lastId;
        $this->send(json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method] + ($params === [] ? [] : ['params' => $params]),
            JSON_THROW_ON_ERROR,
        ));
        $answer = $this->receive();
        self::assertSame(['2.0', $id], [$answer['jsonrpc'], $answer['id']]);

        return $answer;
    }

    private function send(string $line): void
    {
        fwrite($this->pipes[0], $line . "\n");
    }

    /**
     * @return array<string, mixed>
     */
    private function receive(): array
    {
        $read = [$this->pipes[1]];
        $none = null;
        self::assertSame(1, stream_select($read, $none, $none, 60), 'no answer from the server');
        $answer = json_decode((string) fgets($this->pipes[1]), true);
        self::assertIsArray($answer, 'stdout must carry only JSON-RPC messages');

        /** @var array<string, mixed> */
        return $answer;
    }

    /**
     * @param array<string, string> $env
     */
    private function startServer(array $env = []): void
    {
        $this->stopServer();
        $this->stderr = $this->file('');
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/mcp'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $this->stderr, 'w']],
            $pipes,
            env_vars: $env + ['APP_SECRET' => 'test'] + getenv(),
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->pipes = $pipes;
    }

    private function stopServer(): void
    {
        if ($this->process !== null) {
            array_map(fclose(...), $this->pipes);
            proc_close($this->process);
            $this->process = null;
        }
    }
}
