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
    private function executeAddMembers(string $jobId, array $job): void
    {
        $chatId = (int) $job['chat_id'];
        $userId = (int) ($job['user_id'] ?? $chatId);
        $lang = (string) ($job['lang'] ?? 'en');
        $sessionPath = (string) $job['session_path'];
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

            $total = count($memberRefs);
            $counterText = $this->translator->get('add_counter_running', $lang, [
                'added' => 0,
                'total' => $total,
            ]);
            $ctrlMarkup = $this->buildAddControlKeyboard($jobId, $lang, false);

            if ($messageId > 0) {
                $this->safeEditMessageText($chatId, $messageId, $counterText, $ctrlMarkup);
            } else {
                $sent = $this->api->sendMessage($chatId, $counterText, $ctrlMarkup);
                $messageId = (int) ($sent['result']['message_id'] ?? 0);
            }

            $this->state->initJobControl($jobId, $userId, $chatId, $messageId, $total, $lang);

            $result = $this->mtproto->addMembers(
                $sessionPath,
                $target,
                $memberRefs,
                $delay,
                function (int $added, int $totalCount) use ($jobId, $chatId, $messageId, $lang): void {
                    $this->state->updateJobControlProgress($jobId, $added, $totalCount);
                    if ($messageId <= 0) {
                        return;
                    }
                    $ctrl = $this->state->getJobControl($jobId);
                    $ctrlState = (string) ($ctrl['state'] ?? 'running');
                    if ($ctrlState === 'stopped') {
                        return;
                    }
                    $isPaused = $ctrlState === 'paused';
                    $text = $this->translator->get(
                        $isPaused ? 'add_counter_paused' : 'add_counter_running',
                        $lang,
                        ['added' => $added, 'total' => $totalCount]
                    );
                    $markup = $this->buildAddControlKeyboard($jobId, $lang, $isPaused);
                    $this->safeEditMessageText($chatId, $messageId, $text, $markup);
                },
                fn(): string => (string) ($this->state->getJobControl($jobId)['state'] ?? 'running')
            );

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
            $this->safeEditOrSendMessage($chatId, $messageId, $promptText, $cancelMarkup);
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
            $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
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
                $this->safeEditOrSendMessage($chatId, $messageId, $promptText, $cancelMarkup);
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
            $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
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
            $this->safeEditOrSendMessage($chatId, $messageId, $errText, $markup);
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

        $allowCliMonitor = !empty($job['spawned_by_webhook']);
        $this->ensureSessionMonitorRunning($userId, $chatId, $lang, $allowCliMonitor);

        $text = $this->translator->get('add_account_success', $lang, [
            'phone' => $phone,
            'label' => $label,
        ]);
        $markup = InlineKeyboard::make([
            [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
        ]);
        $this->safeEditOrSendMessage($chatId, $messageId, $text, $markup);
    }

    private function isStillInAddAccountFlow(int $userId): bool
    {
        $cur = $this->state->getUserState($userId);
        return $cur !== null && (string) ($cur['flow'] ?? '') === 'add_account';
    }

    /** @param array<string, mixed> $job */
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
    private function safeEditMessageText(int $chatId, int $messageId, string $text, ?array $replyMarkup = null): void
    {
        try {
            $this->api->editMessageText($chatId, $messageId, $text, $replyMarkup);
        } catch (Throwable $e) {
            // Do not abort active job if user deleted progress message or Telegram briefly throttles edits.
        }
    }

    /** @param array<string, mixed>|null $replyMarkup */
    private function safeEditOrSendMessage(int $chatId, int $messageId, string $text, ?array $replyMarkup = null): void
    {
        if ($messageId > 0) {
            try {
                $this->api->editMessageText($chatId, $messageId, $text, $replyMarkup);
                return;
            } catch (Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'message is not modified')) {
                    return;
                }
            }
        }

        $this->api->sendMessage($chatId, $text, $replyMarkup);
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
