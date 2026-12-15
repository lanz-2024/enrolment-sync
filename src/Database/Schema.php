<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use Pdo\Pgsql;

final readonly class Schema
{
    private const array TABLES = ['people', 'enrolments', 'import_runs'];

    public function __construct(private Pgsql $db)
    {
    }

    /**
     * Creates whatever is missing; running it again, or twice at once, is harmless.
     */
    public function create(): void
    {
        $this->db->beginTransaction();
        try {
            // CREATE TABLE IF NOT EXISTS is not safe against a concurrent copy of itself.
            $this->db->exec("SELECT pg_advisory_xact_lock(hashtextextended('enrolment-sync:schema', 0))");
            $this->db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS people (
                    email             text PRIMARY KEY,
                    first_name        text NOT NULL,
                    last_name         text NOT NULL,
                    source_updated_at timestamptz NOT NULL,
                    created_at        timestamptz NOT NULL DEFAULT now(),
                    updated_at        timestamptz NOT NULL DEFAULT now()
                )
                SQL);
            $this->db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS enrolments (
                    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                    email             text NOT NULL REFERENCES people (email),
                    course_code       text NOT NULL,
                    role              text NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                    starts_at         timestamptz NOT NULL,
                    ends_at           timestamptz NOT NULL,
                    status            text NOT NULL CHECK (status IN ('active', 'suspended')),
                    source_updated_at timestamptz NOT NULL,
                    created_at        timestamptz NOT NULL DEFAULT now(),
                    updated_at        timestamptz NOT NULL DEFAULT now(),
                    last_import_id    bigint,
                    UNIQUE (email, course_code),
                    CHECK (ends_at >= starts_at)
                )
                SQL);
            $this->db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS import_runs (
                    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                    source      text NOT NULL CHECK (source IN ('cli', 'api', 'mcp')),
                    file_name   text NOT NULL,
                    file_sha256 text NOT NULL,
                    plan_digest text NOT NULL,
                    -- Set by the API. Unique, so a preview can be applied only once, whatever happens.
                    preview_id  text UNIQUE,
                    summary     jsonb,
                    started_at  timestamptz NOT NULL DEFAULT now(),
                    finished_at timestamptz
                )
                SQL);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * @return list<string> names of the application tables that do not exist
     */
    public function missingTables(): array
    {
        $missing = [];
        $lookup = $this->db->prepare('SELECT to_regclass(?)');
        foreach (self::TABLES as $table) {
            $lookup->execute([$table]);
            if ($lookup->fetchColumn() === null) {
                $missing[] = $table;
            }
        }

        return $missing;
    }
}
