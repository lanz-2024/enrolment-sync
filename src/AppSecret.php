<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Exception\ConfigError;

/**
 * The key that signs preview tokens: APP_SECRET, or a random one created on first use.
 */
final class AppSecret
{
    public static function load(Config $config): string
    {
        if ($config->appSecret !== '') {
            return $config->appSecret;
        }

        $path = $config->storageDir . '/app_secret';
        if (!is_dir($config->storageDir) && !@mkdir($config->storageDir, 0770, true) && !is_dir($config->storageDir)) {
            throw new ConfigError(sprintf('cannot create the storage directory %s', $config->storageDir));
        }

        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new ConfigError(sprintf('cannot open %s; set APP_SECRET or fix the permissions', $path));
        }

        try {
            // Two processes starting together must end up with the same secret.
            flock($handle, LOCK_EX);
            $secret = (string) stream_get_contents($handle);
            if ($secret === '') {
                chmod($path, 0600);
                $secret = bin2hex(random_bytes(32));
                if (fwrite($handle, $secret) !== strlen($secret) || !fflush($handle)) {
                    throw new ConfigError(sprintf('cannot write %s', $path));
                }
            }

            return $secret;
        } finally {
            fclose($handle);
        }
    }
}
