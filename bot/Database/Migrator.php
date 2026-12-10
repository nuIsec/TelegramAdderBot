<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * Idempotent MySQL schema migrator creating core InnoDB tables and
 * executing custom SQL migration files in database/migrations/.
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

        foreach ($this->coreStatements() as $sql) {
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

            try {
                // Note: MySQL DDL statements cause an implicit commit, so execute DDL then record migration.
                $pdo->exec($sql);
                $insertStmt->execute([
                    ':name' => $name,
                    ':applied_at' => gmdate('c'),
                ]);
                $applied[] = $name;
            } catch (\Throwable $e) {
                throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
            }
        }

        return $applied;
    }

    /** @return string[] */
    private function coreStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS migrations (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(191) NOT NULL UNIQUE,
                applied_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS settings (
                key_name VARCHAR(191) NOT NULL PRIMARY KEY,
                value_text LONGTEXT NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS force_sub_channels (
                channel_id VARCHAR(128) NOT NULL PRIMARY KEY,
                username VARCHAR(191) NULL,
                title VARCHAR(255) NOT NULL,
                invite_link VARCHAR(512) NULL,
                created_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS users (
                id BIGINT NOT NULL PRIMARY KEY,
                username VARCHAR(191) NULL,
                first_name VARCHAR(255) NOT NULL DEFAULT '',
                language VARCHAR(16) NOT NULL DEFAULT 'en',
                created_at VARCHAR(64) NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS user_states (
                user_id BIGINT NOT NULL PRIMARY KEY,
                flow VARCHAR(64) NOT NULL,
                step VARCHAR(64) NOT NULL,
                data_json LONGTEXT NOT NULL,
                updated_at BIGINT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS accounts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT NOT NULL,
                phone VARCHAR(32) NOT NULL,
                label VARCHAR(255) NOT NULL DEFAULT '',
                username VARCHAR(191) NULL,
                authorized_at VARCHAR(64) NOT NULL,
                UNIQUE KEY uniq_user_phone (user_id, phone)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS mtproto_sessions (
                session_key VARCHAR(128) NOT NULL PRIMARY KEY,
                user_id BIGINT NOT NULL,
                phone VARCHAR(32) NOT NULL,
                encrypted_payload LONGTEXT NOT NULL,
                updated_at VARCHAR(64) NOT NULL,
                KEY idx_sessions_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS jobs (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                type VARCHAR(64) NOT NULL,
                payload_json LONGTEXT NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                created_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS extracted_lists (
                user_id BIGINT NOT NULL PRIMARY KEY,
                source_target VARCHAR(255) NOT NULL DEFAULT '',
                members_count INT NOT NULL DEFAULT 0,
                payload_json LONGTEXT NOT NULL,
                updated_at VARCHAR(64) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }
}
