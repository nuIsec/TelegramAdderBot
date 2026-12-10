<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Idempotent SQL schema migrator creating core tables across SQLite, MySQL,
 * and PostgreSQL, plus running custom SQL files in database/migrations/.
 */
final class Migrator
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $baseDir,
    ) {
    }

    /** @return string[] List of newly applied migration names */
    public function migrate(): array
    {
        $pdo = $this->connection->pdo();
        $driver = $this->connection->driver();

        foreach ($this->coreStatements($driver) as $sql) {
            $pdo->exec($sql);
        }

        $applied = [];
        $migrationsDir = $this->baseDir . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        if (!is_dir($migrationsDir)) {
            return $applied;
        }

        $files = glob($migrationsDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);

        $existing = $pdo->query('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $existingSet = array_flip(array_map('strval', $existing));

        $insertStmt = $pdo->prepare(
            'INSERT INTO migrations (name, applied_at) VALUES (:name, :applied_at)'
        );

        foreach ($files as $file) {
            $name = basename($file);
            if (isset($existingSet[$name])) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                continue;
            }

            $pdo->beginTransaction();
            try {
                $pdo->exec($sql);
                $insertStmt->execute([
                    ':name' => $name,
                    ':applied_at' => gmdate('c'),
                ]);
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }
                $applied[] = $name;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
            }
        }

        return $applied;
    }

    /** @return string[] */
    private function coreStatements(string $driver): array
    {
        $autoIncPk = match ($driver) {
            'mysql' => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGSERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
        };

        $textType = $driver === 'mysql' ? 'VARCHAR(191)' : 'TEXT';
        $longText = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $bigInt = $driver === 'mysql' ? 'BIGINT' : 'BIGINT';

        return [
            "CREATE TABLE IF NOT EXISTS migrations (
                id {$autoIncPk},
                name {$textType} NOT NULL UNIQUE,
                applied_at VARCHAR(64) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS settings (
                key_name {$textType} NOT NULL PRIMARY KEY,
                value_text {$longText} NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS force_sub_channels (
                channel_id VARCHAR(128) NOT NULL PRIMARY KEY,
                username VARCHAR(191) NULL,
                title VARCHAR(255) NOT NULL,
                invite_link VARCHAR(512) NULL,
                created_at VARCHAR(64) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS users (
                id {$bigInt} NOT NULL PRIMARY KEY,
                username VARCHAR(191) NULL,
                first_name VARCHAR(255) NOT NULL DEFAULT '',
                language VARCHAR(16) NOT NULL DEFAULT 'en',
                created_at VARCHAR(64) NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS user_states (
                user_id {$bigInt} NOT NULL PRIMARY KEY,
                flow VARCHAR(64) NOT NULL,
                step VARCHAR(64) NOT NULL,
                data_json {$longText} NOT NULL,
                updated_at {$bigInt} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS accounts (
                id {$autoIncPk},
                user_id {$bigInt} NOT NULL,
                phone VARCHAR(32) NOT NULL,
                label VARCHAR(255) NOT NULL DEFAULT '',
                username VARCHAR(191) NULL,
                authorized_at VARCHAR(64) NOT NULL,
                UNIQUE (user_id, phone)
            )",
            "CREATE TABLE IF NOT EXISTS mtproto_sessions (
                session_key VARCHAR(128) NOT NULL PRIMARY KEY,
                user_id {$bigInt} NOT NULL,
                phone VARCHAR(32) NOT NULL,
                encrypted_payload {$longText} NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS jobs (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                type VARCHAR(64) NOT NULL,
                payload_json {$longText} NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                created_at VARCHAR(64) NOT NULL
            )",
        ];
    }
}
