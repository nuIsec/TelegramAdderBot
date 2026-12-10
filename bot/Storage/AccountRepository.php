<?php

declare(strict_types=1);

namespace App\Storage;

use App\Config\Config;
use App\Database\Connection;
use App\Database\Crypto;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Ports account/session management from Python manager.py to PDO SQL + AES-256-GCM
 * encrypted session vault (`accounts` and `mtproto_sessions` tables) to prevent
 * plaintext session/account leaks on disk.
 */
final class AccountRepository
{
    public function __construct(
        private readonly Config $config,
        private readonly Connection $db,
        private readonly Crypto $crypto,
    ) {
    }

    public static function isValidPhone(string $phone): bool
    {
        return preg_match('/^\+[1-9]\d{7,14}$/', trim($phone)) === 1;
    }

    public static function sanitizePhone(string $phone): string
    {
        $safe = preg_replace('/[^0-9+]/', '', trim($phone));
        if ($safe === null || $safe === '') {
            throw new InvalidArgumentException('Invalid phone number.');
        }
        return $safe;
    }

    public function userDir(int $userId): string
    {
        $dir = $this->config->sessionsPath . DIRECTORY_SEPARATOR . $userId;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    public function sessionPath(int $userId, string $phone): string
    {
        $dir = $this->userDir($userId);
        $target = $dir . DIRECTORY_SEPARATOR . self::sanitizePhone($phone) . '.madeline';
        $this->assertPathInsideSessions($target);
        return $target;
    }

    /** @return array<int, array<string, mixed>> */
    public function listAccounts(int $userId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT phone, label, username, authorized_at FROM accounts WHERE user_id = :user_id ORDER BY id ASC'
        );
        $stmt->execute([':user_id' => $userId]);

        $accounts = [];
        foreach ($stmt->fetchAll() as $row) {
            $accounts[] = [
                'phone' => (string) $row['phone'],
                'label' => (string) ($row['label'] ?: $row['phone']),
                'username' => $row['username'] !== null && $row['username'] !== '' ? (string) $row['username'] : null,
                'authorized_at' => (string) $row['authorized_at'],
            ];
        }
        return $accounts;
    }

