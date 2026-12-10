<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;
use RuntimeException;

/**
 * PDO database connection factory supporting SQLite (default), MySQL/MariaDB,
 * and PostgreSQL with strict prepared statements and exception error handling.
 */
final class Connection
{
    private ?PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function driver(): string
    {
        return $this->config->dbDriver;
    }

    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $driver = $this->config->dbDriver;

        if ($driver === 'sqlite') {
            $dbDir = dirname($this->config->dbPath);
            if (!is_dir($dbDir) && !@mkdir($dbDir, 0750, true) && !is_dir($dbDir)) {
                throw new RuntimeException("Unable to create database directory: {$dbDir}");
            }

            $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            $this->pdo = $pdo;
            return $this->pdo;
        }

        if ($driver === 'mysql') {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $this->config->dbHost,
                $this->config->dbPort > 0 ? $this->config->dbPort : 3306,
                $this->config->dbDatabase
            );
            $this->pdo = new PDO($dsn, $this->config->dbUsername, $this->config->dbPassword, $options);
            return $this->pdo;
        }

        if ($driver === 'pgsql') {
            $dsn = sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $this->config->dbHost,
                $this->config->dbPort > 0 ? $this->config->dbPort : 5432,
                $this->config->dbDatabase
            );
            $this->pdo = new PDO($dsn, $this->config->dbUsername, $this->config->dbPassword, $options);
            return $this->pdo;
        }

        throw new RuntimeException("Unsupported DB_DRIVER: {$driver}. Use sqlite, mysql, or pgsql.");
    }
}
