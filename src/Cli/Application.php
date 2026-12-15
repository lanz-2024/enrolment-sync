<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Exception\OutputError;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Exception\UsageError;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportRun;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSource;
use EnrolmentSync\Import\Plan;

/**
 * The command line front end. Results go to stdout; warnings and errors go to stderr.
 */
final readonly class Application
{
    private const int OK = 0;

    private const int FAILED = 1;

    private const int USAGE = 2;

    private const string HELP = <<<'TEXT'
        Usage:
          php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--keep-missing]
          php bin/sync create-schema
          php bin/sync help

        Options for import:
          --file <csv>        the export to load
          --dry-run           show what would happen without writing anything
          --format=json|text  output format (default: text)
          --keep-missing      do not remove stored enrolments that are not in the file

        Exit codes: 0 success (rejected rows are listed in the output), 1 failure, 2 wrong usage.

        TEXT;

    /**
     * @param array<string, string> $env
     * @param resource              $stdout
     * @param resource              $stderr
     */
    public function __construct(private array $env, private mixed $stdout, private mixed $stderr)
    {
    }

    /**
     * @param list<string> $arguments without the script name
     *
     * @return int exit code
     */
    public function run(array $arguments): int
    {
        try {
            $parsed = Arguments::parse($arguments);
            match ($parsed->command) {
                'help' => fwrite($this->stdout, self::HELP),
                'create-schema' => $this->createSchema(),
                default => $this->import($parsed),
            };

            return self::OK;
        } catch (UsageError $e) {
            fwrite($this->stderr, sprintf("Error: %s\n\n%s", $e->getMessage(), self::HELP));

            return self::USAGE;
        } catch (SyncException $e) {
            fwrite($this->stderr, sprintf("Error: %s\n", $e->getMessage()));

            return self::FAILED;
        } catch (\Throwable $e) {
            fwrite($this->stderr, sprintf("Unexpected error: %s (%s)\n", $e->getMessage(), $e::class));

            return self::FAILED;
        }
    }

    private function createSchema(): void
    {
        (new Schema(ConnectionFactory::connect(Config::fromEnv($this->env))))->create();
        fwrite($this->stdout, "Schema is ready.\n");
    }

    private function import(Arguments $arguments): void
    {
        $service = new ImportService(Config::fromEnv($this->env));
        $options = new ImportOptions($arguments->keepMissing);
        $print = function (Plan $plan, ?ImportRun $run = null) use ($arguments): void {
            foreach ($plan->warnings as $warning) {
                fwrite($this->stderr, "Warning: {$warning}\n");
            }
            $removals = $plan->summary->removals;
            if ($arguments->json && $removals > 0) {
                // The JSON shape is fixed and has no place for removals.
                fwrite($this->stderr, sprintf(
                    "%d stored enrolment%s not in this file %s removed\n",
                    $removals,
                    $removals === 1 ? '' : 's',
                    $run === null ? 'will be' : ($removals === 1 ? 'was' : 'were'),
                ));
            }
            $printer = new PlanPrinter($this->stdout);
            try {
                $arguments->json ? $printer->json($plan) : $printer->text($plan, $run);
            } catch (OutputError $e) {
                throw $run === null ? $e : new OutputError(
                    sprintf('%s; import run #%d was applied', $e->getMessage(), $run->id),
                    previous: $e,
                );
            }
        };

        if ($arguments->dryRun) {
            $service->preview($arguments->file, $options, $print);
        } else {
            $service->apply($arguments->file, $options, ImportSource::Cli, consumer: $print);
        }
    }
}