    public function hasAccount(int $userId, string $phone): bool
    {
        $normalized = self::sanitizePhone($phone);
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM accounts WHERE user_id = :user_id AND phone = :phone'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':phone' => $normalized,
        ]);
        return $stmt->fetchColumn() !== false;
    }

    public function addOrUpdateAccount(int $userId, string $phone, string $label = '', ?string $username = null): void
    {
        $phone = self::sanitizePhone($phone);
        $displayLabel = $label !== '' ? $label : $phone;
        $now = gmdate('c');

        $sql = match ($this->db->driver()) {
            'mysql' => 'INSERT INTO accounts (user_id, phone, label, username, authorized_at)
                        VALUES (:user_id, :phone, :label, :username, :authorized_at)
                        ON DUPLICATE KEY UPDATE label = VALUES(label), username = VALUES(username),
                        authorized_at = VALUES(authorized_at)',
            default => 'INSERT INTO accounts (user_id, phone, label, username, authorized_at)
                        VALUES (:user_id, :phone, :label, :username, :authorized_at)
                        ON CONFLICT(user_id, phone) DO UPDATE SET label = excluded.label,
                        username = excluded.username, authorized_at = excluded.authorized_at',
        };

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':phone' => $phone,
            ':label' => $displayLabel,
            ':username' => $username,
            ':authorized_at' => $now,
        ]);
    }

    public function countAllAccounts(): int
    {
        $val = $this->db->pdo()->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
        return (int) $val;
    }

    /**
     * Encrypts and stores a MadelineProto session directory/file in the `mtproto_sessions`
     * SQL table so session credentials survive redeploys without plaintext exposure.
     */
    public function syncSessionByPath(string $sessionPath): void
    {
        $meta = $this->parseSessionMeta($sessionPath);
        if ($meta === null) {
            return;
        }

        $bundle = $this->packPath($sessionPath);
        if ($bundle === null) {
            return;
        }

        $compressed = gzcompress($bundle, 6);
        if ($compressed === false) {
            throw new RuntimeException('Failed to compress MTProto session archive.');
        }

        $encrypted = $this->crypto->encrypt($compressed);
        $sessionKey = $this->sessionKey($meta['user_id'], $meta['phone']);
        $now = gmdate('c');

        $sql = match ($this->db->driver()) {
            'mysql' => 'INSERT INTO mtproto_sessions (session_key, user_id, phone, encrypted_payload, updated_at)
                        VALUES (:session_key, :user_id, :phone, :encrypted_payload, :updated_at)
                        ON DUPLICATE KEY UPDATE encrypted_payload = VALUES(encrypted_payload),
                        updated_at = VALUES(updated_at)',
            default => 'INSERT INTO mtproto_sessions (session_key, user_id, phone, encrypted_payload, updated_at)
                        VALUES (:session_key, :user_id, :phone, :encrypted_payload, :updated_at)
                        ON CONFLICT(session_key) DO UPDATE SET encrypted_payload = excluded.encrypted_payload,
                        updated_at = excluded.updated_at',
        };

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            ':session_key' => $sessionKey,
            ':user_id' => $meta['user_id'],
            ':phone' => $meta['phone'],
            ':encrypted_payload' => $encrypted,
            ':updated_at' => $now,
        ]);
    }

    /**
     * Restores an encrypted session from `mtproto_sessions` to local runtime cache
     * when the local MadelineProto session folder/file does not exist yet.
     */
    public function restoreSessionByPath(string $sessionPath): void
    {
        $this->assertPathInsideSessions($sessionPath);
        if (file_exists($sessionPath)) {
            return;
        }

        $meta = $this->parseSessionMeta($sessionPath);
        if ($meta === null) {
            return;
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT encrypted_payload FROM mtproto_sessions WHERE session_key = :session_key'
        );
        $stmt->execute([':session_key' => $this->sessionKey($meta['user_id'], $meta['phone'])]);
        $encrypted = $stmt->fetchColumn();

        if (!is_string($encrypted) || $encrypted === '') {
            return;
        }

        $compressed = $this->crypto->decrypt($encrypted);
        $json = @gzuncompress($compressed);
        if (!is_string($json)) {
            throw new RuntimeException('Failed to decompress stored MTProto session.');
        }

        $this->unpackToPath($sessionPath, $json);
    }

    private function sessionKey(int $userId, string $phone): string
    {
        return hash('sha256', $userId . '|' . self::sanitizePhone($phone));
    }

    /** @return array{user_id: int, phone: string}|null */
    private function parseSessionMeta(string $sessionPath): ?array
    {
        $this->assertPathInsideSessions($sessionPath);
        $base = rtrim($this->config->sessionsPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $relative = substr($sessionPath, strlen($base));
        $parts = explode(DIRECTORY_SEPARATOR, $relative);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return null;
        }
        $phone = str_ends_with($parts[1], '.madeline')
            ? substr($parts[1], 0, -9)
            : $parts[1];
        if ($phone === '') {
            return null;
        }

        return [
            'user_id' => (int) $parts[0],
            'phone' => self::sanitizePhone($phone),
        ];
    }

    private function assertPathInsideSessions(string $targetPath): void
    {
        $base = rtrim($this->config->sessionsPath, DIRECTORY_SEPARATOR);
        $normalizedTarget = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $targetPath);
        $normalizedBase = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $base);

        if (str_contains($normalizedTarget, '..') || !str_starts_with($normalizedTarget, $normalizedBase . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Session path escapes configured SESSIONS_PATH.');
        }
    }

    private function packPath(string $sessionPath): ?string
    {
        if (is_file($sessionPath)) {
            $raw = file_get_contents($sessionPath);
            if ($raw === false) {
                return null;
            }
            return json_encode([
                'kind' => 'file',
                'data' => base64_encode($raw),
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        if (!is_dir($sessionPath)) {
            return null;
        }

        $files = [];
        $baseLen = strlen(rtrim($sessionPath, DIRECTORY_SEPARATOR)) + 1;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sessionPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $full = $fileInfo->getPathname();
            $rel = str_replace('\\', '/', substr($full, $baseLen));
            $content = file_get_contents($full);
            if ($content !== false) {
                $files[$rel] = base64_encode($content);
            }
        }

        return json_encode([
            'kind' => 'dir',
            'files' => $files,
        ], JSON_UNESCAPED_SLASHES) ?: null;
    }

    private function unpackToPath(string $sessionPath, string $json): void
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return;
        }

        $parent = dirname($sessionPath);
        if (!is_dir($parent)) {
            @mkdir($parent, 0700, true);
        }

        if (($decoded['kind'] ?? '') === 'file' && is_string($decoded['data'] ?? null)) {
            $raw = base64_decode($decoded['data'], true);
            if ($raw !== false) {
                file_put_contents($sessionPath, $raw, LOCK_EX);
                @chmod($sessionPath, 0600);
            }
            return;
        }

        if (($decoded['kind'] ?? '') === 'dir' && is_array($decoded['files'] ?? null)) {
            if (!is_dir($sessionPath)) {
                @mkdir($sessionPath, 0700, true);
            }
            $root = rtrim($sessionPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            foreach ($decoded['files'] as $rel => $b64) {
                if (!is_string($rel) || !is_string($b64) || str_contains($rel, '..')) {
                    continue;
                }
                $dest = $root . str_replace('/', DIRECTORY_SEPARATOR, ltrim($rel, '/'));
                $destDir = dirname($dest);
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0700, true);
                }
                $raw = base64_decode($b64, true);
                if ($raw !== false) {
                    file_put_contents($dest, $raw, LOCK_EX);
                    @chmod($dest, 0600);
                }
            }
        }
    }
}
