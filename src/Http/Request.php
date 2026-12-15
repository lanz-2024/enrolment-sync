<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

/**
 * The parts of an HTTP request the API looks at.
 */
final readonly class Request
{
    /**
     * @param array<mixed> $query
     * @param array<mixed> $form
     * @param array<mixed> $files  as in $_FILES
     * @param string       $host   the Host header, '' when there is none
     * @param ?string      $origin the Origin header, null when there is none
     */
    private function __construct(
        public string $method,
        public string $path,
        private array $query,
        private array $form,
        private array $files,
        private int $contentLength,
        public string $host,
        public ?string $origin,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $length = $_SERVER['CONTENT_LENGTH'] ?? 0;
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

        return new self(
            is_string($method) ? $method : 'GET',
            is_string($uri) ? (string) strtok($uri, '?') : '/',
            $_GET,
            $_POST,
            $_FILES,
            is_numeric($length) ? (int) $length : 0,
            is_string($host) ? $host : '',
            is_string($origin) ? $origin : null,
        );
    }

    /**
     * A query parameter; empty and missing mean the same.
     */
    public function query(string $name): string
    {
        $value = $this->query[$name] ?? '';
        if (!is_string($value)) {
            throw new HttpError(400, 'invalid_query', sprintf('%s must be a single value', $name));
        }

        return $value;
    }

    public function formFlag(string $name): bool
    {
        return in_array($this->form[$name] ?? '', ['1', 'true', 'on'], true);
    }

    /**
     * @return array<mixed>
     */
    public function json(): array
    {
        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($body)) {
            throw new HttpError(400, 'invalid_json', 'the request body must be a JSON object');
        }

        return $body;
    }

    /**
     * @return array{path: string, name: string} the temporary file and the name it had on the client
     */
    public function upload(string $name): array
    {
        $file = $this->files[$name] ?? null;
        // PHP drops the whole body when it exceeds post_max_size, so the upload is not just too large, it is gone.
        if ($file === null && $this->contentLength > ini_parse_quantity((string) ini_get('post_max_size'))) {
            throw $this->tooLarge();
        }
        if (!is_array($file) || !is_int($file['error'] ?? null)) {
            throw new HttpError(400, 'no_file', sprintf('send the CSV as multipart field "%s"', $name));
        }

        $error = $file['error'];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw $this->tooLarge();
        }
        if ($error === UPLOAD_ERR_NO_FILE || $error === UPLOAD_ERR_PARTIAL) {
            throw new HttpError(400, 'no_file', 'no complete file was received');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name']) || !is_string($file['name'])) {
            throw new HttpError(500, 'upload_failed', 'the server could not store the upload');
        }

        return ['path' => $file['tmp_name'], 'name' => self::cleanName($file['name'])];
    }

    private function tooLarge(): HttpError
    {
        return new HttpError(413, 'file_too_large', sprintf(
            'the file is larger than the limit of %s',
            (string) ini_get('upload_max_filesize'),
        ));
    }

    private static function cleanName(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', basename(mb_scrub($name, 'UTF-8')));

        return $name === null || $name === '' ? 'upload.csv' : mb_substr($name, 0, 255);
    }
}
