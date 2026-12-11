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
            'SELECT phone, label, username, authorized_at, status, monitor_enabled, notified_logout, last_checked_at
             FROM accounts WHERE user_id = :user_id ORDER BY id ASC'
        );
        $stmt->execute([':user_id' => $userId]);

        $accounts = [];
        foreach ($stmt->fetchAll() as $row) {
            $accounts[] = [
                'phone' => (string) $row['phone'],
                'label' => (string) ($row['label'] ?: $row['phone']),
                'username' => $row['username'] !== null && $row['username'] !== '' ? (string) $row['username'] : null,
                'authorized_at' => (string) $row['authorized_at'],
                'status' => (string) (($row['status'] ?? '') !== '' ? $row['status'] : 'active'),
                'monitor_enabled' => ((int) ($row['monitor_enabled'] ?? 1)) === 1,
                'notified_logout' => ((int) ($row['notified_logout'] ?? 0)) === 1,
                'last_checked_at' => (int) ($row['last_checked_at'] ?? 0),
            ];
        }
        return $accounts;
    }

    /** @return array<string, mixed>|null */
    public function getAccount(int $userId, string $phone): ?array
    {
        $normalized = self::sanitizePhone($phone);
        $stmt = $this->db->pdo()->prepare(
            'SELECT phone, label, username, authorized_at, status, monitor_enabled, notified_logout, last_checked_at
             FROM accounts WHERE user_id = :user_id AND phone = :phone LIMIT 1'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':phone' => $normalized,
        ]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        return [
            'phone' => (string) $row['phone'],
            'label' => (string) ($row['label'] ?: $row['phone']),
            'username' => $row['username'] !== null && $row['username'] !== '' ? (string) $row['username'] : null,
            'authorized_at' => (string) $row['authorized_at'],
            'status' => (string) (($row['status'] ?? '') !== '' ? $row['status'] : 'active'),
            'monitor_enabled' => ((int) ($row['monitor_enabled'] ?? 1)) === 1,
            'notified_logout' => ((int) ($row['notified_logout'] ?? 0)) === 1,
            'last_checked_at' => (int) ($row['last_checked_at'] ?? 0),
        ];
    }

    public function hasAccount(int $userId, string $phone): bool
    {
        return $this->getAccount($userId, $phone) !== null;
    }

    public function addOrUpdateAccount(int $userId, string $phone, string $label = '', ?string $username = null): void
    {
        $phone = self::sanitizePhone($phone);
        $displayLabel = $label !== '' ? $label : $phone;
        $now = gmdate('c');
        $checkedAt = time();

        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO accounts (user_id, phone, label, username, authorized_at, status, monitor_enabled, notified_logout, last_checked_at)
             VALUES (:user_id, :phone, :label, :username, :authorized_at, 'active', 1, 0, :last_checked_at)
             ON DUPLICATE KEY UPDATE label = VALUES(label), username = VALUES(username),
             authorized_at = VALUES(authorized_at), status = 'active', notified_logout = 0,
             last_checked_at = VALUES(last_checked_at)"
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':phone' => $phone,
            ':label' => $displayLabel,
            ':username' => $username,
            ':authorized_at' => $now,
            ':last_checked_at' => $checkedAt,
        ]);
    }

    public function countAllAccounts(): int
    {
        $val = $this->db->pdo()->query('SELECT COUNT(*) FROM accounts')->fetchColumn();
        return (int) $val;
    }

    /**
     * Lists accounts due for periodic session verification (monitor_enabled = 1 and not yet marked notified_logout).
     *
     * @return array<int, array{user_id: int, phone: string, label: string, status: string, last_checked_at: int}>
     */
    public function listDueAccounts(int $intervalSeconds = 30, ?int $onlyUserId = null): array
    {
        $effectiveInterval = max(1, $intervalSeconds > 1 ? $intervalSeconds - 1 : $intervalSeconds);
        $cutoff = time() - $effectiveInterval;
        $sql = 'SELECT user_id, phone, label, status, last_checked_at
                FROM accounts
                WHERE monitor_enabled = 1 AND notified_logout = 0 AND last_checked_at <= :cutoff';
        $params = [':cutoff' => $cutoff];

        if ($onlyUserId !== null) {
            $sql .= ' AND user_id = :user_id';
            $params[':user_id'] = $onlyUserId;
        }
        $sql .= ' ORDER BY last_checked_at ASC, id ASC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        $due = [];
        foreach ($stmt->fetchAll() as $row) {
            $due[] = [
                'user_id' => (int) $row['user_id'],
                'phone' => (string) $row['phone'],
                'label' => (string) ($row['label'] ?: $row['phone']),
                'status' => (string) (($row['status'] ?? '') !== '' ? $row['status'] : 'active'),
                'last_checked_at' => (int) $row['last_checked_at'],
            ];
        }
        return $due;
    }

    /**
     * Atomically claims an account verification slot so concurrent 30s poll/monitor/worker runners
     * do not double-verify the same phone number inside the same interval.
     */
    public function claimAccountCheck(int $userId, string $phone, int $intervalSeconds = 30, ?int $now = null): bool
    {
        $phone = self::sanitizePhone($phone);
        $ts = $now ?? time();
        $effectiveInterval = max(1, $intervalSeconds > 1 ? $intervalSeconds - 1 : $intervalSeconds);
        $cutoff = $ts - $effectiveInterval;

        return $this->db->run(static function (\PDO $pdo) use ($ts, $userId, $phone, $cutoff): bool {
            $stmt = $pdo->prepare(
                'UPDATE accounts
                 SET last_checked_at = :now
                 WHERE user_id = :user_id AND phone = :phone AND last_checked_at <= :cutoff'
            );
            $stmt->execute([
                ':now' => $ts,
                ':user_id' => $userId,
                ':phone' => $phone,
                ':cutoff' => $cutoff,
            ]);

            return $stmt->rowCount() === 1;
        });
    }

    public function updateAccountSessionStatus(
        int $userId,
        string $phone,
        string $status,
        bool $notifiedLogout,
        int $checkedAt,
        ?string $label = null,
        ?string $username = null
    ): void {
        $phone = self::sanitizePhone($phone);
        $fields = [
            'status = :status',
            'notified_logout = :notified_logout',
            'last_checked_at = :last_checked_at',
        ];
        $params = [
            ':status' => $status,
            ':notified_logout' => $notifiedLogout ? 1 : 0,
            ':last_checked_at' => $checkedAt,
            ':user_id' => $userId,
            ':phone' => $phone,
        ];

        if ($label !== null && trim($label) !== '') {
            $fields[] = 'label = :label';
            $params[':label'] = $label;
        }
        if ($username !== null) {
            $fields[] = 'username = :username';
            $params[':username'] = $username !== '' ? $username : null;
        }

        $sql = 'UPDATE accounts SET ' . implode(', ', $fields) . ' WHERE user_id = :user_id AND phone = :phone';
        $this->db->run(static function (\PDO $pdo) use ($sql, $params): void {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        });
    }

    /**
     * Atomically marks an account as logged_out + notified_logout=1. Returns true only on the
     * transition from notified_logout=0 -> 1 so users never receive duplicate logout alerts.
     */
    public function claimLogoutNotification(int $userId, string $phone, int $checkedAt): bool
    {
        $phone = self::sanitizePhone($phone);
        return $this->db->run(static function (\PDO $pdo) use ($checkedAt, $userId, $phone): bool {
            $stmt = $pdo->prepare(
                "UPDATE accounts
                 SET status = 'logged_out', notified_logout = 1, last_checked_at = :last_checked_at
                 WHERE user_id = :user_id AND phone = :phone AND notified_logout = 0"
            );
            $stmt->execute([
                ':last_checked_at' => $checkedAt,
                ':user_id' => $userId,
                ':phone' => $phone,
            ]);

            if ($stmt->rowCount() === 1) {
                return true;
            }

            // Still ensure status and last_checked_at stay current if already notified earlier.
            $touch = $pdo->prepare(
                "UPDATE accounts
                 SET status = 'logged_out', last_checked_at = :last_checked_at
                 WHERE user_id = :user_id AND phone = :phone"
            );
            $touch->execute([
                ':last_checked_at' => $checkedAt,
                ':user_id' => $userId,
                ':phone' => $phone,
            ]);

            return false;
        });
    }

    public function isUserMonitorEnabled(int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT MAX(monitor_enabled) FROM accounts WHERE user_id = :user_id'
        );
        $stmt->execute([':user_id' => $userId]);
        $val = $stmt->fetchColumn();
        if ($val === null || $val === false) {
            return false;
        }
        return ((int) $val) === 1;
    }

    public function hasActiveMonitorTargets(int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM accounts WHERE user_id = :user_id AND monitor_enabled = 1 AND notified_logout = 0 LIMIT 1'
        );
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    public function toggleUserMonitor(int $userId): bool
    {
        $next = !$this->isUserMonitorEnabled($userId);
        $stmt = $this->db->pdo()->prepare(
            'UPDATE accounts SET monitor_enabled = :enabled WHERE user_id = :user_id'
        );
        $stmt->execute([
            ':enabled' => $next ? 1 : 0,
            ':user_id' => $userId,
        ]);
        return $next;
    }

    public function removeAccount(int $userId, string $phone): void
    {
        $phone = self::sanitizePhone($phone);
        $sessionPath = $this->sessionPath($userId, $phone);

        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM accounts WHERE user_id = :user_id AND phone = :phone'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':phone' => $phone,
        ]);

        $this->deleteStoredSessionByPath($sessionPath);
        $this->purgeLocalSessionPath($sessionPath);
    }

    public function parsePhoneFromSessionPath(string $sessionPath): ?string
    {
        $meta = $this->parseSessionMeta($sessionPath);
        return $meta !== null ? $meta['phone'] : null;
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

        $this->db->run(static function (\PDO $pdo) use ($sessionKey, $meta, $encrypted, $now): void {
            $stmt = $pdo->prepare(
                'INSERT INTO mtproto_sessions (session_key, user_id, phone, encrypted_payload, updated_at)
                 VALUES (:session_key, :user_id, :phone, :encrypted_payload, :updated_at)
                 ON DUPLICATE KEY UPDATE encrypted_payload = VALUES(encrypted_payload),
                 updated_at = VALUES(updated_at)'
            );
            $stmt->execute([
                ':session_key' => $sessionKey,
                ':user_id' => $meta['user_id'],
                ':phone' => $meta['phone'],
                ':encrypted_payload' => $encrypted,
                ':updated_at' => $now,
            ]);
        });
    }

    /**
     * Restores an encrypted session from `mtproto_sessions` to local runtime cache
     * when the local MadelineProto session folder/file does not exist yet.
     */
    public function restoreSessionByPath(string $sessionPath): void
    {
        $this->assertPathInsideSessions($sessionPath);
        if (
            file_exists($sessionPath)
            || file_exists($sessionPath . '.safe.php')
            || file_exists($sessionPath . '.lightState.php')
        ) {
            return;
        }

        $meta = $this->parseSessionMeta($sessionPath);
        if ($meta === null) {
            return;
        }

        $sessionKey = $this->sessionKey($meta['user_id'], $meta['phone']);
        $encrypted = $this->db->run(static function (\PDO $pdo) use ($sessionKey): mixed {
            $stmt = $pdo->prepare(
                'SELECT encrypted_payload FROM mtproto_sessions WHERE session_key = :session_key'
            );
            $stmt->execute([':session_key' => $sessionKey]);
            return $stmt->fetchColumn();
        });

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

    public function deleteStoredSessionByPath(string $sessionPath): void
    {
        $this->assertPathInsideSessions($sessionPath);
        $meta = $this->parseSessionMeta($sessionPath);
        if ($meta === null) {
            return;
        }

        $stmt = $this->db->pdo()->prepare('DELETE FROM mtproto_sessions WHERE session_key = :session_key');
        $stmt->execute([':session_key' => $this->sessionKey($meta['user_id'], $meta['phone'])]);
    }

    public function purgeLocalSessionPath(string $sessionPath): void
    {
        $this->assertPathInsideSessions($sessionPath);

        $siblings = glob($sessionPath . '.*');
        if (is_array($siblings)) {
            foreach ($siblings as $sibling) {
                if (is_string($sibling)) {
                    $this->removePathRecursively($sibling);
                }
            }
        }

        $this->removePathRecursively($sessionPath);
    }

    private function removePathRecursively(string $target): void
    {
        if (!file_exists($target) && !is_link($target)) {
            return;
        }
        if (is_file($target) || is_link($target)) {
            @unlink($target);
            return;
        }
        if (!is_dir($target)) {
            return;
        }

        $items = @scandir($target);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->removePathRecursively($target . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($target);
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

    private function shouldSkipSessionArtifact(string $name): bool
    {
        $lower = strtolower($name);
        return str_ends_with($lower, '.lock')
            || str_ends_with($lower, '.pid')
            || str_ends_with($lower, '.sock')
            || str_contains($lower, 'madelineproto.log');
    }

    private function packPath(string $sessionPath): ?string
    {
        $siblings = [];
        $basePrefix = basename($sessionPath) . '.';
        $globbed = glob($sessionPath . '.*');
        if (is_array($globbed)) {
            foreach ($globbed as $sibPath) {
                if (!is_string($sibPath) || !is_file($sibPath) || is_link($sibPath) || !is_readable($sibPath)) {
                    continue;
                }
                $sibBase = basename($sibPath);
                if (!str_starts_with($sibBase, $basePrefix) || $this->shouldSkipSessionArtifact($sibBase)) {
                    continue;
                }
                $suffix = substr($sibBase, strlen($basePrefix));
                $content = @file_get_contents($sibPath);
                if ($suffix !== '' && $content !== false) {
                    $siblings[$suffix] = base64_encode($content);
                }
            }
        }

        if (is_file($sessionPath)) {
            $raw = file_get_contents($sessionPath);
            if ($raw === false) {
                return null;
            }
            return json_encode([
                'kind' => 'file',
                'data' => base64_encode($raw),
                'siblings' => $siblings,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        if (!is_dir($sessionPath)) {
            if ($siblings === []) {
                return null;
            }
            return json_encode([
                'kind' => 'dir',
                'files' => [],
                'siblings' => $siblings,
            ], JSON_UNESCAPED_SLASHES) ?: null;
        }

        $files = [];
        $baseLen = strlen(rtrim($sessionPath, DIRECTORY_SEPARATOR)) + 1;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sessionPath, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile() || $fileInfo->isLink() || !$fileInfo->isReadable()) {
                continue;
            }
            $full = $fileInfo->getPathname();
            $rel = str_replace('\\', '/', substr($full, $baseLen));
            if ($this->shouldSkipSessionArtifact($rel)) {
                continue;
            }
            $content = @file_get_contents($full);
            if ($content !== false) {
                $files[$rel] = base64_encode($content);
            }
        }

        return json_encode([
            'kind' => 'dir',
            'files' => $files,
            'siblings' => $siblings,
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

        if (is_array($decoded['siblings'] ?? null)) {
            foreach ($decoded['siblings'] as $suffix => $b64) {
                if (!is_string($suffix) || !is_string($b64) || str_contains($suffix, '..') || str_contains($suffix, '/') || str_contains($suffix, '\\')) {
                    continue;
                }
                $rawSib = base64_decode($b64, true);
                if ($rawSib !== false) {
                    $sibDest = $sessionPath . '.' . $suffix;
                    file_put_contents($sibDest, $rawSib, LOCK_EX);
                    @chmod($sibDest, 0600);
                }
            }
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
