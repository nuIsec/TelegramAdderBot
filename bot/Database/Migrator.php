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
    public const SCHEMA_VERSION = '2026-12-11-v3';

    public function __construct(
        private readonly Connection $connection,
        private readonly string $baseDir,
    ) {
    }

    /**
     * Runs migrations only when schema_version is missing or outdated,
     * avoiding 11+ DDL/inspection queries on every webhook request.
     *
     * @return string[]
     */
    public function migrateIfNeeded(): array
    {
        $pdo = $this->connection->pdo();
        try {
            $stmt = $pdo->prepare("SELECT value_text FROM settings WHERE key_name = 'schema_version' LIMIT 1");
            $stmt->execute();
            if ($stmt->fetchColumn() === self::SCHEMA_VERSION) {
                return [];
            }
        } catch (\Throwable $e) {
            // Core tables do not exist yet; run full migrate() below.
        }

        return $this->migrate();
    }

    /** @return string[] List of newly applied migration names */
    public function migrate(): array
    {
        $pdo = $this->connection->pdo();

        foreach ($this->coreStatements() as $sql) {
            $pdo->exec($sql);
        }

        $this->ensureAccountMonitorColumns($pdo);

        $applied = [];
        $migrationsDir = $this->baseDir . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        if (is_dir($migrationsDir)) {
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
        }

        $verStmt = $pdo->prepare(
            "INSERT INTO settings (key_name, value_text, updated_at)
             VALUES ('schema_version', :ver, :updated_at)
             ON DUPLICATE KEY UPDATE value_text = VALUES(value_text), updated_at = VALUES(updated_at)"
        );
        $verStmt->execute([
            ':ver' => self::SCHEMA_VERSION,
            ':updated_at' => gmdate('c'),
        ]);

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
                status VARCHAR(32) NOT NULL DEFAULT 'active',
                monitor_enabled TINYINT(1) NOT NULL DEFAULT 1,
                notified_logout TINYINT(1) NOT NULL DEFAULT 0,
                last_checked_at BIGINT NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_user_phone (user_id, phone),
                KEY idx_accounts_monitor (monitor_enabled, notified_logout, last_checked_at)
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

            "CREATE TABLE IF NOT EXISTS user_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT NOT NULL,
                job_id VARCHAR(64) NULL,
                level VARCHAR(16) NOT NULL DEFAULT 'info',
                event_type VARCHAR(48) NOT NULL,
                target VARCHAR(255) NULL,
                phone VARCHAR(32) NULL,
                message_enc LONGTEXT NOT NULL,
                created_at BIGINT NOT NULL,
                KEY idx_user_logs_uid_created (user_id, created_at, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    private function ensureAccountMonitorColumns(PDO $pdo): void
    {
        $rows = $pdo->query('SHOW COLUMNS FROM accounts')->fetchAll(PDO::FETCH_ASSOC);
        $existing = [];
        foreach ($rows as $row) {
            if (isset($row['Field'])) {
                $existing[(string) $row['Field']] = true;
            }
        }

        $alterations = [
            'status' => "ALTER TABLE accounts ADD COLUMN status VARCHAR(32) NOT NULL DEFAULT 'active' AFTER authorized_at",
            'monitor_enabled' => 'ALTER TABLE accounts ADD COLUMN monitor_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER status',
            'notified_logout' => 'ALTER TABLE accounts ADD COLUMN notified_logout TINYINT(1) NOT NULL DEFAULT 0 AFTER monitor_enabled',
            'last_checked_at' => 'ALTER TABLE accounts ADD COLUMN last_checked_at BIGINT NOT NULL DEFAULT 0 AFTER notified_logout',
        ];

        foreach ($alterations as $column => $sql) {
            if (!isset($existing[$column])) {
                $pdo->exec($sql);
            }
        }
    }
}
