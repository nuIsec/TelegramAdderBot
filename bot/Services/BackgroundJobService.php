<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Localization\Translator;
use App\Mtproto\MtprotoClientInterface;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Storage\UserLogRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Executes long-running MTProto extraction, multi-account member-addition,
 * 20-second unlink phone-hiding countdowns, and 30-second session verification jobs
 * via detached CLI worker (`worker.php`) during webhook requests, or inline when exec() is disabled.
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
        private readonly ?UserLogRepository $logs = null,
    ) {
    }

    public function isWebhookResponseFlushed(): bool
    {
        return $this->webhookResponseFlushed;
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(array $payload): void
    {
        if (!isset($payload['spawned_by_webhook'])) {
            $payload['spawned_by_webhook'] = PHP_SAPI !== 'cli';
        }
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
    public function ensureSessionMonitorRunning(
        int $userId,
        int $chatId,
        string $lang,
        bool $allowCli = false
    ): bool {
        if ((PHP_SAPI === 'cli' && !$allowCli) || !$this->canSpawnCliWorker()) {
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

    public function canRunBackgroundWorkers(): bool
    {
        return PHP_SAPI !== 'cli' && $this->canSpawnCliWorker();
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
                $this->executeAddMembers($jobId, $job);
            } elseif ($type === 'session_monitor') {
                $this->executeSessionMonitor($jobId, $job);
            } elseif ($type === 'unlink_countdown') {
                $this->executeUnlinkCountdown($job);
            } elseif ($type === 'login_phone') {
                $this->executeLoginPhone($job);
            } elseif ($type === 'login_code') {
                $this->executeLoginCode($job);
            } elseif ($type === 'login_2fa') {
                $this->executeLogin2fa($job);
            }
        } finally {
            $this->state->deleteJob($jobId);
        }
    }

    /** @param array<string, mixed> $job */
    private function executeUnlinkCountdown(array $job): void
    {
        $chatId = (int) ($job['chat_id'] ?? 0);
        $lang = (string) ($job['lang'] ?? 'en');
        $phone = (string) ($job['phone'] ?? '');
        $messageId = (int) ($job['message_id'] ?? 0);

        if ($chatId === 0 || $messageId <= 0) {
            return;
        }

        $escapedPhone = htmlspecialchars($phone, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $editBackoffUntil = 0;

        for ($sec = 19; $sec >= 1; $sec--) {
            sleep(1);
            if (time() < $editBackoffUntil) {
                continue;
            }
            $text = $this->translator->get('unlink_warning_countdown', $lang, [
                'phone' => $escapedPhone,
                'seconds' => $sec,
            ]);
            try {
                $this->api->editMessageText($chatId, $messageId, $text, null, 'HTML', false);
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (preg_match('/retry after\s+(\d+)/i', $msg, $m)) {
                    $editBackoffUntil = time() + max(2, (int) $m[1]);
                } elseif (str_contains(strtolower($msg), 'message to edit not found')) {
                    break;
                }
            }
        }

        sleep(1);

        $doneText = $this->translator->get('unlink_hidden_done', $lang);
        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('btn_accounts', $lang), 'menu:accounts'),
                InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
            ],
        ]);
        $finalId = $this->safeEditOrSendMessage($chatId, $messageId, $doneText, $markup, 'HTML');
        $this->state->addTrackedBotMessage($chatId, $finalId);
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
                $startedAt = time();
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

                $elapsed = time() - $startedAt;
                $sleepSeconds = max(1, SessionMonitorService::CHECK_INTERVAL_SECONDS - $elapsed);
                sleep($sleepSeconds);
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
        $messageId = (int) ($job['progress_message_id'] ?? 0);

        $messageId = $this->safeEditOrSendMessage($chatId, $messageId, InlineKeyboard::progressBar(0));
        $this->state->deleteTrackedBotMessages($this->api, $chatId, $messageId > 0 ? $messageId : null);
        if ($messageId > 0) {
            $this->state->addTrackedBotMessage($chatId, $messageId);
        }

        $lastPercent = 0;
        $phone = $this->accounts?->parsePhoneFromSessionPath($sessionPath);
        $this->logUserEvent($userId, 'info', 'extract_start', "Started extraction from {$target}", null, $target, $phone);

        try {
            $members = $this->mtproto->extractMembers(
                $sessionPath,
                $target,
                function (int $percent) use ($chatId, $messageId, &$lastPercent): void {
                    $bucket = (int) (floor($percent / 10) * 10);
                    if ($bucket > $lastPercent && $messageId > 0) {
                        $lastPercent = $bucket;
                        $this->safeEditMessageText($chatId, $messageId, InlineKeyboard::progressBar($bucket), null, null, false);
                    }
                }
            );

            $count = count($members);
            if ($count > 0) {
                $this->state->saveExtractedList($userId, $target, $members);
            }
            $this->logUserEvent($userId, 'success', 'extract_done', "Extracted {$count} members from {$target}", null, $target, $phone);

            if ($messageId > 0) {
                $doneText = $this->translator->get('extract_done', $lang, ['count' => $count]);
                $this->safeEditMessageText(
                    $chatId,
                    $messageId,
                    InlineKeyboard::progressBar(100) . "\n\n" . $doneText
                );
            }

            $caption = $this->translator->get('extract_csv_caption', $lang, ['count' => $count]);
            $this->csvExport->sendAndDestroyIdsCsv($chatId, $members, $caption);

            // Clean up the temporary progress bar message after sending ids.csv (leaving ids.csv untouched in chat)
            if ($messageId > 0) {
                $this->api->deleteMessage($chatId, $messageId);
                $this->state->deleteTrackedBotMessages($this->api, $chatId);
            }

            if ($count > 0) {
                $addableCount = count(array_filter(
                    $members,
                    static fn(array $m): bool => empty($m['is_bot'])
                ));
                $hintCount = $addableCount > 0 ? $addableCount : $count;
                $sentNext = $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('extract_next_hint', $lang, ['count' => $hintCount]),
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_add_extracted', $lang, ['count' => $hintCount]), 'menu:add_extracted')],
                        [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                    ])
                );
                $nextMsgId = (int) ($sentNext['result']['message_id'] ?? 0);
                if ($nextMsgId > 0) {
                    $this->state->addTrackedBotMessage($chatId, $nextMsgId);
                }
            } else {
                $sentHome = $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('welcome', $lang),
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                    ])
                );
                $homeMsgId = (int) ($sentHome['result']['message_id'] ?? 0);
                if ($homeMsgId > 0) {
                    $this->state->addTrackedBotMessage($chatId, $homeMsgId);
                }
            }
        } catch (Throwable $e) {
            $sanitized = ErrorSanitizer::forUser($e, 'extract');
            $this->logUserEvent($userId, 'error', 'extract_fail', "Extraction from {$target} failed: {$sanitized}", null, $target, $phone);
            $errText = $this->translator->get('extract_failed', $lang, [
                'error' => $sanitized,
            ]);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
            ]);
            $errMsgId = $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
            if ($errMsgId > 0) {
                $this->state->addTrackedBotMessage($chatId, $errMsgId);
            }
        }
    }

    /** @param array<string, mixed> $job */
    private function executeAddMembers(string $jobId, array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) ($job['session_path'] ?? '');
        $sessionPaths = is_array($job['session_paths'] ?? null) && $job['session_paths'] !== []
            ? array_values(array_filter($job['session_paths'], static fn(mixed $p): bool => is_string($p) && $p !== ''))
            : ($sessionPath !== '' ? [$sessionPath] : []);
        $primarySession = (string) ($sessionPaths[0] ?? $sessionPath);
        $target = (string) $job['target'];
        $delay = max(0, (int) ($job['delay'] ?? 5));
        $rawRefs = is_array($job['members'] ?? null) ? $job['members'] : [];
        $sourceTarget = trim((string) ($job['source_target'] ?? ''));
        $messageId = (int) ($job['progress_message_id'] ?? 0);

        $memberRefs = [];
        foreach ($rawRefs as $row) {
            if (is_array($row) && !empty($row['is_bot'])) {
                continue;
            }
            $memberRefs[] = $row;
        }

        try {
            // If a source group/channel was provided instead of pre-loaded CSV/extracted members,
            // scrape it silently here (capturing access_hash) so no extra chatter message appears.
            if ($memberRefs === [] && $sourceTarget !== '' && $primarySession !== '') {
                $extracted = $this->mtproto->extractMembers(
                    $primarySession,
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
                $finalId = $this->safeEditOrSendMessage($chatId, $messageId, $noRefsText, $menuMarkup);
                $this->state->deleteTrackedBotMessages($this->api, $chatId, $finalId > 0 ? $finalId : null);
                if ($finalId > 0) {
                    $this->state->addTrackedBotMessage($chatId, $finalId);
                }
                return;
            }

            $total = count($memberRefs);
            $chunkSize = MtprotoClientInterface::DEFAULT_CHUNK_SIZE;
            $totalChunks = (int) ceil($total / $chunkSize);
            $counterText = $this->translator->get('add_counter_running', $lang, [
                'processed' => 0,
                'added' => 0,
                'total' => $total,
                'flood' => 0,
                'errors' => 0,
            ]);
            $ctrlMarkup = $this->buildAddControlKeyboard($jobId, $lang, false);

            $messageId = $this->safeEditOrSendMessage($chatId, $messageId, $counterText, $ctrlMarkup);
            $this->state->deleteTrackedBotMessages($this->api, $chatId, $messageId > 0 ? $messageId : null);
            if ($messageId > 0) {
                $this->state->addTrackedBotMessage($chatId, $messageId);
            }

            $this->state->initJobControl($jobId, $userId, $chatId, $messageId, $total, $lang, $delay, $chunkSize);
            $primaryPhone = $this->accounts?->parsePhoneFromSessionPath($primarySession);
            $this->logUserEvent(
                $userId,
                'info',
                'add_start',
                "Started adding {$total} members to {$target} in {$totalChunks} batches of {$chunkSize} (delay {$delay}s)",
                $jobId,
                $target,
                $primaryPhone
            );

            $lastSavedStatsKey = '0:0:' . $total . ':0:0:0:' . $delay . ':1';
            $lastRenderedKey = 'running|' . $counterText;
            $lastResumeNonce = 0;
            $lastCtrlState = 'running';
            $editBackoffUntil = 0;

            $result = $this->mtproto->addMembers(
                $sessionPaths,
                $target,
                $memberRefs,
                $delay,
                function (array $progress) use (
                    $jobId,
                    $chatId,
                    $messageId,
                    $lang,
                    &$lastSavedStatsKey,
                    &$lastRenderedKey,
                    &$lastResumeNonce,
                    &$lastCtrlState,
                    &$editBackoffUntil
                ): void {
                    $processed = (int) ($progress['processed'] ?? $progress['added'] ?? 0);
                    $added = (int) ($progress['added'] ?? 0);
                    $alreadyInCount = (int) ($progress['already_in'] ?? 0);
                    $privacyCount = (int) ($progress['privacy_restricted'] ?? 0);
                    $failedCount = (int) ($progress['failed'] ?? 0);
                    $totalCount = (int) ($progress['total'] ?? 0);
                    $floodCount = (int) ($progress['flood'] ?? 0);
                    $errorCount = (int) ($progress['errors'] ?? 0);
                    $chunkIndex = (int) ($progress['chunk_index'] ?? 1);
                    $totalChunks = (int) ($progress['total_chunks'] ?? 1);
                    $chunkSizeVal = (int) ($progress['chunk_size'] ?? MtprotoClientInterface::DEFAULT_CHUNK_SIZE);
                    $countdown = (int) ($progress['countdown'] ?? 0);
                    $delaySeconds = (int) ($progress['delay'] ?? 0);
                    $activePhone = (string) ($progress['active_phone'] ?? '');

                    $statsKey = $processed . ':' . $added . ':' . $totalCount . ':' . $floodCount . ':' . $errorCount . ':' . $countdown . ':' . $delaySeconds . ':' . $chunkIndex;
                    if ($statsKey !== $lastSavedStatsKey) {
                        $lastSavedStatsKey = $statsKey;
                        $this->state->updateJobControlProgress(
                            $jobId,
                            $added,
                            $totalCount,
                            $floodCount,
                            $errorCount,
                            $processed,
                            $countdown,
                            $delaySeconds,
                            $chunkIndex,
                            $totalChunks,
                            $chunkSizeVal,
                            $alreadyInCount,
                            $privacyCount,
                            $failedCount,
                            $activePhone
                        );
                    }

                    if ($messageId <= 0) {
                        return;
                    }

                    $ctrl = $this->state->getJobControl($jobId);
                    $ctrlState = (string) ($ctrl['state'] ?? 'running');
                    if ($ctrlState === 'stopped') {
                        return;
                    }
                    $resumeNonce = (int) ($ctrl['resume_nonce'] ?? 0);
                    if ($resumeNonce !== $lastResumeNonce || $ctrlState !== $lastCtrlState) {
                        $lastResumeNonce = $resumeNonce;
                        $lastCtrlState = $ctrlState;
                        $lastRenderedKey = '';
                        $editBackoffUntil = 0;
                    }
                    $isPaused = $ctrlState === 'paused';

                    $text = $this->translator->get(
                        $isPaused ? 'add_counter_paused' : 'add_counter_running',
                        $lang,
                        [
                            'processed' => $processed,
                            'added' => $added,
                            'total' => $totalCount,
                            'flood' => $floodCount,
                            'errors' => $errorCount,
                        ]
                    );
                    if ($countdown > 0 && $delaySeconds > 0) {
                        $text .= $this->translator->get('add_counter_countdown_line', $lang, [
                            'countdown' => $countdown,
                            'delay' => $delaySeconds,
                        ]);
                    }

                    $renderKey = $ctrlState . '|' . $text;
                    if ($renderKey === $lastRenderedKey || time() < $editBackoffUntil) {
                        return;
                    }

                    $markup = $this->buildAddControlKeyboard($jobId, $lang, $isPaused);
                    try {
                        $this->api->editMessageText($chatId, $messageId, $text, $markup, null, false);
                        $lastRenderedKey = $renderKey;
                    } catch (Throwable $e) {
                        $msg = $e->getMessage();
                        if (preg_match('/retry after\s+(\d+)/i', $msg, $m)) {
                            $editBackoffUntil = time() + max(2, (int) $m[1]);
                        } elseif (str_contains($msg, '429') || str_contains(strtolower($msg), 'too many requests')) {
                            $editBackoffUntil = time() + 4;
                        }
                    }
                },
                fn(): string => (string) ($this->state->getJobControl($jobId)['state'] ?? 'running'),
                function (string $eventType, array $payload) use ($userId, $jobId, $target): void {
                    $phone = isset($payload['phone']) ? (string) $payload['phone'] : (isset($payload['from_phone']) ? (string) $payload['from_phone'] : null);
                    switch ($eventType) {
                        case 'target_inspected':
                            $t = (string) ($payload['type'] ?? 'chat');
                            $cnt = (int) ($payload['participants_count'] ?? 0);
                            $this->logUserEvent(
                                $userId,
                                'info',
                                'target_inspected',
                                "Connected to {$target} ({$t}, members={$cnt})",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                        case 'chunk_started':
                            $cIdx = (int) ($payload['chunk_index'] ?? 1);
                            $cTot = (int) ($payload['total_chunks'] ?? 1);
                            $cSz = (int) ($payload['chunk_size'] ?? 30);
                            $this->logUserEvent(
                                $userId,
                                'info',
                                'chunk_started',
                                "Batch {$cIdx}/{$cTot} started ({$cSz} members)",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                        case 'chunk_completed':
                            $cIdx = (int) ($payload['chunk_index'] ?? 1);
                            $cTot = (int) ($payload['total_chunks'] ?? 1);
                            $proc = (int) ($payload['processed'] ?? 0);
                            $tot = (int) ($payload['total'] ?? 0);
                            $add = (int) ($payload['added'] ?? 0);
                            $err = (int) ($payload['failed'] ?? 0) + (int) ($payload['privacy_restricted'] ?? 0);
                            $this->logUserEvent(
                                $userId,
                                'success',
                                'chunk_completed',
                                "Batch {$cIdx}/{$cTot} done ({$proc}/{$tot}, added={$add}, skipped/err={$err})",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                        case 'account_rotated':
                            $to = (string) ($payload['to_phone'] ?? '');
                            $rsn = (string) ($payload['reason'] ?? '');
                            $this->logUserEvent(
                                $userId,
                                'info',
                                'account_rotated',
                                "Rotated account {$phone} -> {$to} ({$rsn})",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                        case 'rpc_limit':
                            $code = (string) ($payload['code'] ?? 'RPC_LIMIT');
                            $this->logUserEvent(
                                $userId,
                                'warn',
                                'rpc_limit',
                                "Telegram limit on {$target}: {$code}",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                        case 'session_dead':
                            $code = (string) ($payload['code'] ?? 'SESSION_DEAD');
                            $this->logUserEvent(
                                $userId,
                                'error',
                                'session_dead',
                                "Session inactive/logged out during add: {$code}",
                                $jobId,
                                $target,
                                $phone
                            );
                            break;
                    }
                },
                $chunkSize
            );

            // Sync any sessions discovered as revoked/logged_out during multi-account execution
            if ($this->accounts !== null && !empty($result['logged_out_sessions'])) {
                $now = time();
                foreach ($result['logged_out_sessions'] as $deadSessionPath) {
                    $deadPhone = $this->accounts->parsePhoneFromSessionPath((string) $deadSessionPath);
                    if ($deadPhone !== null) {
                        $this->accounts->claimLogoutNotification($userId, $deadPhone, $now);
                    }
                }
            }

            $doneText = $this->translator->get('add_members_finished', $lang, [
                'target' => $target,
                'added' => $result['added'],
                'already_in' => $result['already_in'],
                'privacy' => $result['privacy_restricted'],
                'failed' => $result['failed'],
            ]);

            if (($result['stopped_reason'] ?? null) === 'USER_STOPPED') {
                $doneText .= $this->translator->get('add_members_stopped_by_user', $lang);
            } elseif (!empty($result['stopped_reason'])) {
                $stopCode = (string) $result['stopped_reason'];
                $doneText .= $this->translator->get('add_members_stopped_reason', $lang, [
                    'reason' => $stopCode,
                ]);
                $diagDetails = trim((string) ($result['stopped_diagnostic'] ?? ''));
                if ($diagDetails === '') {
                    $diagDetails = ErrorSanitizer::explainRpcCode($stopCode);
                }
                if ($diagDetails !== '' && $diagDetails !== $stopCode) {
                    $doneText .= $this->translator->get('add_members_stopped_diagnostic', $lang, [
                        'details' => $diagDetails,
                    ]);
                }
            }

            $this->logUserEvent(
                $userId,
                empty($result['stopped_reason']) ? 'success' : 'warn',
                'add_done',
                sprintf(
                    'Add finished for %s: added=%d, already=%d, privacy=%d, failed=%d, chunks=%d/%d%s',
                    $target,
                    (int) $result['added'],
                    (int) $result['already_in'],
                    (int) $result['privacy_restricted'],
                    (int) $result['failed'],
                    (int) ($result['chunks_completed'] ?? 0),
                    (int) ($result['total_chunks'] ?? 0),
                    !empty($result['stopped_reason']) ? ' (' . $result['stopped_reason'] . ')' : ''
                ),
                $jobId,
                $target,
                $primaryPhone
            );

            $menuMarkup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
            ]);

            $finalId = $this->safeEditOrSendMessage($chatId, $messageId, $doneText, $menuMarkup);
            if ($finalId > 0) {
                $this->state->addTrackedBotMessage($chatId, $finalId);
            }
        } catch (Throwable $e) {
            $sanitized = ErrorSanitizer::forUser($e, 'add_members');
            $this->logUserEvent($userId, 'error', 'add_fail', "Add failed for {$target}: {$sanitized}", $jobId, $target);
            $errText = $this->translator->get('add_members_failed', $lang, [
                'error' => $sanitized,
            ]);
            $menuMarkup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
            ]);
            $finalId = $this->safeEditOrSendMessage($chatId, $messageId, $errText, $menuMarkup);
            if ($finalId > 0) {
                $this->state->addTrackedBotMessage($chatId, $finalId);
            }
        } finally {
            $this->state->clearJobControl($jobId);
        }
    }

    /** @param array<string, mixed> $job */
    private function executeLoginPhone(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $phone = (string) ($job['phone'] ?? '');
        $sessionPath = (string) ($job['session_path'] ?? '');
        $messageId = (int) ($job['progress_message_id'] ?? 0);

        try {
            $res = $this->mtproto->startPhoneLogin($sessionPath, $phone);
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }

            if (($res['status'] ?? '') === 'authorized') {
                $this->completeAccountLogin($job, $userId, $chatId, $lang, $phone, $res, $messageId);
                return;
            }

            $this->state->setUserState($userId, 'add_account', 'code', ['phone' => $phone]);
            $promptText = $this->translator->get('add_account_prompt_code', $lang);
            $cancelMarkup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
            ]);
            $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $promptText, $cancelMarkup);
            if ($sentId > 0) {
                $this->state->addTrackedBotMessage($chatId, $sentId);
            }
        } catch (Throwable $e) {
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }
            $this->state->clearUserState($userId);
            $errText = $this->translator->get('add_account_error', $lang, [
                'error' => ErrorSanitizer::forUser($e, 'add_account_phone'),
            ]);
            $markup = InlineKeyboard::make([
                [
                    InlineKeyboard::button($this->translator->get('btn_add_account', $lang), 'menu:add_account'),
                    InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
                ],
            ]);
            $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
            if ($sentId > 0) {
                $this->state->addTrackedBotMessage($chatId, $sentId);
            }
        }
    }

    /** @param array<string, mixed> $job */
    private function executeLoginCode(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $phone = (string) ($job['phone'] ?? '');
        $code = (string) ($job['code'] ?? '');
        $sessionPath = (string) ($job['session_path'] ?? '');
        $messageId = (int) ($job['progress_message_id'] ?? 0);

        try {
            $res = $this->mtproto->submitPhoneCode($sessionPath, $code);
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }

            if (($res['status'] ?? '') === '2fa_required') {
                $this->state->setUserState($userId, 'add_account', '2fa', ['phone' => $phone]);
                $promptText = $this->translator->get('add_account_prompt_2fa', $lang);
                $cancelMarkup = InlineKeyboard::make([
                    [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
                ]);
                $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $promptText, $cancelMarkup);
                if ($sentId > 0) {
                    $this->state->addTrackedBotMessage($chatId, $sentId);
                }
                return;
            }

            $this->completeAccountLogin($job, $userId, $chatId, $lang, $phone, $res, $messageId);
        } catch (Throwable $e) {
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }
            $this->state->setUserState($userId, 'add_account', 'code', ['phone' => $phone]);
            $errText = $this->translator->get('add_account_error', $lang, [
                'error' => ErrorSanitizer::forUser($e, 'add_account_code'),
            ]);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
            ]);
            $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
            if ($sentId > 0) {
                $this->state->addTrackedBotMessage($chatId, $sentId);
            }
        }
    }

    /** @param array<string, mixed> $job */
    private function executeLogin2fa(array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $phone = (string) ($job['phone'] ?? '');
        $password = (string) ($job['password'] ?? '');
        $sessionPath = (string) ($job['session_path'] ?? '');
        $messageId = (int) ($job['progress_message_id'] ?? 0);

        try {
            $res = $this->mtproto->submitTwoFactorPassword($sessionPath, $password);
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }

            $this->completeAccountLogin($job, $userId, $chatId, $lang, $phone, $res, $messageId);
        } catch (Throwable $e) {
            if (!$this->isStillInAddAccountFlow($userId)) {
                return;
            }
            error_log('[TelegramAdderBot:add_account_2fa] ' . $e->getMessage());
            $this->state->setUserState($userId, 'add_account', '2fa', ['phone' => $phone]);
            $lower = strtolower($e->getMessage());
            $errText = (str_contains($lower, 'password') || str_contains($lower, 'srp'))
                ? $this->translator->get('add_account_invalid_2fa', $lang)
                : $this->translator->get('add_account_error', $lang, [
                    'error' => ErrorSanitizer::forUser($e, 'add_account_2fa'),
                ]);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
            ]);
            $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
            if ($sentId > 0) {
                $this->state->addTrackedBotMessage($chatId, $sentId);
            }
        }
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $res
     */
    private function completeAccountLogin(
        array $job,
        int $userId,
        int $chatId,
        string $lang,
        string $phone,
        array $res,
        int $messageId
    ): void {
        $label = (string) ($res['label'] ?? $phone);
        $username = isset($res['username']) ? (string) $res['username'] : null;
        $this->accounts?->addOrUpdateAccount($userId, $phone, $label, $username);
        $this->state->clearUserState($userId);
        $this->logUserEvent($userId, 'success', 'account_added', "Account linked: {$phone} ({$label})", null, null, $phone);

        $allowCliMonitor = !empty($job['spawned_by_webhook']);
        $this->ensureSessionMonitorRunning($userId, $chatId, $lang, $allowCliMonitor);

        $text = $this->translator->get('add_account_success', $lang, [
            'phone' => $phone,
            'label' => $label,
        ]);
        $markup = InlineKeyboard::make([
            [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
        ]);
        $sentId = $this->safeEditOrSendMessage($chatId, $messageId, $text, $markup);
        $this->state->deleteTrackedBotMessages($this->api, $chatId, $sentId > 0 ? $sentId : null);
        if ($sentId > 0) {
            $this->state->addTrackedBotMessage($chatId, $sentId);
        }
    }

    private function logUserEvent(
        int $userId,
        string $level,
        string $eventType,
        string $message,
        ?string $jobId = null,
        ?string $target = null,
        ?string $phone = null
    ): void {
        if ($this->logs === null || $userId <= 0) {
            return;
        }
        $this->logs->record($userId, $level, $eventType, $message, $jobId, $target, $phone);
    }

    private function isStillInAddAccountFlow(int $userId): bool
    {
        $cur = $this->state->getUserState($userId);
        return $cur !== null && (string) ($cur['flow'] ?? '') === 'add_account';
    }

    /** @return array<string, mixed> */
    private function buildAddControlKeyboard(string $jobId, string $lang, bool $isPaused): array
    {
        $toggleBtn = $isPaused
            ? InlineKeyboard::button($this->translator->get('btn_resume', $lang), 'add_ctrl:resume:' . $jobId)
            : InlineKeyboard::button($this->translator->get('btn_pause', $lang), 'add_ctrl:pause:' . $jobId);
        $stopBtn = InlineKeyboard::button($this->translator->get('btn_stop', $lang), 'add_ctrl:stop:' . $jobId);

        return InlineKeyboard::make([
            [$toggleBtn, $stopBtn],
        ]);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    private function safeEditMessageText(
        int $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        ?string $parseMode = null,
        bool $retryOn429 = true
    ): void {
        try {
            $this->api->editMessageText($chatId, $messageId, $text, $replyMarkup, $parseMode, $retryOn429);
        } catch (Throwable $e) {
            // Do not abort active job if user deleted progress message or Telegram briefly throttles edits.
        }
    }

    /** @param array<string, mixed>|null $replyMarkup */
    private function safeEditOrSendMessage(
        int $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        ?string $parseMode = null
    ): int {
        if ($messageId > 0) {
            try {
                $this->api->editMessageText($chatId, $messageId, $text, $replyMarkup, $parseMode, true);
                return $messageId;
            } catch (Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'message is not modified')) {
                    return $messageId;
                }
            }
        }

        $sent = $this->api->sendMessage($chatId, $text, $replyMarkup, $parseMode);
        return (int) ($sent['result']['message_id'] ?? 0);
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
        $cmd = 'nohup ' . escapeshellarg($this->config->phpBinary)
            . ' ' . escapeshellarg($workerScript)
            . ' ' . escapeshellarg($jobId)
            . ' < /dev/null > /dev/null 2>&1 &';
        @exec($cmd);
    }

    private function canSpawnCliWorker(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = (string) ini_get('disable_functions');
        if (str_contains($disabled, 'exec')) {
            return false;
        }
        $bin = $this->config->phpBinary;
        if ($bin === '' || str_contains($bin, 'php-fpm')) {
            return false;
        }
        if (str_starts_with($bin, '/') && (!@is_file($bin) || !@is_executable($bin))) {
            return false;
        }
        return true;
    }
}
