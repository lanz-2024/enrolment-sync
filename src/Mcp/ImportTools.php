<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Config;
use EnrolmentSync\Exception\FileError;
use EnrolmentSync\Exception\InvalidToken;
use EnrolmentSync\Exception\UsageError;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSource;
use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\PreviewToken;
use EnrolmentSync\Import\Reason;

/**
 * The two tools and what they do. Nothing here knows about JSON-RPC.
 */
final readonly class ImportTools
{
    /** How many rows and removals a preview shows; the counts always cover everything. */
    private const int SHOWN = 50;

    private ImportService $imports;

    public function __construct(
        private Config $config,
        private PreviewToken $tokens,
    ) {
        $this->imports = new ImportService($config);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $path = ['type' => 'string', 'description' => 'Path of the CSV file on the machine the server runs on.'];
        $keepMissing = [
            'type' => 'boolean',
            'default' => false,
            'description' => 'Keep stored enrolments that the file does not mention instead of removing them.',
        ];

        return [
            [
                'name' => 'preview_import',
                'title' => 'Preview an enrolment import',
                'description' => 'Shows what importing a CSV file would change, without writing anything: counts per '
                    . 'action and reason, the rows that need attention and the enrolments that would be removed. '
                    . 'Returns the token that apply_import requires. Show the result to the user before applying it.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['path' => $path, 'keepMissing' => $keepMissing],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'apply_import',
                'title' => 'Apply a previewed enrolment import',
                'description' => 'Imports a CSV file that was previewed. Needs the token from preview_import for the '
                    . 'same file and the same keepMissing. It is refused when the file or the database changed since. '
                    . 'Creates, updates and removes enrolments.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => $path,
                        'token' => ['type' => 'string', 'description' => 'The token returned by preview_import.'],
                        'keepMissing' => $keepMissing,
                    ],
                    'required' => ['path', 'token'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, ['preview_import', 'apply_import'], true);
    }

    /**
     * @param array<mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function call(string $name, array $arguments): array
    {
        $allowed = $name === 'apply_import' ? ['path', 'token', 'keepMissing'] : ['path', 'keepMissing'];
        $unknown = array_diff(array_keys($arguments), $allowed);
        if ($unknown !== []) {
            throw new UsageError(sprintf('unknown argument "%s"', array_values($unknown)[0]));
        }
        $keepMissing = $arguments['keepMissing'] ?? false;
        if (!is_bool($keepMissing)) {
            throw new UsageError('keepMissing must be true or false');
        }
        $options = new ImportOptions($keepMissing);

        if ($name === 'preview_import') {
            return $this->preview($this->path($arguments), $options);
        }

        $token = $arguments['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new InvalidToken('apply_import needs the token that preview_import returned for this file');
        }

        return $this->apply($this->path($arguments), $options, $token);
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(string $path, ImportOptions $options): array
    {
        return $this->imports->preview($path, $options, function (Plan $plan) use ($path, $options): array {
            $token = $this->tokens->issue($plan->fileSha256, $plan->digest, $options->keepMissing);

            return [
                'path' => $path,
                'sha256' => $plan->fileSha256,
                'keepMissing' => $options->keepMissing,
                'summary' => $plan->summary->toArray(),
                'warnings' => $plan->warnings,
                'problemRows' => self::problemRows($plan),
                'removals' => self::removals($plan),
                'token' => $token['token'],
                'expiresAt' => $token['expiresAt']->format(\DATE_ATOM),
            ];
        });
    }

    /**
     * The token can only be checked once the plan has been computed again: it vouches for the plan,
     * not just for the file. The check runs under the import lock, right before the first write.
     *
     * @return array<string, mixed>
     */
    private function apply(string $path, ImportOptions $options, string $token): array
    {
        return $this->imports->apply(
            $path,
            $options,
            ImportSource::Mcp,
            beforeWrite: function (Plan $plan) use ($token, $options): void {
                $this->tokens->verify($token, $plan->fileSha256, $plan->digest, $options->keepMissing);
            },
        )->toArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function problemRows(Plan $plan): array
    {
        $shown = [];
        foreach ($plan->rows() as $row) {
            if ($row->reason === Reason::Ok) {
                continue;
            }
            $shown[] = [
                'line' => $row->line,
                'action' => $row->action->value,
                'reason' => $row->reason->value,
                'message' => $row->message,
                'email' => $row->email,
                'courseCode' => $row->courseCode,
            ];
            if (count($shown) === self::SHOWN) {
                break;
            }
        }

        return $shown;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function removals(Plan $plan): array
    {
        $shown = [];
        foreach ($plan->removals() as $removal) {
            $shown[] = [
                'email' => $removal->email,
                'courseCode' => $removal->courseCode,
                'role' => $removal->role,
            ];
            if (count($shown) === self::SHOWN) {
                break;
            }
        }

        return $shown;
    }

    /**
     * @param array<mixed> $arguments
     */
    private function path(array $arguments): string
    {
        $path = $arguments['path'] ?? null;
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
            throw new UsageError('path must be the path of a CSV file');
        }
        // The path comes from a model, and PHP would open a URL given where it expects a file.
        if (preg_match('#^[a-z][a-z0-9+.-]+:#i', $path) === 1) {
            throw new UsageError('path must be the path of a CSV file, not a URL');
        }
        if ($this->config->importRoot === null) {
            return $path;
        }

        // Resolved first, so that neither ".." nor a symbolic link leads out of the directory.
        $root = realpath($this->config->importRoot);
        $file = realpath(str_starts_with($path, '/') ? $path : "{$this->config->importRoot}/{$path}");
        if ($root === false || $file === false || !str_starts_with($file, rtrim($root, '/') . '/')) {
            throw new FileError(sprintf('%s is not a file in the import directory', $path));
        }

        return $file;
    }
}
