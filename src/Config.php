<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Exception\ConfigError;

/**
 * Settings, read once from environment variables and passed to whoever needs them.
 */
final readonly class Config
{
    /**
     * @param ?string $importRoot the only directory the MCP server may read files from; null for any
     */
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        #[\SensitiveParameter]
        public string $dbPassword,
        public string $storageDir,
        public int $importLockTimeoutSeconds,
        #[\SensitiveParameter]
        public string $appSecret,
        public int $previewTokenTtlSeconds,
        public ?string $importRoot,
    ) {
    }

    /**
     * @param array<string, string> $env usually getenv()
     */
    public static function fromEnv(array $env): self
    {
        return new self(
            dbHost: self::string($env, 'DB_HOST', '127.0.0.1'),
            dbPort: self::positiveInt($env, 'DB_PORT', 5432),
            dbName: self::string($env, 'DB_NAME', 'sync'),
            dbUser: self::string($env, 'DB_USER', 'sync'),
            dbPassword: $env['DB_PASSWORD'] ?? '',
            storageDir: rtrim(self::string($env, 'STORAGE_DIR', dirname(__DIR__) . '/storage'), '/'),
            importLockTimeoutSeconds: self::positiveInt($env, 'IMPORT_LOCK_TIMEOUT', 30),
            appSecret: $env['APP_SECRET'] ?? '',
            previewTokenTtlSeconds: self::positiveInt($env, 'PREVIEW_TOKEN_TTL', 3600),
            importRoot: self::string($env, 'IMPORT_ROOT', '') ?: null,
        );
    }

    /**
     * @param array<string, string> $env
     */
    private static function string(array $env, string $name, string $default): string
    {
        $value = trim($env[$name] ?? '');

        return $value === '' ? $default : $value;
    }

    /**
     * @param array<string, string> $env
     */
    private static function positiveInt(array $env, string $name, int $default): int
    {
        $value = self::string($env, $name, (string) $default);
        // The upper bound keeps seconds-to-milliseconds inside PostgreSQL's 32-bit settings.
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2_000_000]]);
        if ($number === false) {
            throw new ConfigError(sprintf('%s must be a whole number between 1 and 2000000, got "%s"', $name, $value));
        }

        return $number;
    }
}
