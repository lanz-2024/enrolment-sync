<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

final class ApiTest extends HttpTestCase
{
    private const string TIMESTAMP = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/';

    public function testUploadPreviewApplyAndResult(): void
    {
        $file = $this->csv(self::row(), self::row(email: 'x'));

        [$status, $preview] = $this->upload($file, name: 'März 2026.csv');

        self::assertSame(201, $status);
        self::assertEqualsCanonicalizing(
            [
                'id', 'fileName', 'sha256', 'createdAt', 'keepMissing', 'summary', 'warnings',
                'token', 'tokenExpiresAt', 'applied',
            ],
            array_keys($preview),
        );
        self::assertSame([], $preview['warnings']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $preview['id']);
        self::assertSame('März 2026.csv', $preview['fileName']);
        self::assertSame(hash_file('sha256', $file), $preview['sha256']);
        self::assertMatchesRegularExpression(self::TIMESTAMP, $preview['createdAt']);
        self::assertMatchesRegularExpression(self::TIMESTAMP, $preview['tokenExpiresAt']);
        self::assertFalse($preview['keepMissing']);
        self::assertNull($preview['applied']);
        self::assertSame(
            ['create' => 1, 'update' => 0, 'unchanged' => 0, 'skip' => 1, 'conflict' => 0],
            $preview['summary']['byAction'],
        );
        self::assertCount(8, $preview['summary']['byReason']);
        self::assertSame(0, $this->countRows('enrolments') + $this->countRows('import_runs'));
        self::assertSame([200, $preview], $this->sorted($this->get("/api/imports/{$preview['id']}"), $preview));

        [$status, $result] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame(200, $status);
        self::assertSame(1, $result['importRunId']);
        self::assertSame($preview['summary'], $result['summary']);
        self::assertMatchesRegularExpression(self::TIMESTAMP, $result['appliedAt']);
        self::assertSame(1, $this->countRows('enrolments'));
        self::assertSame(
            ['source' => 'api', 'file_name' => 'März 2026.csv'],
            $this->query('SELECT source, file_name FROM import_runs')[0],
        );
        self::assertSame($result, $this->get("/api/imports/{$preview['id']}")[1]['applied']);
    }

    public function testWarningsOfThePlanAreReported(): void
    {
        $this->apply($this->csv(self::row()));

        [$status, $preview] = $this->upload($this->csv(self::row(email: 'x')));

        self::assertSame(201, $status);
        self::assertSame(
            ['the file has no valid rows, so no stored enrolments will be removed'],
            $preview['warnings'] ?? null,
        );
        self::assertSame($preview['warnings'], $this->get("/api/imports/{$preview['id']}")[1]['warnings'] ?? null);
    }

    public function testAPreviewStoredWithoutWarningsHasNone(): void
    {
        [, $preview] = $this->upload($this->csv(self::row(email: 'x')));
        $path = "{$this->storage}/imports/{$preview['id']}/meta.json";
        $meta = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($meta);
        unset($meta['warnings']);
        file_put_contents($path, json_encode($meta, JSON_THROW_ON_ERROR));

        [$status, $stored] = $this->get("/api/imports/{$preview['id']}");

        self::assertSame([200, []], [$status, $stored['warnings'] ?? null]);
    }

    public function testOnlyListedHostNamesAreServed(): void
    {
        $health = function (string $host): array {
            [$status, $body] = $this->request('GET', '/api/health', headers: ["Host: {$host}"]);

            return [$status, json_decode($body, true)['error']['code'] ?? null];
        };

        foreach (['localhost', 'LocalHost:8080', '127.0.0.1:9', '[::1]:8080', 'api:8080'] as $host) {
            self::assertSame([200, null], $health($host), $host);
        }
        $foreign = ['evil.example', 'localhost.evil.example:8080', '[::2]', 'localhost@evil.example', ''];
        foreach ($foreign as $host) {
            self::assertSame([403, 'forbidden_host'], $health($host), $host);
        }
        [$status, $body] = $this->upload($this->csv(self::row()), headers: ['Host: evil.example']);
        self::assertSame([403, 'forbidden_host'], [$status, $body['error']['code']]);
        self::assertSame([], glob("{$this->storage}/imports/*"));
    }

    public function testTheHostListCanBeConfigured(): void
    {
        $this->startServer(['ALLOWED_HOSTS' => ' Sync.internal , other.internal']);
        $status = fn (string $host): int => $this->request('GET', '/api/health', headers: ["Host: {$host}"])[0];

        self::assertSame([200, 200, 403], [
            $status('sync.internal'),
            $status('other.internal:8080'),
            $status('localhost'),
        ]);
    }

