<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config\Config;
use App\Localization\Translator;
use App\Mtproto\MtprotoClientInterface;
use App\Services\BackgroundJobService;
use App\Services\CsvExportService;
use App\Services\ErrorSanitizer;
use App\Services\ForceSubscribeService;
use App\Services\SessionMonitorService;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Handles all user-facing bot menus, commands, callbacks, and multi-step flows:
 * - Add Account (phone -> OTP -> optional 2FA)
 * - Scan Accounts & Verify session status (+ 30s auto-verify monitor)
 * - Extract IDs (target group/channel -> live 0%-100% bar -> ids.csv with access_hash -> immediate unlink + DB save)
 * - Add Members (select account -> target group/channel -> admin notice + Back/Next -> delay -> Confirm -> last extracted / ids.csv / source)
 * - Information & Language switching
 */
final class UserFlowHandler
{
    private const MAX_CSV_BYTES = 5_242_880; // 5 MB

    public function __construct(
        private readonly Config $config,
        private readonly BotApiClient $api,
        private readonly BotStateRepository $state,
        private readonly AccountRepository $accounts,
        private readonly Translator $translator,
        private readonly MtprotoClientInterface $mtproto,
        private readonly ForceSubscribeService $forceSub,
        private readonly CsvExportService $csvExport,
        private readonly BackgroundJobService $jobs,
        private readonly SessionMonitorService $monitor,
    ) {
    }

