<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\Schema;
use Pdo\Pgsql;
use PHPUnit\Framework\TestCase;

/**
 * Gives every test its own PostgreSQL schema, so tests never see or remove each other's data.
 *
 * PGOPTIONS is read by libpq itself: it points this process and every child process (the CLI) at
 * the test's schema without the application knowing. The schemas are left behind on purpose; the
 * test database is disposable.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected const string HEADER
        = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    protected Pgsql $db;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->useNewSchema();
        (new Schema($this->db))->create();
    }

    protected function tearDown(): void
    {
        putenv('PGOPTIONS');
        array_map(unlink(...), $this->temporaryFiles);
        $this->temporaryFiles = [];
        unset($this->db);
    }

    /**
     * Connects to a new schema that has no tables in it.
     */
    protected function useNewSchema(): void
    {
        $config = self::config();
        if (!str_ends_with($config->dbName, '_test')) {
            self::fail(sprintf('refusing to run against "%s": DB_NAME must end in _test', $config->dbName));
        }

        putenv('PGOPTIONS');
        $schema = 't_' . bin2hex(random_bytes(8));
        ConnectionFactory::connect($config)->exec("CREATE SCHEMA {$schema}");
        putenv("PGOPTIONS=-c search_path={$schema}");
        $this->db = ConnectionFactory::connect($config);
    }

    protected static function config(): Config
    {
        return Config::fromEnv(getenv());
    }

    protected function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrolments-');
        self::assertIsString($path);
        $this->temporaryFiles[] = $path;
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * Writes a CSV with the standard header.
     */
    protected function csv(string ...$rows): string
    {
        return $this->file(implode("\n", [self::HEADER, ...$rows]) . "\n");
    }

    /**
     * One valid row; a test names only the fields that matter to it.
     */
    protected static function row(
        string $email = 'ana@example.com',
        string $first = 'Ana',
        string $last = 'Silva',
        string $course = 'CS101',
        string $role = 'student',
        string $starts = '2026-03-01T09:00:00',
        string $ends = '2026-11-01T17:00:00',
        string $status = 'active',
        string $updated = '2026-02-01T08:00:00',
    ): string {
        return implode(',', [$email, $first, $last, $course, $role, $starts, $ends, $status, $updated]);
    }

    /**
     * Includes the audit columns, so that rewriting an identical row shows up as a difference.
     *
     * @return array{people: list<array<string, mixed>>, enrolments: list<array<string, mixed>>}
     */
    protected function databaseState(): array
    {
        return [
            'people' => $this->query('SELECT * FROM people ORDER BY email'),
            'enrolments' => $this->query('SELECT * FROM enrolments ORDER BY email, course_code'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function query(string $sql): array
    {
        $statement = $this->db->query($sql);
        self::assertNotFalse($statement);

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll();
    }

    protected function countRows(string $table): int
    {
        return (int) $this->query("SELECT count(*) AS n FROM {$table}")[0]['n'];
    }
}
