<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Localization\Translator;
use App\Mtproto\MtprotoClientInterface;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Executes long-running MTProto extraction, member-addition, and 30-second
 * session verification jobs either via detached CLI worker (`worker.php`)
 * during webhook requests, or inline when exec() is disabled.
 */
final class BackgroundJobService
{
    private bool $webhookResponseFlushed = false;

    public function __construct(
        private readonly Config $config,
        private readonly BotStateRepository $state,
        private readonly BotApiClient $api,
        private readonly Translator $translator,
        private readonly MtprotoClientInterface $mtproto,
        private readonly CsvExportService $csvExport,
        private readonly ?AccountRepository $accounts = null,
        private readonly ?SessionMonitorService $monitor = null,
    ) {
    }

    public function isWebhookResponseFlushed(): bool
    {
        return $this->webhookResponseFlushed;
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(array $payload): void
    {
        $jobId = $this->state->createJob($payload);

        if (PHP_SAPI !== 'cli' && $this->canSpawnCliWorker()) {
            $this->spawnCliWorker($jobId);
            return;
        }

        if (PHP_SAPI !== 'cli') {
            $this->flushWebhookHttpResponse();
        }

        $this->runJob($jobId);
    }

    /**
     * Ensures a detached 30-second session verification loop is running for a user's
     * monitored accounts when running under webhook + CLI exec().
     */
    public function ensureSessionMonitorRunning(int $userId, int $chatId, string $lang): bool
    {
        if (PHP_SAPI === 'cli' || !$this->canSpawnCliWorker()) {
            return false;
        }
        if ($this->accounts === null || $this->monitor === null) {
            return false;
        }
        if (!$this->accounts->hasActiveMonitorTargets($userId)) {
            return false;
        }
        if ($this->state->isMonitorWorkerAlive($userId, 90)) {
            return true;
        }

        $jobId = $this->state->createJob([
            'type' => 'session_monitor',
            'user_id' => $userId,
            'chat_id' => $chatId,
            'lang' => $lang,
        ]);
        $this->state->refreshMonitorWorkerHeartbeat($userId, $jobId);
        $this->spawnCliWorker($jobId);
        return true;
    }

    public function runJob(string $jobId): void
    {
        @ignore_user_abort(true);
        @set_time_limit(0);

        $job = $this->state->getJob($jobId);
        if ($job === null) {
            return;
        }

        try {
            $type = (string) ($job['type'] ?? '');
            if ($type === 'extract') {
                $this->executeExtract($job);
            } elseif ($type === 'add_members') {
                $this->executeAddMembers($job);
            } elseif ($type === 'session_monitor') {
                $this->executeSessionMonitor($jobId, $job);
            }
        } finally {
            $this->state->deleteJob($jobId);
        }
    }

    /** @param array<string, mixed> $job */
    private function executeSessionMonitor(string $jobId, array $job): void
    {
        if ($this->accounts === null || $this->monitor === null) {
            return;
        }

        $userId = (int) ($job['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        $maxCycles = 720; // 6 hours at 30s intervals, then cleanly hand off to a fresh worker
        try {
            for ($cycle = 0; $cycle < $maxCycles; $cycle++) {
                if (!$this->accounts->hasActiveMonitorTargets($userId)) {
                    break;
                }

                $this->state->refreshMonitorWorkerHeartbeat($userId, $jobId);

                try {
                    $this->monitor->tickDueChecks(SessionMonitorService::CHECK_INTERVAL_SECONDS, $userId);
                } catch (Throwable $e) {
                    error_log('[TelegramAdderBot:session_monitor_tick] ' . get_class($e) . ': ' . $e->getMessage());
                }

                if (!$this->accounts->hasActiveMonitorTargets($userId)) {
                    break;
                }

                sleep(SessionMonitorService::CHECK_INTERVAL_SECONDS);
            }

            if ($this->accounts->hasActiveMonitorTargets($userId) && $this->canSpawnCliWorker()) {
                $this->state->clearMonitorWorkerHeartbeat($userId, $jobId);
                $nextJobId = $this->state->createJob([
                    'type' => 'session_monitor',
                    'user_id' => $userId,
                    'chat_id' => (int) ($job['chat_id'] ?? $userId),
                    'lang' => (string) ($job['lang'] ?? 'en'),
                ]);
                $this->state->refreshMonitorWorkerHeartbeat($userId, $nextJobId);
                $this->spawnCliWorker($nextJobId);
                return;
            }
        } finally {
            $this->state->clearMonitorWorkerHeartbeat($userId, $jobId);
        }
    }

    /** @param array<string, mixed> $job */
    private function executeExtract(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) $job['session_path'];
        $target = (string) $job['target'];

        $sent = $this->api->sendMessage($chatId, InlineKeyboard::progressBar(0));
        $messageId = (int) ($sent['result']['message_id'] ?? 0);
        $lastPercent = 0;

        try {
            $members = $this->mtproto->extractMembers(
                $sessionPath,
                $target,
                function (int $percent) use ($chatId, $messageId, &$lastPercent): void {
                    $bucket = (int) (floor($percent / 10) * 10);
                    if ($bucket > $lastPercent && $messageId > 0) {
                        $lastPercent = $bucket;
                        $this->safeEditMessageText($chatId, $messageId, InlineKeyboard::progressBar($bucket));
                    }
                }
            );

            $count = count($members);
            if ($count > 0) {
                $this->state->saveExtractedList($userId, $target, $members);
            }

            $doneText = $this->translator->get('extract_done', $lang, ['count' => $count]);
            if ($messageId > 0) {
                $this->safeEditMessageText(
                    $chatId,
                    $messageId,
                    InlineKeyboard::progressBar(100) . "\n\n" . $doneText
                );
            } else {
                $this->api->sendMessage($chatId, $doneText);
            }

            $caption = $this->translator->get('extract_csv_caption', $lang, ['count' => $count]);
            $this->csvExport->sendAndDestroyIdsCsv($chatId, $members, $caption);

            if ($count > 0) {
                $addableCount = count(array_filter(
                    $members,
                    static fn(array $m): bool => empty($m['is_bot'])
                ));
                $hintCount = $addableCount > 0 ? $addableCount : $count;
                $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('extract_next_hint', $lang, ['count' => $hintCount]),
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_add_extracted', $lang, ['count' => $hintCount]), 'menu:add_extracted')],
                        [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                    ])
                );
            } else {
                $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('welcome', $lang),
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                    ])
                );
            }
        } catch (Throwable $e) {
            $errText = $this->translator->get('extract_failed', $lang, [
                'error' => ErrorSanitizer::forUser($e, 'extract'),
            ]);
            if ($messageId > 0) {
                $this->safeEditMessageText($chatId, $messageId, $errText);
            } else {
                $this->api->sendMessage($chatId, $errText);
            }
        }
    }

    /** @param array<string, mixed> $job */
    private function executeAddMembers(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) $job['session_path'];
        $target = (string) $job['target'];
        $delay = max(0, (int) ($job['delay'] ?? 5));
        $memberRefs = is_array($job['members'] ?? null) ? $job['members'] : [];
        $sourceTarget = trim((string) ($job['source_target'] ?? ''));

        $initialText = $this->translator->get('add_members_running', $lang, [
            'target' => $target,
            'bar' => str_repeat('░', 10),
            'percent' => 0,
        ]);
        $messageId = (int) ($job['progress_message_id'] ?? 0);
        if ($messageId > 0) {
            $this->safeEditMessageText($chatId, $messageId, $initialText);
        } else {
            $sent = $this->api->sendMessage($chatId, $initialText);
            $messageId = (int) ($sent['result']['message_id'] ?? 0);
        }
        $lastBucket = 0;

        try {
            // If a source group/channel was provided instead of pre-loaded CSV/extracted members,
            // scrape it asynchronously here (capturing access_hash) before starting additions.
            if ($memberRefs === [] && $sourceTarget !== '') {
                $extracted = $this->mtproto->extractMembers(
                    $sessionPath,
                    $sourceTarget,
                    static function (): void {}
                );
                if ($extracted !== []) {
                    $this->state->saveExtractedList($userId, $sourceTarget, $extracted);
                    foreach ($extracted as $row) {
                        if (!empty($row['is_bot'])) {
                            continue;
                        }
                        $uid = $row['user_id'] ?? null;
                        if ($uid !== null && $uid !== '') {
                            $memberRefs[] = [
                                'user_id' => (int) $uid,
                                'access_hash' => (string) ($row['access_hash'] ?? ''),
                                'username' => (string) ($row['username'] ?? ''),
                                'is_bot' => false,
                            ];
                        }
                    }
                }
            }

            if ($memberRefs === []) {
                $noRefsText = $this->translator->get('add_members_invalid_csv', $lang);
                $menuMarkup = InlineKeyboard::make([
                    [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                ]);
                if ($messageId > 0) {
                    $this->safeEditMessageText($chatId, $messageId, $noRefsText, $menuMarkup);
                } else {
                    $this->api->sendMessage($chatId, $noRefsText, $menuMarkup);
                }
                return;
            }

            $result = $this->mtproto->addMembers(
                $sessionPath,
                $target,
                $memberRefs,
                $delay,
                function (int $percent) use ($chatId, $messageId, $lang, $target, &$lastBucket): void {
                    $bucket = (int) (floor($percent / 10) * 10);
                    if ($bucket > $lastBucket && $messageId > 0) {
                        $lastBucket = $bucket;
                        $filled = (int) floor($bucket / 10);
                        $barOnly = str_repeat('█', $filled) . str_repeat('░', 10 - $filled);
                        $text = $this->translator->get('add_members_running', $lang, [
                            'target' => $target,
                            'bar' => $barOnly,
                            'percent' => $bucket,
                        ]);
                        $this->safeEditMessageText($chatId, $messageId, $text);
                    }
                }
            );

            $doneText = $this->translator->get('add_members_finished', $lang, [
                'target' => $target,
                'added' => $result['added'],
                'already_in' => $result['already_in'],
                'privacy' => $result['privacy_restricted'],
                'failed' => $result['failed'],
            ]);

            if (!empty($result['stopped_reason'])) {
                $doneText .= $this->translator->get('add_members_stopped_reason', $lang, [
                    'reason' => (string) $result['stopped_reason'],
                ]);
            }

            $menuMarkup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
            ]);

            if ($messageId > 0) {
                $this->safeEditMessageText($chatId, $messageId, $doneText, $menuMarkup);
            } else {
                $this->api->sendMessage($chatId, $doneText, $menuMarkup);
            }
        } catch (Throwable $e) {
            $errText = $this->translator->get('add_members_failed', $lang, [
                'error' => ErrorSanitizer::forUser($e, 'add_members'),
            ]);
            $menuMarkup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
            ]);
            if ($messageId > 0) {
                $this->safeEditMessageText($chatId, $messageId, $errText, $menuMarkup);
            } else {
                $this->api->sendMessage($chatId, $errText, $menuMarkup);
            }
        }
    }

    /** @param array<string, mixed>|null $replyMarkup */
    private function safeEditMessageText(int $chatId, int $messageId, string $text, ?array $replyMarkup = null): void
    {
        try {
            $this->api->editMessageText($chatId, $messageId, $text, $replyMarkup);
        } catch (Throwable $e) {
            // Do not abort active job if user deleted progress message or Telegram briefly throttles edits.
        }
    }

    private function flushWebhookHttpResponse(): void
    {
        if ($this->webhookResponseFlushed) {
            return;
        }
        $this->webhookResponseFlushed = true;

        @ignore_user_abort(true);
        @set_time_limit(0);

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('Connection: close');
        }

        echo json_encode(['ok' => true]);

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } else {
            @ob_end_flush();
            @flush();
        }
    }

    private function spawnCliWorker(string $jobId): void
    {
        $workerScript = $this->config->baseDir . DIRECTORY_SEPARATOR . 'worker.php';
        $cmd = escapeshellarg($this->config->phpBinary)
            . ' ' . escapeshellarg($workerScript)
            . ' ' . escapeshellarg($jobId)
            . ' > /dev/null 2>&1 &';
        @exec($cmd);
    }

    private function canSpawnCliWorker(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = (string) ini_get('disable_functions');
        return !str_contains($disabled, 'exec');
    }
}