    public function testPostsFromForeignWebPagesAreRefused(): void
    {
        $file = $this->csv(self::row());
        $foreign = [
            'http://evil.example',
            'http://localhost.evil.example',
            'http://localhost@evil.example',
            'null',
            'localhost',
            '',
        ];
        foreach ($foreign as $origin) {
            [$status, $body] = $this->upload($file, headers: ["Origin: {$origin}"]);
            self::assertSame([403, 'forbidden_origin'], [$status, $body['error']['code']], $origin);
        }
        self::assertSame([], glob("{$this->storage}/imports/*"));

        // What the Vite dev server sends on behalf of the UI.
        $proxied = ['Host: api:8080', 'Origin: http://localhost:5173'];
        [$status, $preview] = $this->upload($file, headers: $proxied);
        self::assertSame(201, $status);

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token'], ['Origin: http://evil.example']);
        self::assertSame([403, 'forbidden_origin'], [$status, $body['error']['code']]);
        self::assertSame(0, $this->countRows('enrolments'));
        // Reading needs no check: without CORS headers the other page never sees the answer.
        self::assertSame(200, $this->request('GET', '/api/health', headers: ['Origin: http://evil.example'])[0]);

        self::assertSame(200, $this->applyPreview($preview['id'], $preview['token'], $proxied)[0]);
    }

    public function testRowsCanBeFilteredAndPaged(): void
    {
        $this->apply($this->csv(self::row(email: 'changed@example.com')));
        [, $preview] = $this->upload($this->csv(
            self::row(email: 'Ana@example.com'),
            self::row(email: 'ben@example.com', course: 'BIO150'),
            self::row(email: 'changed@example.com', status: 'suspended'),
            self::row(email: 'x'),
            self::row(email: 'ana@example.com'),
        ));
        $rows = fn (string $query): array => $this->get("/api/imports/{$preview['id']}/rows?{$query}")[1];
        $lines = static fn (array $page): array => array_column($page['rows'], 'line');

        $all = $rows('');
        self::assertSame([5, 0, 100], [$all['total'], $all['offset'], $all['limit']]);
        self::assertSame([
            'line' => 3,
            'fileLine' => 4,
            'action' => 'update',
            'reason' => 'ok',
            'message' => null,
            'email' => 'changed@example.com',
            'courseCode' => 'CS101',
            'role' => 'student',
            'changes' => ['status' => ['active', 'suspended']],
        ], $all['rows'][2]);
        self::assertNull($all['rows'][0]['changes']);

        self::assertSame([1, 2], $lines($rows('action=create')));
        self::assertSame([4], $lines($rows('action=skip&reason=invalid_email')));
        self::assertSame([], $lines($rows('action=create&reason=invalid_email')));
        self::assertSame([1, 5], $lines($rows('q=ANA@')));
        self::assertSame([2], $lines($rows('q=bio')));
        self::assertSame([5], $lines($rows('q=comes+first')));

        $page = $rows('offset=1&limit=2&action=&reason=&q=');
        self::assertSame([5, 1, 2, [2, 3]], [$page['total'], $page['offset'], $page['limit'], $lines($page)]);
        self::assertSame([5, []], [$rows('offset=9')['total'], $rows('offset=9')['rows']]);
        self::assertSame(500, $rows('limit=9999')['limit']);

        foreach (['action=drop', 'reason=why', 'offset=-1', 'limit=0', 'limit=ten', 'q[]=a'] as $bad) {
            [$status, $body] = $this->get("/api/imports/{$preview['id']}/rows?{$bad}");
            self::assertSame([400, 'invalid_query'], [$status, $body['error']['code']], $bad);
        }
    }

    public function testRemovalsAreListedAndCanBeKept(): void
    {
        $this->apply($this->csv(
            self::row(),
            self::row(email: 'zed@example.com'),
            self::row(email: 'ben@example.com', course: 'B2', role: 'teacher', status: 'suspended'),
            self::row(email: 'ben@example.com', course: 'A1'),
        ));
        $file = $this->csv(self::row());

        [, $kept] = $this->upload($file, keepMissing: true);
        self::assertTrue($kept['keepMissing']);
        self::assertSame(0, $kept['summary']['removals']);
        self::assertSame(0, $this->get("/api/imports/{$kept['id']}/removals")[1]['total']);

        [, $preview] = $this->upload($file);
        self::assertSame(3, $preview['summary']['removals']);
        [$status, $page] = $this->get("/api/imports/{$preview['id']}/removals?offset=1&limit=1");
        self::assertSame(200, $status);
        self::assertSame(['total' => 3, 'offset' => 1, 'limit' => 1, 'rows' => [[
            'email' => 'ben@example.com',
            'courseCode' => 'B2',
            'role' => 'teacher',
            'status' => 'suspended',
            'endsAt' => '2026-11-01T04:00:00+00:00',
        ]]], $page);
        self::assertSame(400, $this->get("/api/imports/{$preview['id']}/removals?limit=x")[0]);

        $this->applyPreview($preview['id'], $preview['token']);
        self::assertSame(1, $this->countRows('enrolments'));
    }

