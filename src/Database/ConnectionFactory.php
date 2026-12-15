<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Config;
use EnrolmentSync\Exception\DatabaseError;
use Pdo\Pgsql;

final class ConnectionFactory
{
    public static function connect(Config $config): Pgsql
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=10',
            $config->dbHost,
            $config->dbPort,
            $config->dbName,
        );

        try {
            $connection = \PDO::connect($dsn, $config->dbUser, $config->dbPassword, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $connection->exec("SET TIME ZONE 'UTC'");
            $connection->exec("SET client_encoding TO 'UTF8'");
        } catch (\PDOException $e) {
            throw new DatabaseError(sprintf(
                'cannot connect to PostgreSQL at %s:%d (database "%s", user "%s"): %s',
                $config->dbHost,
                $config->dbPort,
                $config->dbName,
                $config->dbUser,
                $e->getMessage(),
            ), previous: $e);
        }

        \assert($connection instanceof Pgsql);

        return $connection;
    }
}
