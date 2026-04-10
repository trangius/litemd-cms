<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Singleton PDO database connection. Reads credentials from admin/config.php
// and connects to MySQL with UTF-8 and exception error mode.
// ----------------------------------------------------------------------------
final class Database
{
    private static ?\PDO $pdo = null;

    // ----------------------------------------------------------------------------
    // Return a shared PDO instance, creating it on first call. Throws a
    // RuntimeException if the config file is missing or connection fails.
    // ----------------------------------------------------------------------------
    public static function connect(): \PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $configFile = dirname(__DIR__) . '/admin/config.php';
        if (!is_file($configFile)) {
            throw new \RuntimeException('Database config file not found.');
        }

        $config = (array) require $configFile;

        $host = (string) ($config['DB_HOST'] ?? 'localhost');
        $name = (string) ($config['DB_NAME'] ?? '');
        $user = (string) ($config['DB_USER'] ?? 'root');
        $pass = (string) ($config['DB_PASS'] ?? '');

        // Build DSN and connect with sensible defaults
        $dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';

        self::$pdo = new \PDO($dsn, $user, $pass, [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        return self::$pdo;
    }
}
