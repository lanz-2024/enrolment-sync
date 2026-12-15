<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Exception\UsageError;

/**
 * The parsed command line. Anything that is not understood is an error rather than ignored: a
 * mistyped --dry-run must not turn into a real import.
 */
final readonly class Arguments
{
    /** Option name => whether it takes a value. */
    private const array IMPORT_OPTIONS = [
        '--file' => true,
        '--format' => true,
        '--dry-run' => false,
        '--keep-missing' => false,
    ];

    private function __construct(
        public string $command,
        public string $file = '',
        public bool $json = false,
        public bool $dryRun = false,
        public bool $keepMissing = false,
    ) {
    }

    /**
     * @param list<string> $arguments without the script name
     */
    public static function parse(array $arguments): self
    {
        $command = array_shift($arguments);
        if ($command === null) {
            throw new UsageError('no command given');
        }
        if (in_array($command, ['help', '--help', '-h'], true) || array_intersect($arguments, ['--help', '-h']) !== []) {
            return new self('help');
        }
        if ($command === 'create-schema') {
            if ($arguments !== []) {
                throw new UsageError(sprintf('create-schema takes no arguments, got "%s"', $arguments[0]));
            }

            return new self($command);
        }
        if ($command !== 'import') {
            throw new UsageError(sprintf('unknown command "%s"', $command));
        }

        $options = self::options($arguments);
        $file = $options['--file'] ?? '';
        if ($file === '') {
            throw new UsageError('import needs --file <csv>');
        }
        $format = $options['--format'] ?? 'text';
        if (!in_array($format, ['json', 'text'], true)) {
            throw new UsageError(sprintf('--format must be json or text, got "%s"', $format));
        }

        return new self(
            $command,
            $file,
            $format === 'json',
            isset($options['--dry-run']),
            isset($options['--keep-missing']),
        );
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, string>
     */
    private static function options(array $arguments): array
    {
        $options = [];
        while ($arguments !== []) {
            $argument = array_shift($arguments);
            [$name, $value] = explode('=', $argument, 2) + [1 => null];
            $takesValue = self::IMPORT_OPTIONS[$name] ?? null;
            if ($takesValue === null) {
                throw new UsageError(sprintf(
                    str_starts_with($argument, '-') ? 'unknown option "%s"' : 'unexpected argument "%s"',
                    $argument,
                ));
            }
            if (isset($options[$name])) {
                throw new UsageError(sprintf('%s is given twice', $name));
            }
            if (!$takesValue && $value !== null) {
                throw new UsageError(sprintf('%s does not take a value', $name));
            }
            if ($takesValue && $value === null) {
                $value = array_shift($arguments);
                if ($value === null || str_starts_with($value, '--')) {
                    throw new UsageError(sprintf('%s needs a value', $name));
                }
            }
            $options[$name] = $value ?? '';
        }

        return $options;
    }
}
