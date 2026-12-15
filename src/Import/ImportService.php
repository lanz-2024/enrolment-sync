<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Config;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Exception\AlreadyApplied;
use EnrolmentSync\Exception\DatabaseError;
use EnrolmentSync\Exception\ImportLocked;
use EnrolmentSync\Exception\PlanChanged;
use EnrolmentSync\Exception\SchemaMissing;
use Pdo\Pgsql;

/**
 * The import core shared by the CLI, the HTTP API and the MCP server.
 *
 * Every call opens its own connection. The staging tables are temporary, so they disappear with
 * it, and a long-running server never depends on a connection that went away.
 */
final readonly class ImportService
{
    private const string LOCK_TIMEOUT_STATE = '55P03';

    public function __construct(private Config $config)
    {
    }

    /**
     * Computes what an import would do, without writing anything and without blocking imports.
     *
     * @template T
     *
     * @param callable(Plan): T $consumer reads the plan; it is gone once this returns
     *
     * @return T
     */
    public function preview(string $path, ImportOptions $options, callable $consumer): mixed
    {
        $reader = CsvReader::open($path);
        $db = ConnectionFactory::connect($this->config);

        return $this->guard($db, function () use ($db, $reader, $options, $consumer): mixed {
            $db->beginTransaction();
            // One snapshot for all queries, so an import committing meanwhile cannot show up in half of them.
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $notice = $this->replaceMissingTables($db);
            $file = (new StageLoader($db))->load($reader);
            $plan = (new Planner($db))->plan($reader, $file, $options, $notice);
            $result = $consumer($plan);
            $db->rollBack();

            return $result;
        });
    }

    /**
     * Imports a file in one transaction: either all of it is stored or none.
     *
     * @param ?string                          $fileName       name to record, when $path is a stored copy
     * @param ?string                          $expectedDigest digest of the previewed plan; a different plan is refused
     * @param ?string                          $previewId      the stored preview being applied; works only once
     * @param (callable(Plan): void)|null      $beforeWrite    last check under the lock; throw to abort
     * @param (callable(Plan, ImportRun): void)|null $consumer reads the plan after the import was committed
     */
    public function apply(
        string $path,
        ImportOptions $options,
        ImportSource $source,
        ?string $fileName = null,
        ?string $expectedDigest = null,
        ?string $previewId = null,
        ?callable $beforeWrite = null,
        ?callable $consumer = null,
    ): ImportRun {
        $reader = CsvReader::open($path);
        $db = ConnectionFactory::connect($this->config);

        [$plan, $run] = $this->guard($db, function () use (
            $db,
            $reader,
            $options,
            $source,
            $path,
            $fileName,
            $expectedDigest,
            $previewId,
            $beforeWrite,
        ): array {
            if ((new Schema($db))->missingTables() !== []) {
                throw new SchemaMissing('the database has no tables yet: run "php bin/sync create-schema" first');
            }

            $db->beginTransaction();
            // Reading the file needs no lock, so imports only wait for each other's database work.
            $file = (new StageLoader($db))->load($reader);
            $this->lock($db);
            if ($previewId !== null && (new ImportRuns($db))->findByPreview($previewId) !== null) {
                throw new AlreadyApplied('this preview was already applied');
            }
            $plan = (new Planner($db))->plan($reader, $file, $options);
            if ($expectedDigest !== null && !hash_equals($expectedDigest, $plan->digest)) {
                throw new PlanChanged('the database changed after the preview: preview the file again first');
            }
            if ($beforeWrite !== null) {
                $beforeWrite($plan);
            }
            $run = (new PlanWriter($db))->write($plan, $source, $fileName ?? basename($path), $previewId);
            $db->commit();

            return [$plan, $run];
        });

        if ($consumer !== null) {
            $this->guard($db, static function () use ($db, $plan, $run, $consumer): void {
                $db->beginTransaction();
                $consumer($plan, $run);
                $db->rollBack();
            }, sprintf('import run #%d was applied, but its result could not be read: ', $run->id));
        }

        return $run;
    }

    /**
     * The import that applied a stored preview. Committed together with the data, so it is right
     * even when the process that applied the preview died before it could answer.
     */
    public function findAppliedPreview(string $previewId): ?ImportRun
    {
        $db = ConnectionFactory::connect($this->config);

        return $this->guard($db, static fn (): ?ImportRun => (new Schema($db))->missingTables() === []
            ? (new ImportRuns($db))->findByPreview($previewId)
            : null);
    }

    /**
     * A dry run must work before create-schema: temporary, empty tables then stand in for the real ones.
     */
    private function replaceMissingTables(Pgsql $db): ?string
    {
        $missing = array_intersect((new Schema($db))->missingTables(), ['people', 'enrolments']);
        if (in_array('people', $missing, true)) {
            $db->exec('CREATE TEMP TABLE people (
                email text, first_name text, last_name text, source_updated_at timestamptz)');
        }
        if (in_array('enrolments', $missing, true)) {
            $db->exec('CREATE TEMP TABLE enrolments (
                id bigint, email text, course_code text, role text, starts_at timestamptz, ends_at timestamptz,
                status text, source_updated_at timestamptz)');
        }

        return $missing === [] ? null : 'schema not created yet; compared against an empty database';
    }

    private function lock(Pgsql $db): void
    {
        $db->exec(sprintf('SET LOCAL lock_timeout = %d', $this->config->importLockTimeoutSeconds * 1000));
        $db->exec("SELECT pg_advisory_xact_lock(hashtextextended('enrolment-sync:import', 0))");
    }

    /**
     * Rolls back on any failure and turns database errors into ones meant for the user.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function guard(Pgsql $db, callable $work, string $errorPrefix = ''): mixed
    {
        try {
            return $work();
        } catch (\Throwable $e) {
            try {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            } catch (\PDOException) {
                // The connection is gone, and the server has rolled back by itself.
            }

            if (!$e instanceof \PDOException) {
                throw $e;
            }
            if ($e->getCode() === self::LOCK_TIMEOUT_STATE) {
                throw new ImportLocked('another import is running; try again when it has finished', previous: $e);
            }

            throw new DatabaseError($errorPrefix . 'database error: ' . $e->getMessage(), previous: $e);
        }
    }
}
