<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * A response whose body is either text or a file that is sent without loading it.
 */
final readonly class Response
{
    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        private int $status,
        private array $headers,
        private string $body,
        private ?string $file = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    public static function error(int $status, string $code, string $message): self
    {
        return self::json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    public static function csvDownload(string $file, string $name): self
    {
        return new self(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $name),
            'Content-Length' => (string) filesize($file),
        ], '', $file);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if ($this->file !== null) {
            readfile($this->file);
        } else {
            echo $this->body;
        }
    }
}
