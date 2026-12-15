<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\AppSecret;
use EnrolmentSync\Config;
use EnrolmentSync\Exception\ConfigError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDefaultsApplyWhenNothingIsSet(): void
    {
        $config = Config::fromEnv([]);

        self::assertSame('127.0.0.1', $config->dbHost);
        self::assertSame(5432, $config->dbPort);
        self::assertSame('sync', $config->dbName);
        self::assertSame('', $config->dbPassword);
        self::assertSame(dirname(__DIR__, 2) . '/storage', $config->storageDir);
        self::assertSame(30, $config->importLockTimeoutSeconds);
        self::assertSame(3600, $config->previewTokenTtlSeconds);
        self::assertNull($config->importRoot);
        self::assertSame(['localhost', '127.0.0.1', '[::1]', 'api'], $config->allowedHosts);
    }

    public function testEnvironmentOverridesDefaults(): void
    {
        $config = Config::fromEnv(['DB_HOST' => 'db', 'DB_PORT' => '6000', 'IMPORT_LOCK_TIMEOUT' => '5']);

        self::assertSame('db', $config->dbHost);
        self::assertSame(6000, $config->dbPort);
        self::assertSame(5, $config->importLockTimeoutSeconds);
        self::assertSame('/imports', Config::fromEnv(['IMPORT_ROOT' => '/imports'])->importRoot);
    }

    #[DataProvider('badNumbers')]
    public function testUnusableNumbersAreNamedInTheError(string $value): void
    {
        $this->expectException(ConfigError::class);
        $this->expectExceptionMessage('DB_PORT');

        Config::fromEnv(['DB_PORT' => $value]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badNumbers(): iterable
    {
        yield 'text' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'too large' => ['99999999999'];
    }

    public function testASecretIsGeneratedOnceAndKeptPrivate(): void
    {
        $dir = sys_get_temp_dir() . '/enrolment-sync-' . bin2hex(random_bytes(6));
        $config = Config::fromEnv(['STORAGE_DIR' => $dir]);

        try {
            $first = AppSecret::load($config);

            self::assertSame(64, strlen($first));
            self::assertSame($first, AppSecret::load($config));
            self::assertSame(0600, fileperms($dir . '/app_secret') & 0777);
        } finally {
            @unlink($dir . '/app_secret');
            @rmdir($dir);
        }
    }

    public function testAConfiguredSecretWins(): void
    {
        self::assertSame('from-env', AppSecret::load(Config::fromEnv(['APP_SECRET' => 'from-env'])));
    }
}
