<?php

declare(strict_types=1);

namespace App\Storage;

use App\Config\Config;
use App\Database\Connection;
use App\Database\Crypto;

/**
 * SQL-backed repository (SQLite / MySQL / PostgreSQL via PDO prepared statements)
 * storing bot settings, Force Subscribe channels, users, encrypted conversation
 * sections/states, and background worker jobs.
 */
final class BotStateRepository
{
    public function __construct(
        private readonly Config $config,
        private readonly Connection $db,
        private readonly Crypto $crypto,
    ) {
    }

    /** @return array<string, mixed> */
    public function getSettings(): array
    {
        $pdo = $this->db->pdo();
        $rows = $pdo->query('SELECT key_name, value_text FROM settings')->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['key_name']] = (string) $row['value_text'];
        }

        $defaultLang = $map['default_language'] ?? $this->config->defaultLanguage;
        if (!in_array($defaultLang, Config::SUPPORTED_LANGUAGES, true)) {
            $defaultLang = $this->config->defaultLanguage;
        }

        return [
            'default_language' => $defaultLang,
            'maintenance_mode' => ($map['maintenance_mode'] ?? '0') === '1',
            'force_sub_channels' => $this->getForceSubChannels(),
        ];
    }

    public function getDefaultLanguage(): string
    {
        $val = $this->getSetting('default_language');
        if ($val !== null && in_array($val, Config::SUPPORTED_LANGUAGES, true)) {
            return $val;
        }
        return $this->config->defaultLanguage;
    }

    public function setDefaultLanguage(string $language): void
    {
        $this->setSetting('default_language', $language);
    }

    public function isMaintenanceMode(): bool
    {
        return $this->getSetting('maintenance_mode') === '1';
    }

    public function toggleMaintenanceMode(): bool
    {
        $next = !$this->isMaintenanceMode();
        $this->setSetting('maintenance_mode', $next ? '1' : '0');
        return $next;
    }

    /** @return array<int, array<string, mixed>> */
    public function getForceSubChannels(): array
    {
        $stmt = $this->db->pdo()->query(
            'SELECT channel_id, username, title, invite_link, created_at FROM force_sub_channels ORDER BY created_at ASC'
        );
        $channels = [];
        foreach ($stmt->fetchAll() as $row) {
            $channels[] = [
                'id' => (string) $row['channel_id'],
                'username' => $row['username'] !== null && $row['username'] !== '' ? (string) $row['username'] : null,
                'title' => (string) $row['title'],
                'invite_link' => $row['invite_link'] !== null && $row['invite_link'] !== '' ? (string) $row['invite_link'] : null,
            ];
        }
        return $channels;
    }

    /** @param array<string, mixed> $channel */
    public function addForceSubChannel(array $channel): bool
    {
        $pdo = $this->db->pdo();
        $channelId = (string) ($channel['id'] ?? '');
        if ($channelId === '') {
            return false;
        }

        $check = $pdo->prepare('SELECT 1 FROM force_sub_channels WHERE channel_id = :id');
        $check->execute([':id' => $channelId]);
        if ($check->fetchColumn() !== false) {
            return false;
        }

        $insert = $pdo->prepare(
            'INSERT INTO force_sub_channels (channel_id, username, title, invite_link, created_at)
             VALUES (:id, :username, :title, :invite_link, :created_at)'
        );
        $insert->execute([
            ':id' => $channelId,
            ':username' => $channel['username'] ?? null,
            ':title' => (string) ($channel['title'] ?? $channelId),
            ':invite_link' => $channel['invite_link'] ?? null,
            ':created_at' => gmdate('c'),
        ]);

        return true;
    }

    public function removeForceSubChannel(string $channelId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM force_sub_channels WHERE channel_id = :id');
        $stmt->execute([':id' => $channelId]);
        return $stmt->rowCount() > 0;
    }

    /** @return array<string, array<string, mixed>> */
    public function getAllUsers(): array
    {
        $stmt = $this->db->pdo()->query(
            'SELECT id, username, first_name, language, created_at, updated_at FROM users ORDER BY created_at ASC'
        );
        $users = [];
        foreach ($stmt->fetchAll() as $row) {
            $users[(string) $row['id']] = [
                'id' => (int) $row['id'],
                'username' => $row['username'] !== null ? (string) $row['username'] : null,
                'first_name' => (string) $row['first_name'],
                'language' => (string) $row['language'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }
        return $users;
    }

    /** @return array<string, mixed> */
    public function touchUser(int $userId, ?string $username = null, string $firstName = ''): array
    {
        $pdo = $this->db->pdo();
        $now = gmdate('c');

        $stmt = $pdo->prepare('SELECT id, username, first_name, language, created_at, updated_at FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $existing = $stmt->fetch();

        if ($existing === false) {
            $lang = $this->getDefaultLanguage();
            $ins = $pdo->prepare(
                'INSERT INTO users (id, username, first_name, language, created_at, updated_at)
                 VALUES (:id, :username, :first_name, :language, :created_at, :updated_at)'
            );
            $ins->execute([
                ':id' => $userId,
                ':username' => $username,
                ':first_name' => $firstName,
                ':language' => $lang,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            return [
                'id' => $userId,
                'username' => $username,
                'first_name' => $firstName,
                'language' => $lang,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $nextUsername = $username ?? ($existing['username'] !== null ? (string) $existing['username'] : null);
        $nextFirstName = $firstName !== '' ? $firstName : (string) ($existing['first_name'] ?? '');
        $lang = (string) ($existing['language'] ?? $this->getDefaultLanguage());
        if (!in_array($lang, Config::SUPPORTED_LANGUAGES, true)) {
            $lang = $this->getDefaultLanguage();
        }

        $upd = $pdo->prepare(
            'UPDATE users SET username = :username, first_name = :first_name, language = :language, updated_at = :updated_at
             WHERE id = :id'
        );
        $upd->execute([
            ':id' => $userId,
            ':username' => $nextUsername,
            ':first_name' => $nextFirstName,
            ':language' => $lang,
            ':updated_at' => $now,
        ]);

        return [
            'id' => $userId,
            'username' => $nextUsername,
            'first_name' => $nextFirstName,
            'language' => $lang,
            'created_at' => (string) $existing['created_at'],
            'updated_at' => $now,
        ];
    }

    public function getUserLanguage(int $userId): string
    {
        $stmt = $this->db->pdo()->prepare('SELECT language FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $lang = $stmt->fetchColumn();
        if (is_string($lang) && in_array($lang, Config::SUPPORTED_LANGUAGES, true)) {
            return $lang;
        }
        return $this->getDefaultLanguage();
    }

    public function setUserLanguage(int $userId, string $language): void
    {
        $pdo = $this->db->pdo();
        $now = gmdate('c');

        $stmt = $pdo->prepare('UPDATE users SET language = :language, updated_at = :updated_at WHERE id = :id');
        $stmt->execute([
            ':id' => $userId,
            ':language' => $language,
            ':updated_at' => $now,
        ]);

        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT 1 FROM users WHERE id = :id');
            $check->execute([':id' => $userId]);
            if ($check->fetchColumn() === false) {
                $ins = $pdo->prepare(
                    'INSERT INTO users (id, username, first_name, language, created_at, updated_at)
                     VALUES (:id, NULL, :first_name, :language, :created_at, :updated_at)'
                );
                $ins->execute([
                    ':id' => $userId,
                    ':first_name' => '',
                    ':language' => $language,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function getUserState(int $userId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT flow, step, data_json, updated_at FROM user_states WHERE user_id = :id');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $raw = (string) $row['data_json'];
        $decodedJson = str_starts_with($raw, 'v1:') ? $this->crypto->decrypt($raw) : $raw;
        $data = json_decode($decodedJson, true);

        return [
            'flow' => (string) $row['flow'],
            'step' => (string) $row['step'],
            'data' => is_array($data) ? $data : [],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function setUserState(int $userId, string $flow, string $step, array $data = []): void
    {
        $pdo = $this->db->pdo();
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $encryptedData = $this->crypto->encrypt($json);
        $now = time();

        $sql = match ($this->db->driver()) {
            'mysql' => 'INSERT INTO user_states (user_id, flow, step, data_json, updated_at)
                        VALUES (:user_id, :flow, :step, :data_json, :updated_at)
                        ON DUPLICATE KEY UPDATE flow = VALUES(flow), step = VALUES(step),
                        data_json = VALUES(data_json), updated_at = VALUES(updated_at)',
            default => 'INSERT INTO user_states (user_id, flow, step, data_json, updated_at)
                        VALUES (:user_id, :flow, :step, :data_json, :updated_at)
                        ON CONFLICT(user_id) DO UPDATE SET flow = excluded.flow, step = excluded.step,
                        data_json = excluded.data_json, updated_at = excluded.updated_at',
        };

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':flow' => $flow,
            ':step' => $step,
            ':data_json' => $encryptedData,
            ':updated_at' => $now,
        ]);
    }

    public function clearUserState(int $userId): void
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM user_states WHERE user_id = :id');
        $stmt->execute([':id' => $userId]);
    }

    /** @param array<string, mixed> $payload */
    public function createJob(array $payload): string
    {
        $jobId = bin2hex(random_bytes(8));
        $payload['id'] = $jobId;
        $now = gmdate('c');
        $payload['created_at'] = $now;

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $encrypted = $this->crypto->encrypt($json);

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO jobs (id, type, payload_json, status, created_at)
             VALUES (:id, :type, :payload_json, :status, :created_at)'
        );
        $stmt->execute([
            ':id' => $jobId,
            ':type' => (string) ($payload['type'] ?? 'unknown'),
            ':payload_json' => $encrypted,
            ':status' => 'pending',
            ':created_at' => $now,
        ]);

        return $jobId;
    }

    /** @return array<string, mixed>|null */
    public function getJob(string $jobId): ?array
    {
        $safe = preg_replace('/[^a-f0-9]/', '', $jobId);
        if ($safe === '' || $safe !== $jobId) {
            return null;
        }

        $stmt = $this->db->pdo()->prepare('SELECT payload_json FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $safe]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $json = str_starts_with($raw, 'v1:') ? $this->crypto->decrypt($raw) : $raw;
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function deleteJob(string $jobId): void
    {
        $safe = preg_replace('/[^a-f0-9]/', '', $jobId);
        if ($safe === '') {
            return;
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $safe]);
    }

    private function getSetting(string $key): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT value_text FROM settings WHERE key_name = :key');
        $stmt->execute([':key' => $key]);
        $val = $stmt->fetchColumn();
        return is_string($val) ? $val : null;
    }

    private function setSetting(string $key, string $value): void
    {
        $sql = match ($this->db->driver()) {
            'mysql' => 'INSERT INTO settings (key_name, value_text, updated_at)
                        VALUES (:key_name, :value_text, :updated_at)
                        ON DUPLICATE KEY UPDATE value_text = VALUES(value_text), updated_at = VALUES(updated_at)',
            default => 'INSERT INTO settings (key_name, value_text, updated_at)
                        VALUES (:key_name, :value_text, :updated_at)
                        ON CONFLICT(key_name) DO UPDATE SET value_text = excluded.value_text, updated_at = excluded.updated_at',
        };

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            ':key_name' => $key,
            ':value_text' => $value,
            ':updated_at' => gmdate('c'),
        ]);
    }
}
