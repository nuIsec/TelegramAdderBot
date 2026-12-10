<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;
use Throwable;

/**
 * MySQL-only PDO database connection factory with prepared statements,
 * strict exception error handling, and automatic idle reconnect for
 * long-running worker/polling processes.
 */
final class Connection
{
    private ?PDO $pdo = null;
    private int $lastUsedAt = 0;

    public function __construct(private readonly Config $config)
    {
    }

    public function pdo(): PDO
    {
        $now = time();
        if ($this->pdo !== null && ($now - $this->lastUsedAt) >= 15) {
            try {
                $this->pdo->query('SELECT 1');
            } catch (Throwable $e) {
                $this->pdo = null;
            }
        }

        if ($this->pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $this->config->dbHost,
                $this->config->dbPort,
                $this->config->dbDatabase,
                $this->config->dbCharset
            );

            $this->pdo = new PDO($dsn, $this->config->dbUsername, $this->config->dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }

        $this->lastUsedAt = $now;
        return $this->pdo;
    }
}
