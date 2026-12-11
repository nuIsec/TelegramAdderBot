<?php

declare(strict_types=1);

namespace App\Storage;

use App\Config\Config;
use App\Database\Connection;
use App\Database\Crypto;
use App\Telegram\BotApiClient;

/**
 * MySQL PDO-backed repository using prepared statements to store bot settings,
 * Force Subscribe channels, users, encrypted conversation sections/states,
 * and background worker jobs.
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
        $rows = $pdo->query(
            "SELECT key_name, value_text FROM settings WHERE key_name IN ('default_language', 'maintenance_mode')"
        )->fetchAll();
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
        $this->clearForceSubVerifiedCaches();

        return true;
    }

    public function removeForceSubChannel(string $channelId): bool
    {
        $stmt = $this->db->pdo()->prepare('DELETE FROM force_sub_channels WHERE channel_id = :id');
        $stmt->execute([':id' => $channelId]);
        $removed = $stmt->rowCount() > 0;
        if ($removed) {
            $this->clearForceSubVerifiedCaches();
        }
        return $removed;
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

        $existingUsername = $existing['username'] !== null ? (string) $existing['username'] : null;
        $existingFirstName = (string) ($existing['first_name'] ?? '');
        $existingLang = (string) ($existing['language'] ?? '');

        if (
            $nextUsername === $existingUsername
            && $nextFirstName === $existingFirstName
            && $lang === $existingLang
        ) {
            return [
                'id' => $userId,
                'username' => $nextUsername,
                'first_name' => $nextFirstName,
                'language' => $lang,
                'created_at' => (string) $existing['created_at'],
                'updated_at' => (string) $existing['updated_at'],
            ];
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

        $stmt = $pdo->prepare(
            'INSERT INTO user_states (user_id, flow, step, data_json, updated_at)
             VALUES (:user_id, :flow, :step, :data_json, :updated_at)
             ON DUPLICATE KEY UPDATE flow = VALUES(flow), step = VALUES(step),
             data_json = VALUES(data_json), updated_at = VALUES(updated_at)'
        );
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

    /**
     * Stores the user's latest extracted members (with access_hash, group, group_id) compressed & AES-256-GCM encrypted
     * in MySQL so extraction connects directly to the Add Members workflow without keeping CSV files on disk.
     *
     * @param array<int, array<string, mixed>> $members
     */
    public function saveExtractedList(int $userId, string $sourceTarget, array $members): void
    {
        $compact = [];
        foreach ($members as $member) {
            if (!is_array($member)) {
                continue;
            }
            $uid = $member['user_id'] ?? null;
            if ($uid === null || $uid === '') {
                continue;
            }
            $compact[] = [
                'user_id' => (int) $uid,
                'access_hash' => (string) ($member['access_hash'] ?? ''),
                'username' => (string) ($member['username'] ?? ''),
                'first_name' => (string) ($member['first_name'] ?? ''),
                'group' => (string) ($member['group'] ?? $sourceTarget),
                'group_id' => (string) ($member['group_id'] ?? ''),
                'status' => (string) ($member['status'] ?? ''),
                'is_bot' => !empty($member['is_bot']),
            ];
        }

        $json = json_encode($compact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $compressed = gzcompress($json, 6);
        $payloadToEncrypt = $compressed !== false ? $compressed : $json;
        $encrypted = $this->crypto->encrypt($payloadToEncrypt);
        $now = gmdate('c');

        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO extracted_lists (user_id, source_target, members_count, payload_json, updated_at)
             VALUES (:user_id, :source_target, :members_count, :payload_json, :updated_at)
             ON DUPLICATE KEY UPDATE source_target = VALUES(source_target),
             members_count = VALUES(members_count),
             payload_json = VALUES(payload_json),
             updated_at = VALUES(updated_at)'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':source_target' => mb_substr($sourceTarget, 0, 250, 'UTF-8'),
            ':members_count' => count($compact),
            ':payload_json' => $encrypted,
            ':updated_at' => $now,
        ]);
    }

    /** @return array{source_target: string, count: int, updated_at: string}|null */
    public function getExtractedListSummary(int $userId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT source_target, members_count, updated_at FROM extracted_lists WHERE user_id = :user_id'
        );
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $count = (int) $row['members_count'];
        if ($count <= 0) {
            return null;
        }
        return [
            'source_target' => (string) $row['source_target'],
            'count' => $count,
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @return array<int, array{user_id: int, access_hash: string, username: string, first_name: string, group: string, group_id: string, status: string, is_bot: bool}>
     */
    public function getExtractedListMembers(int $userId, bool $excludeBots = true): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT payload_json FROM extracted_lists WHERE user_id = :user_id');
        $stmt->execute([':user_id' => $userId]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decrypted = str_starts_with($raw, 'v1:') ? $this->crypto->decrypt($raw) : $raw;
        $uncompressed = @gzuncompress($decrypted);
        $json = is_string($uncompressed) ? $uncompressed : $decrypted;
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $item) {
            if (!is_array($item) || !isset($item['user_id'])) {
                continue;
            }
            $isBot = !empty($item['is_bot']);
            if ($excludeBots && $isBot) {
                continue;
            }
            $result[] = [
                'user_id' => (int) $item['user_id'],
                'access_hash' => (string) ($item['access_hash'] ?? ''),
                'username' => (string) ($item['username'] ?? ''),
                'first_name' => (string) ($item['first_name'] ?? ''),
                'group' => (string) ($item['group'] ?? ''),
                'group_id' => (string) ($item['group_id'] ?? ''),
                'status' => (string) ($item['status'] ?? ''),
                'is_bot' => $isBot,
            ];
        }

        return $result;
    }

    public function isMonitorWorkerAlive(int $userId, int $staleSeconds = 90): bool
    {
        $raw = $this->getSetting('session_monitor_worker_' . $userId);
        if ($raw === null || $raw === '') {
            return false;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return false;
        }
        $heartbeat = (int) ($decoded['heartbeat'] ?? 0);
        return $heartbeat > 0 && (time() - $heartbeat) < $staleSeconds;
    }

    public function refreshMonitorWorkerHeartbeat(int $userId, string $jobId): void
    {
        $payload = json_encode([
            'job_id' => $jobId,
            'heartbeat' => time(),
        ], JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->setSetting('session_monitor_worker_' . $userId, $payload);
    }

    public function clearMonitorWorkerHeartbeat(int $userId, string $jobId): void
    {
        $key = 'session_monitor_worker_' . $userId;
        $raw = $this->getSetting($key);
        if ($raw === null || $raw === '') {
            return;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && (string) ($decoded['job_id'] ?? '') !== $jobId) {
            return;
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM settings WHERE key_name = :key');
        $stmt->execute([':key' => $key]);
    }

    public function initJobControl(
        string $jobId,
        int $userId,
        int $chatId,
        int $messageId,
        int $total,
        string $lang,
        int $delay = 0,
        int $chunkSize = 30
    ): void {
        $safe = preg_replace('/[^a-f0-9]/', '', $jobId);
        if ($safe === '') {
            return;
        }
        $safeChunkSize = max(1, $chunkSize);
        $totalChunks = $total > 0 ? (int) ceil($total / $safeChunkSize) : 0;
        $payload = json_encode([
            'user_id' => $userId,
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'processed' => 0,
            'added' => 0,
            'already_in' => 0,
            'privacy_restricted' => 0,
            'failed' => 0,
            'total' => $total,
            'flood' => 0,
            'errors' => 0,
            'chunk_index' => $totalChunks > 0 ? 1 : 0,
            'total_chunks' => $totalChunks,
            'chunk_size' => $safeChunkSize,
            'active_phone' => '',
            'countdown' => 0,
            'delay' => max(0, $delay),
            'resume_nonce' => 0,
            'lang' => $lang,
            'state' => 'running',
            'updated_at' => time(),
        ], JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->setSetting('job_ctrl_' . $safe, $payload);
    }

    public function updateJobControlMessage(string $jobId, int $messageId): void
    {
        $ctrl = $this->getJobControl($jobId);
        if ($ctrl === null) {
            return;
        }
        $ctrl['message_id'] = $messageId;
        $ctrl['updated_at'] = time();
        $this->setSetting('job_ctrl_' . $jobId, json_encode($ctrl, JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    public function updateJobControlProgress(
        string $jobId,
        int $added,
        int $total,
        int $flood = 0,
        int $errors = 0,
        ?int $processed = null,
        ?int $countdown = null,
        ?int $delay = null,
        ?int $chunkIndex = null,
        ?int $totalChunks = null,
        ?int $chunkSize = null,
        ?int $alreadyIn = null,
        ?int $privacyRestricted = null,
        ?int $failed = null,
        ?string $activePhone = null
    ): void {
        $ctrl = $this->getJobControl($jobId);
        if ($ctrl === null) {
            return;
        }
        $ctrl['added'] = $added;
        $ctrl['total'] = $total;
        $ctrl['flood'] = $flood;
        $ctrl['errors'] = $errors;
        if ($processed !== null) {
            $ctrl['processed'] = max(0, $processed);
        }
        if ($countdown !== null) {
            $ctrl['countdown'] = max(0, $countdown);
        }
        if ($delay !== null) {
            $ctrl['delay'] = max(0, $delay);
        }
        if ($chunkIndex !== null) {
            $ctrl['chunk_index'] = max(0, $chunkIndex);
        }
        if ($totalChunks !== null) {
            $ctrl['total_chunks'] = max(0, $totalChunks);
        }
        if ($chunkSize !== null) {
            $ctrl['chunk_size'] = max(1, $chunkSize);
        }
        if ($alreadyIn !== null) {
            $ctrl['already_in'] = max(0, $alreadyIn);
        }
        if ($privacyRestricted !== null) {
            $ctrl['privacy_restricted'] = max(0, $privacyRestricted);
        }
        if ($failed !== null) {
            $ctrl['failed'] = max(0, $failed);
        }
        if ($activePhone !== null) {
            $ctrl['active_phone'] = $activePhone;
        }
        $ctrl['updated_at'] = time();
        $this->setSetting('job_ctrl_' . $jobId, json_encode($ctrl, JSON_UNESCAPED_SLASHES) ?: '{}');
    }

    /** @return array<string, mixed>|null */
    public function setJobControlState(string $jobId, int $userId, string $state): ?array
    {
        $ctrl = $this->getJobControl($jobId);
        if ($ctrl === null || (int) ($ctrl['user_id'] ?? 0) !== $userId) {
            return null;
        }
        if (!in_array($state, ['running', 'paused', 'stopped'], true)) {
            return null;
        }
        $prevState = (string) ($ctrl['state'] ?? 'running');
        $ctrl['state'] = $state;
        if ($state === 'running' && $prevState === 'paused') {
            $ctrl['resume_nonce'] = ((int) ($ctrl['resume_nonce'] ?? 0)) + 1;
        }
        $ctrl['updated_at'] = time();
        $this->setSetting('job_ctrl_' . $jobId, json_encode($ctrl, JSON_UNESCAPED_SLASHES) ?: '{}');
        return $ctrl;
    }

    /** @return array<string, mixed>|null */
    public function getJobControl(string $jobId): ?array
    {
        $safe = preg_replace('/[^a-f0-9]/', '', $jobId);
        if ($safe === '' || $safe !== $jobId) {
            return null;
        }
        $raw = $this->getSetting('job_ctrl_' . $safe);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function clearJobControl(string $jobId): void
    {
        $safe = preg_replace('/[^a-f0-9]/', '', $jobId);
        if ($safe === '') {
            return;
        }
        $this->db->run(static function (\PDO $pdo) use ($safe): void {
            $stmt = $pdo->prepare('DELETE FROM settings WHERE key_name = :key');
            $stmt->execute([':key' => 'job_ctrl_' . $safe]);
        });
    }

    public function addTrackedBotMessage(int|string $chatId, int $messageId): void
    {
        if ($messageId <= 0) {
            return;
        }
        $ids = $this->getTrackedBotMessages($chatId);
        if (!in_array($messageId, $ids, true)) {
            $ids[] = $messageId;
        }
        if (count($ids) > 10) {
            $ids = array_slice($ids, -10);
        }
        $this->setSetting('active_bot_msgs_' . $chatId, json_encode($ids) ?: '[]');
    }

    public function deleteTrackedBotMessages(BotApiClient $api, int|string $chatId, ?int $keepMessageId = null): void
    {
        $ids = $this->getTrackedBotMessages($chatId);
        foreach ($ids as $id) {
            if ($keepMessageId !== null && $id === $keepMessageId) {
                continue;
            }
            $api->deleteMessage($chatId, $id);
        }

        if ($keepMessageId !== null && $keepMessageId > 0) {
            $this->setSetting('active_bot_msgs_' . $chatId, json_encode([$keepMessageId]) ?: '[]');
            return;
        }

        $stmt = $this->db->pdo()->prepare('DELETE FROM settings WHERE key_name = :key');
        $stmt->execute([':key' => 'active_bot_msgs_' . $chatId]);
    }

    /** @return int[] */
    private function getTrackedBotMessages(int|string $chatId): array
    {
        $raw = $this->getSetting('active_bot_msgs_' . $chatId);
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            $id = (int) $item;
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return array_values(array_unique($out));
    }

    public function isForceSubVerifiedCached(int $userId, string $channelsHash): bool
    {
        $raw = $this->getSetting('fs_ok_' . $userId);
        if ($raw === null || $raw === '') {
            return false;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return false;
        }
        return ($decoded['hash'] ?? '') === $channelsHash && ((int) ($decoded['expires_at'] ?? 0)) > time();
    }

    public function setForceSubVerifiedCache(int $userId, string $channelsHash, int $ttlSeconds = 45): void
    {
        $payload = json_encode([
            'hash' => $channelsHash,
            'expires_at' => time() + $ttlSeconds,
        ], JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->setSetting('fs_ok_' . $userId, $payload);
    }

    public function clearForceSubVerifiedCaches(): void
    {
        $this->db->pdo()->exec("DELETE FROM settings WHERE key_name LIKE 'fs_ok_%'");
    }

    private function getSetting(string $key): ?string
    {
        return $this->db->run(static function (\PDO $pdo) use ($key): ?string {
            $stmt = $pdo->prepare('SELECT value_text FROM settings WHERE key_name = :key');
            $stmt->execute([':key' => $key]);
            $val = $stmt->fetchColumn();
            return is_string($val) ? $val : null;
        });
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->run(static function (\PDO $pdo) use ($key, $value): void {
            $stmt = $pdo->prepare(
                'INSERT INTO settings (key_name, value_text, updated_at)
                 VALUES (:key_name, :value_text, :updated_at)
                 ON DUPLICATE KEY UPDATE value_text = VALUES(value_text), updated_at = VALUES(updated_at)'
            );
            $stmt->execute([
                ':key_name' => $key,
                ':value_text' => $value,
                ':updated_at' => gmdate('c'),
            ]);
        });
    }
}