    public function sendMainMenu(int $chatId, int $userId, string $lang, ?int $editMessageId = null): void
    {
        $rows = [
            [
                InlineKeyboard::button($this->translator->get('btn_add_account', $lang), 'menu:add_account'),
                InlineKeyboard::button($this->translator->get('btn_accounts', $lang), 'menu:accounts'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_extract_ids', $lang), 'menu:extract'),
                InlineKeyboard::button($this->translator->get('btn_add_members', $lang), 'menu:add_members'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_info', $lang), 'menu:info'),
                InlineKeyboard::button($this->translator->get('btn_lang', $lang), 'menu:lang'),
            ],
        ];

        if ($this->config->isAdmin($userId)) {
            $rows[] = [
                InlineKeyboard::button($this->translator->get('btn_admin', $lang), 'admin:home'),
            ];
        }

        $text = $this->translator->get('welcome', $lang);
        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function ensureBackgroundMonitor(int $userId, int $chatId, string $lang): void
    {
        if ($this->accounts->hasActiveMonitorTargets($userId)) {
            $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
        }
    }

    public function showAccountsMonitorMenu(
        int $chatId,
        int $userId,
        string $lang,
        ?int $editMessageId = null,
        ?string $banner = null
    ): void {
        if ($this->accounts->hasActiveMonitorTargets($userId)) {
            $startedWorker = $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
            if (!$startedWorker && !$this->jobs->canRunBackgroundWorkers()) {
                $this->monitor->tickDueChecks(SessionMonitorService::CHECK_INTERVAL_SECONDS, $userId);
            }
        }

        $saved = $this->accounts->listAccounts($userId);
        if ($saved === []) {
            $this->sendNoAccountsMessage($chatId, $lang, $editMessageId);
            return;
        }

        $monitorEnabled = $this->accounts->isUserMonitorEnabled($userId);
        $monitorLabel = $monitorEnabled
            ? $this->translator->get('admin_status_on', $lang)
            : $this->translator->get('admin_status_off', $lang);

        $lines = [];
        $rows = [];
        foreach ($saved as $index => $account) {
            $phone = (string) $account['phone'];
            $label = (string) ($account['label'] ?? $phone);
            $status = (string) ($account['status'] ?? 'active');
            $lastCheckedAt = (int) ($account['last_checked_at'] ?? 0);

            $statusBadge = match ($status) {
                'active' => $this->translator->get('accounts_status_active', $lang),
                'logged_out' => $this->translator->get('accounts_status_logged_out', $lang),
                default => $this->translator->get('accounts_status_disconnected', $lang),
            };
            $checkedText = $lastCheckedAt > 0
                ? gmdate('H:i:s', $lastCheckedAt) . ' UTC'
                : $this->translator->get('accounts_last_checked_never', $lang);

            $displayName = ($label !== '' && $label !== $phone) ? "{$phone} ({$label})" : $phone;
            $lines[] = ($index + 1) . ". {$statusBadge} — {$displayName} (⏱️ {$checkedText})";

            $rows[] = [
                InlineKeyboard::button(
                    $this->translator->get('btn_verify', $lang, ['phone' => $phone]),
                    'acct:verify:' . $index
                ),
            ];
        }

        $monitorBtnKey = $monitorEnabled ? 'btn_monitor_on' : 'btn_monitor_off';
        $rows[] = [
            InlineKeyboard::button($this->translator->get('btn_scan_all', $lang), 'acct:scan_all'),
            InlineKeyboard::button($this->translator->get($monitorBtnKey, $lang), 'acct:monitor_toggle'),
        ];
        $rows[] = [
            InlineKeyboard::button($this->translator->get('btn_add_account', $lang), 'menu:add_account'),
            InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
        ];

        $text = $this->translator->get('accounts_menu_title', $lang, [
            'monitor' => $monitorLabel,
            'list' => implode("\n", $lines),
        ]);
        if ($banner !== null && $banner !== '') {
            $text = $banner . "\n\n" . $text;
        }

        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function showLanguageMenu(int $chatId, string $lang, ?int $editMessageId = null): void
    {
        $rows = [
            [
                InlineKeyboard::button('🇺🇸 English (EN)', 'lang:set:en'),
                InlineKeyboard::button('🇸🇦 العربية (AR)', 'lang:set:ar'),
            ],
            [
                InlineKeyboard::button('🇪🇸 Español (ES)', 'lang:set:es'),
                InlineKeyboard::button('🇷🇺 Русский (RU)', 'lang:set:ru'),
            ],
            [
                InlineKeyboard::button('🇨🇳 中文 (ZH)', 'lang:set:zh'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
            ],
        ];

        $text = $this->translator->get('choose_language', $lang);
        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function showInfo(int $chatId, string $lang, ?int $editMessageId = null): void
    {
        $text = $this->translator->get('info_text', $lang);
        $markup = InlineKeyboard::make([
            [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
        ]);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function startAddAccount(int $chatId, int $userId, string $lang, ?int $editMessageId = null): void
    {
        if (!$this->ensureMtprotoReady($chatId, $lang, $editMessageId)) {
            return;
        }

        $this->state->setUserState($userId, 'add_account', 'phone');
        $text = $this->translator->get('add_account_prompt_phone', $lang);
        $markup = InlineKeyboard::make([
            [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
        ]);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function startExtract(int $chatId, int $userId, string $lang, ?int $editMessageId = null): void
    {
        if (!$this->ensureMtprotoReady($chatId, $lang, $editMessageId)) {
            return;
        }

        $saved = $this->accounts->listAccounts($userId);
        if ($saved === []) {
            $this->sendNoAccountsMessage($chatId, $lang, $editMessageId);
            return;
        }

        if (count($saved) === 1) {
            $phone = (string) $saved[0]['phone'];
            $this->state->setUserState($userId, 'extract', 'target', ['phone' => $phone]);
            $text = $this->translator->get('extract_prompt_target', $lang);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
            ]);
            if ($editMessageId !== null) {
                $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
            } else {
                $this->api->sendMessage($chatId, $text, $markup);
            }
            return;
        }

        $rows = [];
        foreach ($saved as $index => $account) {
            $label = '📱 ' . $account['phone'];
            $rows[] = [InlineKeyboard::button($label, 'extract:acct:' . $index)];
        }
        $rows[] = [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')];

        $text = $this->translator->get('extract_select_account', $lang);
        $markup = InlineKeyboard::make($rows);
        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function startAddMembers(
        int $chatId,
        int $userId,
        string $lang,
        ?int $editMessageId = null,
        bool $useLastExtracted = false
    ): void {
        if (!$this->ensureMtprotoReady($chatId, $lang, $editMessageId)) {
            return;
        }

        $saved = $this->accounts->listAccounts($userId);
        if ($saved === []) {
            $this->sendNoAccountsMessage($chatId, $lang, $editMessageId);
            return;
        }

        if ($useLastExtracted && count($saved) === 1) {
            $this->state->setUserState($userId, 'add_members', 'target', [
                'phone' => (string) $saved[0]['phone'],
                'use_last_extracted' => true,
            ]);
            $text = $this->translator->get('add_members_prompt_target', $lang);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
            ]);
            if ($editMessageId !== null) {
                $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
            } else {
                $this->api->sendMessage($chatId, $text, $markup);
            }
            return;
        }

        $prefix = $useLastExtracted ? 'add_members:acct_ext:' : 'add_members:acct:';
        $rows = [];
        foreach ($saved as $index => $account) {
            $display = $account['label'] !== '' && $account['label'] !== $account['phone']
                ? $account['phone'] . ' (' . $account['label'] . ')'
                : $account['phone'];
            $rows[] = [InlineKeyboard::button('📱 ' . $display, $prefix . $index)];
        }
        $rows[] = [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')];

        $text = $this->translator->get('add_members_select_account', $lang);
        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    public function handleCallback(array $callback, string $data, int $userId, int $chatId, int $messageId, string $lang): void
    {
        if ($data === 'menu:home') {
            $this->state->clearUserState($userId);
            $this->sendMainMenu($chatId, $userId, $lang, $messageId);
            return;
        }

        if ($data === 'flow:cancel') {
            $this->state->clearUserState($userId);
            $this->api->editMessageText($chatId, $messageId, $this->translator->get('operation_cancelled', $lang));
            $this->sendMainMenu($chatId, $userId, $lang);
            return;
        }

        if (preg_match('/^add_ctrl:(pause|resume|stop):([a-f0-9]+)$/', $data, $m)) {
            $action = $m[1];
            $jobId = $m[2];
            $nextState = match ($action) {
                'pause' => 'paused',
                'resume' => 'running',
                'stop' => 'stopped',
            };
            $ctrl = $this->state->setJobControlState($jobId, $userId, $nextState);
            if ($ctrl !== null && $messageId > 0) {
                $added = (int) ($ctrl['added'] ?? 0);
                $total = (int) ($ctrl['total'] ?? 0);
                if ($nextState === 'stopped') {
                    $text = $this->translator->get('add_counter_stopped', $lang, [
                        'added' => $added,
                        'total' => $total,
                    ]);
                    $markup = InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
                    ]);
                } elseif ($nextState === 'paused') {
                    $text = $this->translator->get('add_counter_paused', $lang, [
                        'added' => $added,
                        'total' => $total,
                    ]);
                    $markup = InlineKeyboard::make([[
                        InlineKeyboard::button($this->translator->get('btn_resume', $lang), 'add_ctrl:resume:' . $jobId),
                        InlineKeyboard::button($this->translator->get('btn_stop', $lang), 'add_ctrl:stop:' . $jobId),
                    ]]);
                } else {
                    $text = $this->translator->get('add_counter_running', $lang, [
                        'added' => $added,
                        'total' => $total,
                    ]);
                    $markup = InlineKeyboard::make([[
                        InlineKeyboard::button($this->translator->get('btn_pause', $lang), 'add_ctrl:pause:' . $jobId),
                        InlineKeyboard::button($this->translator->get('btn_stop', $lang), 'add_ctrl:stop:' . $jobId),
                    ]]);
                }
                try {
                    $this->api->editMessageText($chatId, $messageId, $text, $markup);
                } catch (Throwable $e) {
                    // Ignore minor edit races while worker loop refreshes
                }
            }
            return;
        }

        if ($data === 'menu:add_account') {
            $this->startAddAccount($chatId, $userId, $lang, $messageId);
            return;
        }

        if ($data === 'menu:accounts') {
            $this->showAccountsMonitorMenu($chatId, $userId, $lang, $messageId);
            return;
        }

        if (str_starts_with($data, 'acct:verify:')) {
            $idx = (int) substr($data, 12);
            $saved = $this->accounts->listAccounts($userId);
            if (!isset($saved[$idx])) {
                $this->showAccountsMonitorMenu($chatId, $userId, $lang, $messageId);
                return;
            }
            $phone = (string) $saved[$idx]['phone'];
            $result = $this->monitor->verifyAccount($userId, $phone, $lang, true);
            $banner = match ($result['status']) {
                'active' => $this->translator->get('accounts_verify_ok', $lang, [
                    'phone' => $phone,
                    'label' => (string) ($result['label'] ?? $phone),
                ]),
                'logged_out' => $this->translator->get('accounts_verify_logged_out', $lang, [
                    'phone' => $phone,
                ]),
                'disconnected' => $this->translator->get('accounts_verify_disconnected', $lang, [
                    'phone' => $phone,
                    'error' => (string) ($result['error'] ?? 'Connection interrupted'),
                ]),
                default => $this->translator->get('accounts_verify_error', $lang, [
                    'phone' => $phone,
                    'error' => (string) ($result['error'] ?? 'Unknown error'),
                ]),
            };
            $this->showAccountsMonitorMenu($chatId, $userId, $lang, $messageId, $banner);
            return;
        }

        if ($data === 'acct:scan_all') {
            $results = $this->monitor->scanUserAccounts($userId, $lang, true);
            $active = 0;
            $loggedOut = 0;
            $errors = 0;
            foreach ($results as $res) {
                if ($res['status'] === 'active') {
                    $active++;
                } elseif ($res['status'] === 'logged_out') {
                    $loggedOut++;
                } else {
                    $errors++;
                }
            }
            $banner = $this->translator->get('accounts_scan_summary', $lang, [
                'active' => $active,
                'logged_out' => $loggedOut,
                'errors' => $errors,
            ]);
            $this->showAccountsMonitorMenu($chatId, $userId, $lang, $messageId, $banner);
            return;
        }

        if ($data === 'acct:monitor_toggle') {
            $enabled = $this->accounts->toggleUserMonitor($userId);
            if ($enabled) {
                $startedWorker = $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
                if (!$startedWorker && !$this->jobs->canRunBackgroundWorkers()) {
                    $this->monitor->tickDueChecks(SessionMonitorService::CHECK_INTERVAL_SECONDS, $userId);
                }
            }
            $this->showAccountsMonitorMenu($chatId, $userId, $lang, $messageId);
            return;
        }

        if ($data === 'menu:extract') {
            $this->startExtract($chatId, $userId, $lang, $messageId);
            return;
        }

        if ($data === 'menu:add_members') {
            $this->startAddMembers($chatId, $userId, $lang, $messageId);
            return;
        }

        if ($data === 'menu:add_extracted') {
            $addable = $this->state->getExtractedListMembers($userId, true);
            $this->startAddMembers($chatId, $userId, $lang, $messageId, $addable !== []);
            return;
        }

        if ($data === 'menu:info') {
            $this->showInfo($chatId, $lang, $messageId);
            return;
        }

        if ($data === 'menu:lang') {
            $this->showLanguageMenu($chatId, $lang, $messageId);
            return;
        }

        if (str_starts_with($data, 'lang:set:')) {
            $newLang = substr($data, 9);
            $normalized = $this->translator->normalizeLanguage($newLang, $lang);
            $this->state->setUserLanguage($userId, $normalized);
            $msg = $this->translator->get('language_updated', $normalized, [
                'lang' => $this->translator->languageLabel($normalized),
            ]);
            $this->api->editMessageText($chatId, $messageId, $msg);
            $this->sendMainMenu($chatId, $userId, $normalized);
            return;
        }

        if (str_starts_with($data, 'extract:acct:')) {
            $idx = (int) substr($data, 13);
            $saved = $this->accounts->listAccounts($userId);
            if (!isset($saved[$idx])) {
                $this->startExtract($chatId, $userId, $lang, $messageId);
                return;
            }
            $this->state->setUserState($userId, 'extract', 'target', [
                'phone' => (string) $saved[$idx]['phone'],
            ]);
            $this->api->editMessageText(
                $chatId,
                $messageId,
                $this->translator->get('extract_prompt_target', $lang),
                InlineKeyboard::make([[InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')]])
            );
            return;
        }

        if (str_starts_with($data, 'add_members:acct_ext:') || str_starts_with($data, 'add_members:acct:')) {
            $useLastExtracted = str_starts_with($data, 'add_members:acct_ext:');
            $idx = (int) substr($data, $useLastExtracted ? 21 : 17);
            $saved = $this->accounts->listAccounts($userId);
            if (!isset($saved[$idx])) {
                $this->startAddMembers($chatId, $userId, $lang, $messageId, $useLastExtracted);
                return;
            }
            $this->state->setUserState($userId, 'add_members', 'target', [
                'phone' => (string) $saved[$idx]['phone'],
                'use_last_extracted' => $useLastExtracted,
            ]);
            $this->api->editMessageText(
                $chatId,
                $messageId,
                $this->translator->get('add_members_prompt_target', $lang),
                InlineKeyboard::make([[InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')]])
            );
            return;
        }

        if ($data === 'add_members:back_to_target') {
            $userState = $this->state->getUserState($userId);
            $stateData = is_array($userState['data'] ?? null) ? $userState['data'] : [];
            $phone = (string) ($stateData['phone'] ?? '');
            if ($phone === '') {
                $this->startAddMembers($chatId, $userId, $lang, $messageId);
                return;
            }
            $this->state->setUserState($userId, 'add_members', 'target', [
                'phone' => $phone,
                'use_last_extracted' => !empty($stateData['use_last_extracted']),
            ]);
            $this->api->editMessageText(
                $chatId,
                $messageId,
                $this->translator->get('add_members_prompt_target', $lang),
                InlineKeyboard::make([[InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')]])
            );
            return;
        }

        if ($data === 'add_members:back_to_notice') {
            $userState = $this->state->getUserState($userId);
            $stateData = is_array($userState['data'] ?? null) ? $userState['data'] : [];
            $target = (string) ($stateData['target'] ?? '');
            if ($target === '') {
                $this->startAddMembers($chatId, $userId, $lang, $messageId);
                return;
            }
            $this->state->setUserState($userId, 'add_members', 'admin_notice', $stateData);
            $this->showAddMembersAdminNotice($chatId, $lang, $target, $messageId);
            return;
        }

        if ($data === 'add_members:next_delay') {
            $userState = $this->state->getUserState($userId);
            $stateData = is_array($userState['data'] ?? null) ? $userState['data'] : [];
            if (($stateData['phone'] ?? '') === '' || ($stateData['target'] ?? '') === '') {
                $this->startAddMembers($chatId, $userId, $lang, $messageId);
                return;
            }
            $this->state->setUserState($userId, 'add_members', 'delay', $stateData);
            $this->api->editMessageText(
                $chatId,
                $messageId,
                $this->translator->get('add_members_prompt_delay', $lang),
                InlineKeyboard::make([
                    [
                        InlineKeyboard::button($this->translator->get('btn_back', $lang), 'add_members:back_to_notice'),
                        InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel'),
                    ],
                ])
            );
            return;
        }

        if ($data === 'add_members:confirm') {
            $userState = $this->state->getUserState($userId);
            $stateData = is_array($userState['data'] ?? null) ? $userState['data'] : [];
            $phone = (string) ($stateData['phone'] ?? '');
            $target = (string) ($stateData['target'] ?? '');
            $delay = (int) ($stateData['delay'] ?? 5);
            $useLastExtracted = !empty($stateData['use_last_extracted']);

            if ($phone === '' || $target === '') {
                $this->startAddMembers($chatId, $userId, $lang, $messageId);
                return;
            }

            // If triggered directly from "Add Extracted", run immediately with stored user_id + access_hash targets
            if ($useLastExtracted) {
                $members = $this->state->getExtractedListMembers($userId, true);
                if ($members !== []) {
                    $sessionPath = $this->accounts->sessionPath($userId, $phone);
                    $this->state->clearUserState($userId);
                    $this->jobs->dispatch([
                        'type' => 'add_members',
                        'chat_id' => $chatId,
                        'user_id' => $userId,
                        'lang' => $lang,
                        'session_path' => $sessionPath,
                        'target' => $target,
                        'delay' => $delay,
                        'members' => $members,
                        'progress_message_id' => $messageId,
                    ]);
                    return;
                }
            }

            $this->state->setUserState($userId, 'add_members', 'source', [
                'phone' => $phone,
                'target' => $target,
                'delay' => $delay,
            ]);

            $this->showAddMembersSourcePrompt($chatId, $userId, $lang, $target, $messageId);
            return;
        }

        if ($data === 'add_members:use_last_extracted') {
            $userState = $this->state->getUserState($userId);
            $stateData = is_array($userState['data'] ?? null) ? $userState['data'] : [];
            $phone = (string) ($stateData['phone'] ?? '');
            $target = (string) ($stateData['target'] ?? '');
            $delay = (int) ($stateData['delay'] ?? 5);

            if ($phone === '' || $target === '') {
                $this->startAddMembers($chatId, $userId, $lang, $messageId);
                return;
            }

            $members = $this->state->getExtractedListMembers($userId, true);
            if ($members === []) {
                $this->api->editMessageText(
                    $chatId,
                    $messageId,
                    $this->translator->get('add_members_no_extracted', $lang),
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')],
                    ])
                );
                return;
            }

            $sessionPath = $this->accounts->sessionPath($userId, $phone);
            $this->state->clearUserState($userId);

            $this->jobs->dispatch([
                'type' => 'add_members',
                'chat_id' => $chatId,
                'user_id' => $userId,
                'lang' => $lang,
                'session_path' => $sessionPath,
                'target' => $target,
                'delay' => $delay,
                'members' => $members,
                'progress_message_id' => $messageId,
            ]);
        }
    }

    /** @param array<string, mixed> $message */
    public function handleStatefulMessage(array $message, array $userState, int $userId, int $chatId, string $lang): void
    {
        $flow = (string) ($userState['flow'] ?? '');
        $step = (string) ($userState['step'] ?? '');
        $data = is_array($userState['data'] ?? null) ? $userState['data'] : [];
        $text = trim((string) ($message['text'] ?? ''));

        if ($flow === 'add_account') {
            $this->handleAddAccountInput($step, $data, $text, $userId, $chatId, $lang);
            return;
        }

        if ($flow === 'extract' && $step === 'target') {
            $this->handleExtractTargetInput($data, $text, $userId, $chatId, $lang);
            return;
        }

        if ($flow === 'add_members') {
            $this->handleAddMembersInput($step, $data, $message, $text, $userId, $chatId, $lang);
        }
    }

    /** @param array<string, mixed> $data */
    private function handleAddAccountInput(
        string $step,
        array $data,
        string $text,
        int $userId,
        int $chatId,
        string $lang
    ): void {
        if ($step === 'phone') {
            if (!AccountRepository::isValidPhone($text)) {
                $this->api->sendMessage($chatId, $this->translator->get('add_account_invalid_phone', $lang));
                return;
            }

            $phone = AccountRepository::sanitizePhone($text);
            $existing = $this->accounts->getAccount($userId, $phone);
            if ($existing !== null && !in_array((string) ($existing['status'] ?? 'active'), ['logged_out', 'disconnected'], true)) {
                $this->state->clearUserState($userId);
                $this->api->sendMessage($chatId, $this->translator->get('add_account_already_exists', $lang));
                $this->sendMainMenu($chatId, $userId, $lang);
                return;
            }

            $this->api->sendMessage($chatId, $this->translator->get('add_account_sending_code', $lang));

            try {
                $sessionPath = $this->accounts->sessionPath($userId, $phone);
                $res = $this->mtproto->startPhoneLogin($sessionPath, $phone);

                if (($res['status'] ?? '') === 'authorized') {
                    $label = (string) ($res['label'] ?? $phone);
                    $username = isset($res['username']) ? (string) $res['username'] : null;
                    $this->accounts->addOrUpdateAccount($userId, $phone, $label, $username);
                    $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
                    $this->state->clearUserState($userId);
                    $this->api->sendMessage(
                        $chatId,
                        $this->translator->get('add_account_success', $lang, ['phone' => $phone, 'label' => $label])
                    );
                    $this->sendMainMenu($chatId, $userId, $lang);
                    return;
                }

                $this->state->setUserState($userId, 'add_account', 'code', ['phone' => $phone]);
                $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('add_account_prompt_code', $lang),
                    InlineKeyboard::make([[InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')]])
                );
            } catch (Throwable $e) {
                $this->state->clearUserState($userId);
                $this->api->sendMessage($chatId, $this->translator->get('add_account_error', $lang, [
                    'error' => ErrorSanitizer::forUser($e, 'add_account_phone'),
                ]));
            }
            return;
        }

        if ($step === 'code') {
            $phone = (string) ($data['phone'] ?? '');
            $cleanCode = preg_replace('/[^0-9]/', '', $text) ?? '';
            if ($cleanCode === '') {
                $this->api->sendMessage($chatId, $this->translator->get('add_account_invalid_code', $lang));
                return;
            }

            try {
                $sessionPath = $this->accounts->sessionPath($userId, $phone);
                $res = $this->mtproto->submitPhoneCode($sessionPath, $cleanCode);

                if (($res['status'] ?? '') === '2fa_required') {
                    $this->state->setUserState($userId, 'add_account', '2fa', ['phone' => $phone]);
                    $this->api->sendMessage(
                        $chatId,
                        $this->translator->get('add_account_prompt_2fa', $lang),
                        InlineKeyboard::make([[InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')]])
                    );
                    return;
                }

                $label = (string) ($res['label'] ?? $phone);
                $username = isset($res['username']) ? (string) $res['username'] : null;
                $this->accounts->addOrUpdateAccount($userId, $phone, $label, $username);
                $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
                $this->state->clearUserState($userId);
                $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('add_account_success', $lang, ['phone' => $phone, 'label' => $label])
                );
                $this->sendMainMenu($chatId, $userId, $lang);
            } catch (Throwable $e) {
                $this->api->sendMessage($chatId, $this->translator->get('add_account_error', $lang, [
                    'error' => ErrorSanitizer::forUser($e, 'add_account_code'),
                ]));
            }
            return;
        }

        if ($step === '2fa') {
            $phone = (string) ($data['phone'] ?? '');
            if ($text === '') {
                $this->api->sendMessage($chatId, $this->translator->get('add_account_invalid_2fa', $lang));
                return;
            }

            try {
                $sessionPath = $this->accounts->sessionPath($userId, $phone);
                $res = $this->mtproto->submitTwoFactorPassword($sessionPath, $text);
                $label = (string) ($res['label'] ?? $phone);
                $username = isset($res['username']) ? (string) $res['username'] : null;
                $this->accounts->addOrUpdateAccount($userId, $phone, $label, $username);
                $this->jobs->ensureSessionMonitorRunning($userId, $chatId, $lang);
                $this->state->clearUserState($userId);
                $this->api->sendMessage(
                    $chatId,
                    $this->translator->get('add_account_success', $lang, ['phone' => $phone, 'label' => $label])
                );
                $this->sendMainMenu($chatId, $userId, $lang);
            } catch (Throwable $e) {
                error_log('[TelegramAdderBot:add_account_2fa] ' . $e->getMessage());
                $this->api->sendMessage($chatId, $this->translator->get('add_account_invalid_2fa', $lang));
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function handleExtractTargetInput(array $data, string $text, int $userId, int $chatId, string $lang): void
    {
        $phone = (string) ($data['phone'] ?? '');
        if ($text === '' || $phone === '') {
            $this->api->sendMessage($chatId, $this->translator->get('extract_invalid_target', $lang));
            return;
        }

        $sessionPath = $this->accounts->sessionPath($userId, $phone);
        $this->state->clearUserState($userId);

        $this->jobs->dispatch([
            'type' => 'extract',
            'chat_id' => $chatId,
            'user_id' => $userId,
            'lang' => $lang,
            'session_path' => $sessionPath,
            'target' => $text,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $message
     */
    private function handleAddMembersInput(
        string $step,
        array $data,
        array $message,
        string $text,
        int $userId,
        int $chatId,
        string $lang
    ): void {
        if ($step === 'target') {
            $target = $this->forceSub->normalizeChannelInput($text);
            if ($target === '') {
                $this->api->sendMessage($chatId, $this->translator->get('extract_invalid_target', $lang));
                return;
            }

            $data['target'] = $target;
            $this->state->setUserState($userId, 'add_members', 'admin_notice', $data);
            $this->showAddMembersAdminNotice($chatId, $lang, $target);
            return;
        }

        if ($step === 'delay') {
            if (!preg_match('/^\d+$/', $text)) {
                $this->api->sendMessage($chatId, $this->translator->get('add_members_invalid_delay', $lang));
                return;
            }
            $delay = (int) $text;
            if ($delay < 0 || $delay > 3600) {
                $this->api->sendMessage($chatId, $this->translator->get('add_members_invalid_delay', $lang));
                return;
            }

            $data['delay'] = $delay;
            $this->state->setUserState($userId, 'add_members', 'ready_confirm', $data);

            $summary = $this->translator->get('add_members_confirm_summary', $lang, [
                'phone' => (string) ($data['phone'] ?? ''),
                'target' => (string) ($data['target'] ?? ''),
                'delay' => $delay,
            ]);

            $this->api->sendMessage(
                $chatId,
                $summary,
                InlineKeyboard::make([
                    [
                        InlineKeyboard::button($this->translator->get('btn_confirm', $lang), 'add_members:confirm'),
                    ],
                    [
                        InlineKeyboard::button($this->translator->get('btn_back', $lang), 'add_members:next_delay'),
                        InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel'),
                    ],
                ])
            );
            return;
        }

        if ($step === 'source') {
            $phone = (string) ($data['phone'] ?? '');
            $target = (string) ($data['target'] ?? '');
            $delay = (int) ($data['delay'] ?? 5);
            if ($phone === '' || $target === '') {
                $this->state->clearUserState($userId);
                $this->startAddMembers($chatId, $userId, $lang);
                return;
            }

            $sessionPath = $this->accounts->sessionPath($userId, $phone);

            if (isset($message['document']['file_id'])) {
                $fileSize = (int) ($message['document']['file_size'] ?? 0);
                if ($fileSize > self::MAX_CSV_BYTES) {
                    $this->api->sendMessage($chatId, $this->translator->get('add_members_invalid_csv', $lang));
                    return;
                }

                try {
                    $csvContent = $this->api->downloadFile((string) $message['document']['file_id']);
                    $memberRefs = $this->csvExport->parseIdsFromCsvContent($csvContent, true);
                } catch (Throwable $e) {
                    error_log('[TelegramAdderBot:csv_upload] ' . $e->getMessage());
                    $memberRefs = [];
                }

                if ($memberRefs === []) {
                    $this->api->sendMessage($chatId, $this->translator->get('add_members_invalid_csv', $lang));
                    return;
                }

                $this->state->clearUserState($userId);
                $this->jobs->dispatch([
                    'type' => 'add_members',
                    'chat_id' => $chatId,
                    'user_id' => $userId,
                    'lang' => $lang,
                    'session_path' => $sessionPath,
                    'target' => $target,
                    'delay' => $delay,
                    'members' => $memberRefs,
                ]);
                return;
            }

            if ($text !== '') {
                if (!$this->isValidTargetReference($text)) {
                    $this->api->sendMessage($chatId, $this->translator->get('extract_invalid_target', $lang));
                    return;
                }
                $this->state->clearUserState($userId);
                $this->jobs->dispatch([
                    'type' => 'add_members',
                    'chat_id' => $chatId,
                    'user_id' => $userId,
                    'lang' => $lang,
                    'session_path' => $sessionPath,
                    'target' => $target,
                    'delay' => $delay,
                    'source_target' => $text,
                ]);
                return;
            }

            $this->api->sendMessage($chatId, $this->translator->get('add_members_invalid_csv', $lang));
        }
    }

    private function showAddMembersSourcePrompt(
        int $chatId,
        int $userId,
        string $lang,
        string $target,
        ?int $editMessageId = null
    ): void {
        $rows = [];
        $addable = $this->state->getExtractedListMembers($userId, true);
        if ($addable !== []) {
            $rows[] = [
                InlineKeyboard::button(
                    $this->translator->get('btn_use_last_extracted', $lang, ['count' => count($addable)]),
                    'add_members:use_last_extracted'
                ),
            ];
        }
        $rows[] = [InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'flow:cancel')];

        $text = $this->translator->get('add_members_prompt_source', $lang, ['target' => $target]);
        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    private function isValidTargetReference(string $input): bool
    {
        $clean = trim($input);
        if ($clean === '') {
            return false;
        }
        return preg_match('/^-?\d+$/', $clean) === 1
            || preg_match('/^@[A-Za-z0-9_]{3,}$/', $clean) === 1
            || preg_match('/^[A-Za-z][A-Za-z0-9_]{2,}$/', $clean) === 1
            || preg_match('#^(?:https?://)?(?:t|telegram)\.me/(?:\+[A-Za-z0-9_-]+|joinchat/[A-Za-z0-9_-]+|[A-Za-z0-9_]{3,})/?(?:\?.*)?$#i', $clean) === 1;
    }

    private function showAddMembersAdminNotice(
        int $chatId,
        string $lang,
        string $target,
        ?int $editMessageId = null
    ): void {
        $text = $this->translator->get('add_members_admin_notice', $lang, ['target' => $target]);
        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('btn_back', $lang), 'add_members:back_to_target'),
                InlineKeyboard::button($this->translator->get('btn_next', $lang), 'add_members:next_delay'),
            ],
        ]);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    private function sendNoAccountsMessage(int $chatId, string $lang, ?int $editMessageId = null): void
    {
        $text = $this->translator->get('no_saved_accounts', $lang);
        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('btn_add_account', $lang), 'menu:add_account'),
                InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
            ],
        ]);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }
    }

    private function ensureMtprotoReady(int $chatId, string $lang, ?int $editMessageId = null): bool
    {
        $errorKey = null;
        if (!$this->config->hasMtprotoCredentials()) {
            $errorKey = 'mtproto_missing_credentials';
        } elseif (!$this->mtproto->isAvailable()) {
            $errorKey = 'mtproto_missing_library';
        }

        if ($errorKey === null) {
            return true;
        }

        $text = $this->translator->get($errorKey, $lang);
        $markup = InlineKeyboard::make([
            [InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home')],
        ]);

        if ($editMessageId !== null) {
            $this->api->editMessageText($chatId, $editMessageId, $text, $markup);
        } else {
            $this->api->sendMessage($chatId, $text, $markup);
        }

        return false;
    }
}
