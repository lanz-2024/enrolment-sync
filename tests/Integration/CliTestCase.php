<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

/**
 * Runs bin/sync as a separate process, the way people and scripts do.
 */
abstract class CliTestCase extends ImportTestCase
{
    protected const string ROOT = __DIR__ . '/../..';

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env        overrides
     * @param list<string>          $phpOptions
     *
     * @return array{int, string, string} exit code, stdout, stderr
     */
    protected function sync(array $arguments, array $env = [], array $phpOptions = []): array
    {
        return $this->finish($this->start($arguments, $env, $phpOptions));
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env
     * @param list<string>          $phpOptions
     *
     * @return array{resource, string, string} process, stdout file, stderr file
     */
    protected function start(array $arguments, array $env = [], array $phpOptions = []): array
    {
        $stdout = $this->file('');
        $stderr = $this->file('');
        $process = proc_open(
            [PHP_BINARY, ...$phpOptions, self::ROOT . '/bin/sync', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            env_vars: $env + getenv(),
        );
        self::assertIsResource($process);

        return [$process, $stdout, $stderr];
    }

    /**
     * @param array{resource, string, string} $started
     *
     * @return array{int, string, string}
     */
    protected function finish(array $started): array
    {
        [$process, $stdout, $stderr] = $started;
        $exitCode = proc_close($process);

        return [$exitCode, (string) file_get_contents($stdout), (string) file_get_contents($stderr)];
    }
}
