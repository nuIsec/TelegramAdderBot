<?php

declare(strict_types=1);

namespace App\Config;

use RuntimeException;

/**
 * Application configuration loaded strictly from .env / environment variables.
 * Configured for PHP 8.6 and MySQL (PDO) + MTProto credentials.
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
        public readonly string $dbHost,
        public readonly int $dbPort,
        public readonly string $dbDatabase,
        public readonly string $dbUsername,
        public readonly string $dbPassword,
        public readonly string $dbCharset,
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
        $phpBinary = self::resolvePhpCliBinary(self::env('PHP_BINARY'));

        $dbHost = self::env('DB_HOST', '127.0.0.1');
        $dbPortRaw = self::env('DB_PORT', '3306');
        $dbPort = ctype_digit($dbPortRaw) ? (int) $dbPortRaw : 3306;
        $dbDatabase = self::env('DB_DATABASE');
        $dbUsername = self::env('DB_USERNAME');
        $dbPassword = self::env('DB_PASSWORD');
        $dbCharset = self::env('DB_CHARSET', 'utf8mb4');
        $dbEncryptionKey = self::env('DB_ENCRYPTION_KEY');

        if ($dbDatabase === '' || $dbUsername === '') {
            throw new RuntimeException('MySQL configuration missing: set DB_DATABASE and DB_USERNAME in .env.');
        }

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
            phpBinary: $phpBinary,
            dbHost: $dbHost !== '' ? $dbHost : '127.0.0.1',
            dbPort: $dbPort > 0 ? $dbPort : 3306,
            dbDatabase: $dbDatabase,
            dbUsername: $dbUsername,
            dbPassword: $dbPassword,
            dbCharset: $dbCharset !== '' ? $dbCharset : 'utf8mb4',
            dbEncryptionKey: $dbEncryptionKey,
        );
    }

    private static function resolvePhpCliBinary(string $configured): string
    {
        if ($configured !== '' && $configured !== 'php') {
            return $configured;
        }

        if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && is_string(PHP_BINARY) && PHP_BINARY !== '') {
            return PHP_BINARY;
        }

        $candidates = [
            '/usr/alwaysdata/php/8.6/bin/php',
            '/usr/alwaysdata/php/8.5/bin/php',
            '/usr/alwaysdata/php/8.4/bin/php',
            rtrim(PHP_BINDIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'php',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && !str_contains($candidate, 'php-fpm') && @is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'php';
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
