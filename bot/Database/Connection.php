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

    public function reset(): void
    {
        $this->pdo = null;
        $this->lastUsedAt = 0;
    }

    /**
     * Executes a DB callback with one automatic reconnect retry when MySQL
     * closes an idle connection (2006 gone away / 2013 lost connection).
     *
     * @template T
     * @param callable(PDO): T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation($this->pdo());
        } catch (Throwable $e) {
            if (!$this->isDisconnectException($e)) {
                throw $e;
            }
            $this->reset();
            return $operation($this->pdo());
        }
    }

    public static function isDisconnectException(Throwable $e): bool
    {
        $code = (string) $e->getCode();
        $msg = strtolower($e->getMessage());

        return $code === 'HY000' && (
            str_contains($msg, '2006')
            || str_contains($msg, '2013')
            || str_contains($msg, 'gone away')
            || str_contains($msg, 'lost connection')
        ) || str_contains($msg, 'mysql server has gone away')
          || str_contains($msg, 'lost connection to mysql server')
          || str_contains($msg, 'packets out of order');
    }
}