    public function testRejectsDownload(): void
    {
        [, $preview] = $this->upload($this->csv(self::row(), self::row(email: 'x', first: '=1+1')));

        [$status, $csv, $headers] = $this->request('GET', "/api/imports/{$preview['id']}/rejects.csv");

        self::assertSame(200, $status);
        self::assertStringContainsStringIgnoringCase('content-type: text/csv', $headers);
        self::assertStringContainsString('attachment; filename="rejects.csv"', $headers);
        $lines = explode("\r\n", $csv);
        self::assertSame("\xEF\xBB\xBF" . 'line,file_line,reason,message,' . self::HEADER, $lines[0]);
        self::assertStringStartsWith("2,3,invalid_email,", $lines[1]);
        self::assertStringContainsString(",x,'=1+1,Silva,", $lines[1]);
        self::assertSame(['', 3], [$lines[2], count($lines)]);
    }

    public function testAPreviewIsAppliedOnlyOnce(): void
    {
        [, $preview] = $this->upload($this->csv(self::row()));
        $this->applyPreview($preview['id'], $preview['token']);

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame([409, 'already_applied'], [$status, $body['error']['code']]);
        self::assertSame(1, $this->countRows('import_runs'));
    }

    public function testAnApplyWhoseAnswerWasLostIsStillKnown(): void
    {
        [, $preview] = $this->upload($this->csv(self::row()));
        $meta = "{$this->storage}/imports/{$preview['id']}/meta.json";
        $before = file_get_contents($meta);
        $this->applyPreview($preview['id'], $preview['token']);

        // Nothing but the commit records it, so there is no moment at which a crash could lose it.
        self::assertSame($before, file_get_contents($meta));
        $this->startServer();
        self::assertSame(1, $this->get("/api/imports/{$preview['id']}")[1]['applied']['importRunId']);
        self::assertSame(409, $this->applyPreview($preview['id'], $preview['token'])[0]);
    }

    public function testAChangedDatabaseNeedsANewPreview(): void
    {
        [, $preview] = $this->upload($this->csv(self::row()));
        $this->apply($this->csv(self::row(status: 'suspended', updated: '2026-02-02T08:00:00')));

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame([409, 'plan_changed'], [$status, $body['error']['code']]);
        self::assertSame('suspended', $this->query('SELECT status FROM enrolments')[0]['status']);
        self::assertNull($this->get("/api/imports/{$preview['id']}")[1]['applied']);
    }

    public function testTokensAreChecked(): void
    {
        [, $preview] = $this->upload($this->csv(self::row()));
        [, $other] = $this->upload($this->csv(self::row(email: 'ben@example.com')));

        foreach ([null, '', 7] as $missing) {
            [$status, $body] = $this->applyPreview($preview['id'], $missing);
            self::assertSame([400, 'token_required'], [$status, $body['error']['code']]);
        }
        foreach (['nonsense', $other['token'], substr($preview['token'], 0, -1) . '!'] as $wrong) {
            [$status, $body] = $this->applyPreview($preview['id'], $wrong);
            self::assertSame([403, 'invalid_token'], [$status, $body['error']['code']]);
        }
        [$status, $body] = $this->request(
            'POST',
            "/api/imports/{$preview['id']}/apply",
            'not json',
            ['Content-Type: application/json'],
        );
        self::assertSame(400, $status);
        self::assertStringContainsString('invalid_json', $body);
        self::assertSame(0, $this->countRows('import_runs'));
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $this->startServer(['PREVIEW_TOKEN_TTL' => '1']);
        [, $preview] = $this->upload($this->csv(self::row()));
        sleep(2);

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame([403, 'invalid_token'], [$status, $body['error']['code']]);
        self::assertStringContainsString('expired', $body['error']['message']);
    }

    public function testARunningImportIsReported(): void
    {
        $this->startServer(['IMPORT_LOCK_TIMEOUT' => '1']);
        [, $preview] = $this->upload($this->csv(self::row()));
        $this->db->beginTransaction();
        $this->db->exec("SELECT pg_advisory_xact_lock(hashtextextended('enrolment-sync:import', 0))");

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame([423, 'import_locked'], [$status, $body['error']['code']]);
    }

