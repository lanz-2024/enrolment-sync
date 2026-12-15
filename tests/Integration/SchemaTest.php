<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Exception\DatabaseError;

final class SchemaTest extends DatabaseTestCase
{
    private const string PERSON = "INSERT INTO people (email, first_name, last_name, source_updated_at)
                                   VALUES ('a@example.com', 'A', 'B', now())";

    public function testCreatingTwiceKeepsExistingData(): void
    {
        $this->db->exec(self::PERSON);

        (new Schema($this->db))->create();

        self::assertSame(1, $this->countRows('people'));
    }

    public function testMissingTablesAreReported(): void
    {
        self::assertSame([], (new Schema($this->db))->missingTables());

        $this->useNewSchema();

        self::assertSame(['people', 'enrolments', 'import_runs'], (new Schema($this->db))->missingTables());
    }

    public function testAPersonCanHoldOnlyOneEnrolmentPerCourse(): void
    {
        $this->db->exec(self::PERSON);
        $insert = "INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at)
                   VALUES ('a@example.com', 'CS101', '%s', now(), now(), 'active', now())";
        $this->db->exec(sprintf($insert, 'student'));

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('enrolments_email_course_code_key');

        $this->db->exec(sprintf($insert, 'teacher'));
    }

    public function testAFailedConnectionNamesTheServerButNotThePassword(): void
    {
        try {
            ConnectionFactory::connect(Config::fromEnv(['DB_PORT' => '1', 'DB_PASSWORD' => 'hunter2']));
            self::fail('the connection should have failed');
        } catch (DatabaseError $e) {
            self::assertStringContainsString('127.0.0.1:1', $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }
}
