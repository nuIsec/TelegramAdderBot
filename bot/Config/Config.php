<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

/**
 * Application configuration loaded strictly from .env / environment variables.
 * Supports PHP 8.6+ and PDO databases (SQLite, MySQL, PostgreSQL) plus MTProto credentials.
 */
final class Config
{
    public const SUPPORTED_LANGUAGES = ['en', 'ar', 'es', 'ru', 'zh'];

    /** @param int[] $adminIds */
    public function __construct(
        public readonly string $baseDir,
        public readonly string $botToken,
        public readonly array $adminIds,
        public readonly string $defaultLanguage,
        public readonly int $apiId,
        public readonly string $apiHash,
        public readonly string $sessionsPath,
        public readonly string $exportsPath,
        public readonly string $storagePath,
        public readonly string $webhookSecret,
        public readonly string $phpBinary,
        public readonly string $dbDriver,
        public readonly string $dbPath,
        public readonly string $dbHost,
        public readonly int $dbPort,
        public readonly string $dbDatabase,
        public readonly string $dbUsername,
        public readonly string $dbPassword,
        public readonly string $dbEncryptionKey,
    ) {
        $this->ensureDirectory($this->sessionsPath);
        $this->ensureDirectory($this->exportsPath);
        $this->ensureDirectory($this->storagePath);
    }

    public static function fromEnv(string $baseDir): self
    {
        $botToken = self::env('BOT_TOKEN');
        if ($botToken === '') {
            throw new RuntimeException('BOT_TOKEN is missing in .env.');
        }

        $adminIdsRaw = self::env('ADMIN_IDS');
        $adminIds = [];
        if ($adminIdsRaw !== '') {
            foreach (explode(',', $adminIdsRaw) as $part) {
                $part = trim($part);
                if ($part !== '' && preg_match('/^-?\d+$/', $part)) {
                    $adminIds[] = (int) $part;
                }
            }
        }
        $adminIds = array_values(array_unique($adminIds));

        $defaultLanguage = strtolower(self::env('DEFAULT_LANGUAGE', 'en'));
        if (!in_array($defaultLanguage, self::SUPPORTED_LANGUAGES, true)) {
            $defaultLanguage = 'en';
        }

        $apiIdRaw = self::env('API_ID');
        if ($apiIdRaw === '') {
            $apiIdRaw = self::env('TELEGRAM_API_ID');
        }
        $apiHash = self::env('API_HASH');
        if ($apiHash === '') {
            $apiHash = self::env('TELEGRAM_API_HASH');
        }
        $apiId = ctype_digit($apiIdRaw) ? (int) $apiIdRaw : 0;

        $sessionsPath = self::resolvePath($baseDir, self::env('SESSIONS_PATH', 'storage/sessions'));
        $exportsPath = self::resolvePath($baseDir, self::env('EXPORTS_PATH', 'storage/exports'));
        $storagePath = self::resolvePath($baseDir, self::env('STORAGE_PATH', 'storage/state'));
        $webhookSecret = self::env('WEBHOOK_SECRET');
        $phpBinary = self::env('PHP_BINARY', 'php');

        $dbDriver = strtolower(self::env('DB_DRIVER', 'sqlite'));
        if (!in_array($dbDriver, ['sqlite', 'mysql', 'pgsql'], true)) {
            $dbDriver = 'sqlite';
        }
        $dbPath = self::resolvePath($baseDir, self::env('DB_PATH', 'database/bot.sqlite'));
        $dbHost = self::env('DB_HOST', '127.0.0.1');
        $dbPortRaw = self::env('DB_PORT');
        $dbPort = ctype_digit($dbPortRaw) ? (int) $dbPortRaw : ($dbDriver === 'pgsql' ? 5432 : 3306);
        $dbDatabase = self::env('DB_DATABASE', 'telegram_bot');
        $dbUsername = self::env('DB_USERNAME', '');
        $dbPassword = self::env('DB_PASSWORD', '');
        $dbEncryptionKey = self::env('DB_ENCRYPTION_KEY', '');

        return new self(
            baseDir: rtrim($baseDir, DIRECTORY_SEPARATOR),
            botToken: $botToken,
            adminIds: $adminIds,
            defaultLanguage: $defaultLanguage,
            apiId: $apiId,
            apiHash: $apiHash,
            sessionsPath: $sessionsPath,
            exportsPath: $exportsPath,
            storagePath: $storagePath,
            webhookSecret: $webhookSecret,
            phpBinary: $phpBinary !== '' ? $phpBinary : 'php',
            dbDriver: $dbDriver,
            dbPath: $dbPath,
            dbHost: $dbHost,
            dbPort: $dbPort,
            dbDatabase: $dbDatabase,
            dbUsername: $dbUsername,
            dbPassword: $dbPassword,
            dbEncryptionKey: $dbEncryptionKey,
        );
    }

    public function isAdmin(int $userId): bool
    {
        return in_array($userId, $this->adminIds, true);
    }

    public function hasMtprotoCredentials(): bool
    {
        return $this->apiId > 0 && $this->apiHash !== '';
    }

    private static function env(string $key, string $default = ''): string
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($val === false || $val === null) {
            return $default;
        }
        return trim((string) $val);
    }

    private static function resolvePath(string $baseDir, string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return rtrim($baseDir, DIRECTORY_SEPARATOR);
        }
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\\\\/', $path)) {
            return rtrim($path, DIRECTORY_SEPARATOR);
        }
        return rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR);
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
    }
}