    public function testUnusableUploads(): void
    {
        [$status, $body] = $this->request('POST', '/api/imports');
        self::assertSame(400, $status);
        self::assertStringContainsString('"no_file"', $body);

        [$status, $body] = $this->upload($this->file("PK\x03\x04 not a csv"), name: 'book.xlsx');
        self::assertSame([422, 'invalid_file'], [$status, $body['error']['code']]);
        self::assertStringContainsString('missing required columns', $body['error']['message']);

        [$status, $body] = $this->upload($this->file(''), name: 'empty.csv');
        self::assertSame(422, $status);
        self::assertSame('empty.csv is empty', $body['error']['message']);

        self::assertSame([], glob($this->storage . '/imports/*'), 'failed uploads leave nothing behind');
    }

    public function testTooLargeUploads(): void
    {
        $file = $this->csv(...array_fill(0, 2000, self::row()));
        // First the file exceeds the upload limit, then the whole body exceeds the POST limit.
        foreach ([['10K', '1M'], ['1M', '10K']] as [$upload, $post]) {
            $this->startServer(phpOptions: ['-d', "upload_max_filesize={$upload}", '-d', "post_max_size={$post}"]);

            [$status, $body] = $this->upload($file);

            self::assertSame([413, 'file_too_large'], [$status, $body['error']['code']]);
        }
    }

    public function testUnknownAddressesAndMethods(): void
    {
        $unknown = [
            '/', '/api', '/api/imports/0123456789abcdef', '/api/imports/nope', '/api/imports/nope/rows',
            '/api/imports/..%2f..%2fapp_secret', '/api/imports/0123456789abcdef/removals', '/composer.json',
        ];
        foreach ($unknown as $path) {
            [$status, $body] = $this->get($path);
            self::assertSame([404, 'not_found'], [$status, $body['error']['code']], $path);
        }
        self::assertSame(405, $this->get('/api/imports')[0]);
        self::assertSame(405, $this->request('POST', '/api/health')[0]);
    }

    public function testHealthAndDatabaseFailures(): void
    {
        self::assertSame([200, ['status' => 'ok', 'database' => true]], $this->get('/api/health'));
        [, $preview] = $this->upload($this->csv(self::row()));

        $this->startServer(['DB_PORT' => '1']);

        self::assertSame([200, ['status' => 'ok', 'database' => false]], $this->get('/api/health'));
        foreach ([$this->get("/api/imports/{$preview['id']}"), $this->upload($this->csv(self::row()))] as $failed) {
            self::assertSame([503, 'database_error'], [$failed[0], $failed[1]['error']['code']]);
            self::assertStringNotContainsString('127.0.0.1', $failed[1]['error']['message']);
        }
    }

    public function testApplyingWithoutTablesExplainsWhatToDo(): void
    {
        $this->useNewSchema();
        $this->startServer();
        [$status, $preview] = $this->upload($this->csv(self::row()));
        self::assertSame(201, $status);

        [$status, $body] = $this->applyPreview($preview['id'], $preview['token']);

        self::assertSame([503, 'schema_missing'], [$status, $body['error']['code']]);
    }

    #[Group('slow')]
    public function testTwoHundredThousandRowsWithin128Megabytes(): void
    {
        $this->startServer(phpOptions: [
            '-d', 'memory_limit=128M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M',
        ]);
        $path = $this->file('');
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, self::HEADER . "\n");
        for ($i = 0; $i < 200_000; $i++) {
            fwrite($handle, self::row(email: "user{$i}@example.com") . "\n");
        }
        fclose($handle);

        [$status, $preview] = $this->upload($path);
        self::assertSame([201, 200_000], [$status, $preview['summary']['byAction']['create']]);

        $page = $this->get("/api/imports/{$preview['id']}/rows?q=user19999&offset=10&limit=5")[1];
        self::assertSame([11, [200_000]], [$page['total'], array_column($page['rows'], 'line')]);

        self::assertSame(200, $this->applyPreview($preview['id'], $preview['token'])[0]);
        self::assertSame(200_000, $this->countRows('enrolments'));
    }

    /**
     * Reorders the decoded body like $like, because key order does not matter in JSON.
     *
     * @param array{int, array<string, mixed>} $response
     * @param array<string, mixed>             $like
     *
     * @return array{int, array<string, mixed>}
     */
    private function sorted(array $response, array $like): array
    {
        return [$response[0], array_replace(array_intersect_key($like, $response[1]), $response[1])];
    }
}
