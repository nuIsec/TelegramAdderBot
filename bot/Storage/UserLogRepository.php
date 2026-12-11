<?php

declare(strict_types=1);

namespace App\Storage;

use App\Database\Connection;
use App\Database\Crypto;
use Throwable;

/**
 * Strictly user-isolated MySQL log repository.
 * Every write and read binds and enforces the authenticated Telegram user_id
 * with AES-256-GCM encrypted log messages and automatic per-user retention pruning.
 */
final class UserLogRepository
{
    private const MAX_LOGS_PER_USER = 200;
    private const ALLOWED_LEVELS = ['info', 'success', 'warn', 'error'];

    public function __construct(
        private readonly Connection $db,
        private readonly Crypto $crypto,
    ) {
    }

    public function record(
        int $userId,
        string $level,
        string $eventType,
        string $message,
        ?string $jobId = null,
        ?string $target = null,
        ?string $phone = null
    ): void {
        if ($userId <= 0) {
            return;
        }

        $safeLevel = in_array(strtolower($level), self::ALLOWED_LEVELS, true)
            ? strtolower($level)
            : 'info';
        $safeEvent = mb_substr(preg_replace('/[^a-zA-Z0-9_.:-]/', '_', trim($eventType)) ?: 'event', 0, 48, 'UTF-8');
        $safeJobId = $jobId !== null && $jobId !== ''
            ? mb_substr(preg_replace('/[^a-f0-9]/', '', $jobId) ?? '', 0, 64, 'UTF-8')
            : null;
        if ($safeJobId === '') {
            $safeJobId = null;
        }
        $safeTarget = $target !== null && trim($target) !== ''
            ? mb_substr(trim($target), 0, 250, 'UTF-8')
            : null;
        $safePhone = $phone !== null && trim($phone) !== ''
            ? mb_substr(trim($phone), 0, 32, 'UTF-8')
            : null;

        $cleanMessage = mb_substr(trim($message), 0, 600, 'UTF-8');
        if ($cleanMessage === '') {
            $cleanMessage = $safeEvent;
        }

        try {
            $encryptedMessage = $this->crypto->encrypt($cleanMessage);
            $now = time();

            $this->db->run(static function (\PDO $pdo) use (
                $userId,
                $safeJobId,
                $safeLevel,
                $safeEvent,
                $safeTarget,
                $safePhone,
                $encryptedMessage,
                $now
            ): void {
                $stmt = $pdo->prepare(
                    'INSERT INTO user_logs (user_id, job_id, level, event_type, target, phone, message_enc, created_at)
                     VALUES (:user_id, :job_id, :level, :event_type, :target, :phone, :message_enc, :created_at)'
                );
                $stmt->execute([
                    ':user_id' => $userId,
                    ':job_id' => $safeJobId,
                    ':level' => $safeLevel,
                    ':event_type' => $safeEvent,
                    ':target' => $safeTarget,
                    ':phone' => $safePhone,
                    ':message_enc' => $encryptedMessage,
                    ':created_at' => $now,
                ]);

                // Retain at most MAX_LOGS_PER_USER rows strictly scoped to this user_id
                $cutoffStmt = $pdo->prepare(
                    'SELECT id FROM user_logs WHERE user_id = :user_id ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET '
                    . self::MAX_LOGS_PER_USER
                );
                $cutoffStmt->execute([':user_id' => $userId]);
                $cutoffId = $cutoffStmt->fetchColumn();
                if ($cutoffId !== false && (int) $cutoffId > 0) {
                    $delStmt = $pdo->prepare(
                        'DELETE FROM user_logs WHERE user_id = :user_id AND id <= :cutoff_id'
                    );
                    $delStmt->execute([
                        ':user_id' => $userId,
                        ':cutoff_id' => (int) $cutoffId,
                    ]);
                }
            });
        } catch (Throwable $e) {
            error_log('[TelegramAdderBot:user_log_write] uid=' . $userId . ' err=' . $e->getMessage());
        }
    }

    public function countForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return $this->db->run(static function (\PDO $pdo) use ($userId): int {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_logs WHERE user_id = :user_id');
            $stmt->execute([':user_id' => $userId]);
            return max(0, (int) $stmt->fetchColumn());
        });
    }

    /**
     * Returns logs strictly belonging to $userId ordered newest-first.
     *
     * @return array<int, array{
     *   id: int,
     *   user_id: int,
     *   job_id: ?string,
     *   level: string,
     *   event_type: string,
     *   target: ?string,
     *   phone: ?string,
     *   message: string,
     *   created_at: int
     * }>
     */
    public function listForUser(int $userId, int $limit = 10, int $offset = 0): array
    {
        if ($userId <= 0) {
            return [];
        }

        $safeLimit = max(1, min(50, $limit));
        $safeOffset = max(0, $offset);

        $rows = $this->db->run(static function (\PDO $pdo) use ($userId, $safeLimit, $safeOffset): array {
            $stmt = $pdo->prepare(
                'SELECT id, user_id, job_id, level, event_type, target, phone, message_enc, created_at
                 FROM user_logs
                 WHERE user_id = :user_id
                 ORDER BY created_at DESC, id DESC
                 LIMIT :limit OFFSET :offset'
            );
            $stmt->bindValue(':user_id', $userId, \PDO::PARAM_INT);
            $stmt->bindValue(':limit', $safeLimit, \PDO::PARAM_INT);
            $stmt->bindValue(':offset', $safeOffset, \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        });

        $logs = [];
        foreach ($rows as $row) {
            // Double defense-in-depth user_id ownership assertion
            if ((int) ($row['user_id'] ?? 0) !== $userId) {
                continue;
            }

            $rawMsg = (string) ($row['message_enc'] ?? '');
            $message = $rawMsg;
            if (str_starts_with($rawMsg, 'v1:')) {
                try {
                    $message = $this->crypto->decrypt($rawMsg);
                } catch (Throwable $e) {
                    $message = (string) ($row['event_type'] ?? 'log');
                }
            }

            $logs[] = [
                'id' => (int) $row['id'],
                'user_id' => $userId,
                'job_id' => $row['job_id'] !== null && $row['job_id'] !== '' ? (string) $row['job_id'] : null,
                'level' => (string) ($row['level'] ?? 'info'),
                'event_type' => (string) ($row['event_type'] ?? 'event'),
                'target' => $row['target'] !== null && $row['target'] !== '' ? (string) $row['target'] : null,
                'phone' => $row['phone'] !== null && $row['phone'] !== '' ? (string) $row['phone'] : null,
                'message' => $message,
                'created_at' => (int) ($row['created_at'] ?? 0),
            ];
        }

        return $logs;
    }

    public function clearForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        return $this->db->run(static function (\PDO $pdo) use ($userId): int {
            $stmt = $pdo->prepare('DELETE FROM user_logs WHERE user_id = :user_id');
            $stmt->execute([':user_id' => $userId]);
            return $stmt->rowCount();
        });
    }
}
