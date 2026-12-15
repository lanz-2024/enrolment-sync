<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\Plan;
use EnrolmentSync\Import\RejectsWriter;

/**
 * Keeps each uploaded file and its preview in a directory of its own.
 *
 * meta.json is written last: a directory without it is an unfinished upload and does not exist as
 * far as the API is concerned.
 *
 * @phpstan-type Meta array{id: string, fileName: string, sha256: string, createdAt: string,
 *     keepMissing: bool, summary: array<string, mixed>, warnings: list<string>, token: string,
 *     tokenExpiresAt: string, digest: string}
 */
final readonly class PreviewStore
{
    private const string UPLOAD = 'original.csv';

    private const string META = 'meta.json';

    private const string ROWS = 'rows.ndjson';

    private const string REMOVALS = 'removals.ndjson';

    private const string REJECTS = 'rejects.csv';

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private string $root;

    public function __construct(string $storageDir)
    {
        $this->root = $storageDir . '/imports';
    }

    /**
     * Takes over an uploaded file.
     *
     * @return string the new preview's id
     */
    public function create(string $uploadedFile): string
    {
        $id = bin2hex(random_bytes(8));
        if (!@mkdir($this->path($id), 0770, true)) {
            throw new \RuntimeException('cannot create a directory in ' . $this->root);
        }
        if (!move_uploaded_file($uploadedFile, $this->uploadPath($id))) {
            $this->discard($id);

            throw new \RuntimeException('cannot store the uploaded file');
        }

        return $id;
    }

    public function uploadPath(string $id): string
    {
        return $this->path($id, self::UPLOAD);
    }

    public function rejectsPath(string $id): string
    {
        return $this->path($id, self::REJECTS);
    }

    public function writePlan(string $id, Plan $plan): void
    {
        $this->writeLines($id, self::ROWS, (static function () use ($plan): \Generator {
            foreach ($plan->rows() as $row) {
                yield [
                    'line' => $row->line,
                    'fileLine' => $row->fileLine,
                    'action' => $row->action->value,
                    'reason' => $row->reason->value,
                    'message' => $row->message,
                    'email' => $row->email,
                    'courseCode' => $row->courseCode,
                    'role' => $row->role,
                    'changes' => $row->changes,
                ];
            }
        })());
        $this->writeLines($id, self::REMOVALS, (static function () use ($plan): \Generator {
            foreach ($plan->removals() as $removal) {
                yield [
                    'email' => $removal->email,
                    'courseCode' => $removal->courseCode,
                    'role' => $removal->role,
                    'status' => $removal->status,
                    'endsAt' => $removal->endsAt->format(\DATE_ATOM),
                ];
            }
        })());

        $rejects = self::open($this->rejectsPath($id), 'wb');
        (new RejectsWriter())->write($plan, $rejects);
        self::close($rejects);
    }

    /**
     * @param Meta $meta
     */
    public function writeMeta(string $id, array $meta): void
    {
        $temporary = $this->path($id, self::META . '.tmp');
        $handle = self::open($temporary, 'wb');
        fwrite($handle, json_encode($meta, self::JSON));
        self::close($handle);
        rename($temporary, $this->path($id, self::META));
    }

    /**
     * @return Meta|null null when there is no such preview
     */
    public function meta(string $id): ?array
    {
        $json = @file_get_contents($this->path($id, self::META));
        if ($json === false) {
            return null;
        }

        /** @var array<string, mixed> $meta */
        $meta = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        /** @var Meta */
        return $meta + ['warnings' => []]; // Not every stored preview has them.
    }

    /**
     * Reads the whole file to count the matches, but holds only one page of it.
     *
     * @return array{total: int, offset: int, limit: int, rows: list<array<string, mixed>>}
     */
    public function rows(string $id, string $action, string $reason, string $search, int $offset, int $limit): array
    {
        // Quotes inside values are escaped, so these can only match the fields themselves.
        $needles = [];
        if ($action !== '') {
            $needles[] = sprintf('"action":"%s"', $action);
        }
        if ($reason !== '') {
            $needles[] = sprintf('"reason":"%s"', $reason);
        }
        $search = mb_strtolower($search);

        $matches = static function (string $line) use ($needles, $search): bool {
            foreach ($needles as $needle) {
                if (!str_contains($line, $needle)) {
                    return false;
                }
            }
            if ($search === '') {
                return true;
            }
            /** @var array{email: string, courseCode: string, message: ?string} $row */
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            return str_contains(
                mb_strtolower("{$row['email']}\n{$row['courseCode']}\n{$row['message']}"),
                $search,
            );
        };

        return $this->page($id, self::ROWS, $offset, $limit, $matches);
    }

    /**
     * @return array{total: int, offset: int, limit: int, rows: list<array<string, mixed>>}
     */
    public function removals(string $id, int $offset, int $limit): array
    {
        return $this->page($id, self::REMOVALS, $offset, $limit, static fn (): bool => true);
    }

    /**
     * Cleans up after an upload that could not be previewed.
     */
    public function discard(string $id): void
    {
        foreach ([self::UPLOAD, self::ROWS, self::REMOVALS, self::REJECTS, self::META . '.tmp'] as $name) {
            @unlink($this->path($id, $name));
        }
        @rmdir($this->path($id));
    }

    /**
     * @param callable(string): bool $matches
     *
     * @return array{total: int, offset: int, limit: int, rows: list<array<string, mixed>>}
     */
    private function page(string $id, string $name, int $offset, int $limit, callable $matches): array
    {
        $total = 0;
        $rows = [];
        $handle = self::open($this->path($id, $name), 'rb');
        while (($line = fgets($handle)) !== false) {
            if (!$matches($line)) {
                continue;
            }
            if ($total >= $offset && count($rows) < $limit) {
                /** @var array<string, mixed> $row */
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $rows[] = $row;
            }
            $total++;
        }
        fclose($handle);

        return ['total' => $total, 'offset' => $offset, 'limit' => $limit, 'rows' => $rows];
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     */
    private function writeLines(string $id, string $name, iterable $rows): void
    {
        $handle = self::open($this->path($id, $name), 'wb');
        foreach ($rows as $row) {
            fwrite($handle, json_encode($row, self::JSON) . "\n");
        }
        self::close($handle);
    }

    /**
     * Ids come from URLs. Anything but the exact format could point outside the storage directory.
     */
    private function path(string $id, string $name = ''): string
    {
        if (preg_match('/^[a-f0-9]{16}$/D', $id) !== 1) {
            throw new \InvalidArgumentException('invalid preview id');
        }

        return rtrim("{$this->root}/{$id}/{$name}", '/');
    }

    /**
     * @return resource
     */
    private static function open(string $path, string $mode)
    {
        $handle = @fopen($path, $mode);
        if ($handle === false) {
            throw new \RuntimeException('cannot open ' . $path);
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private static function close($handle): void
    {
        // A full disk shows up here at the latest.
        if (!fflush($handle) || !fclose($handle)) {
            throw new \RuntimeException('cannot write a preview file: is the disk full?');
        }
    }
}
