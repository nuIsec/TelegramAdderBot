<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config\Config;
use App\Localization\Translator;
use App\Services\ErrorSanitizer;
use App\Services\ForceSubscribeService;
use App\Storage\AccountRepository;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Admin Panel handler strictly restricted to user IDs listed in ADMIN_IDS (.env).
 * Provides:
 * - Force Subscribe management (enforcing bot membership/admin status in each channel)
 * - Default Language selector (en, ar, es, ru, zh)
 * - Bot Statistics, Maintenance toggle, and Broadcast notice
 */
final class AdminFlowHandler
{
    public function __construct(
        private readonly Config $config,
        private readonly BotApiClient $api,
        private readonly BotStateRepository $state,
        private readonly AccountRepository $accounts,
        private readonly Translator $translator,
        private readonly ForceSubscribeService $forceSub,
    ) {
    }

    public function showAdminHome(int $chatId, int $userId, string $lang, ?int $editMessageId = null): void
    {
        if (!$this->config->isAdmin($userId)) {
            $this->sendOrEditScreen($chatId, $editMessageId, $this->translator->get('admin_denied', $lang));
            return;
        }

        $defaultLang = $this->state->getDefaultLanguage();
        $maintenance = $this->state->isMaintenanceMode()
            ? $this->translator->get('admin_status_on', $lang)
            : $this->translator->get('admin_status_off', $lang);
        $channelsCount = count($this->state->getForceSubChannels());

        $text = $this->translator->get('admin_title', $lang, [
            'lang' => $this->translator->languageLabel($defaultLang),
            'maintenance' => $maintenance,
            'channels' => $channelsCount,
        ]);

        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('admin_btn_force_sub', $lang), 'admin:fs'),
                InlineKeyboard::button($this->translator->get('admin_btn_default_lang', $lang), 'admin:lang'),
            ],
            [
                InlineKeyboard::button($this->translator->get('admin_btn_stats', $lang), 'admin:stats'),
                InlineKeyboard::button($this->translator->get('admin_btn_maintenance', $lang), 'admin:maintenance'),
            ],
            [
                InlineKeyboard::button($this->translator->get('admin_btn_broadcast', $lang), 'admin:broadcast'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_main_menu', $lang), 'menu:home'),
            ],
        ]);

        $this->sendOrEditScreen($chatId, $editMessageId, $text, $markup);
    }

    /**
     * @return bool True if callback query was already answered within this method.
     */
    public function handleCallback(string $callbackId, string $data, int $userId, int $chatId, int $messageId, string $lang): bool
    {
        if (!$this->config->isAdmin($userId)) {
            $this->api->answerCallbackQuery($callbackId, $this->translator->get('admin_denied', $lang), true);
            return true;
        }

        if ($data === 'admin:home') {
            $this->state->clearUserState($userId);
            $this->showAdminHome($chatId, $userId, $lang, $messageId);
            return false;
        }

        if ($data === 'admin:fs') {
            $this->state->clearUserState($userId);
            $this->showForceSubMenu($chatId, $lang, $messageId);
            return false;
        }

        if ($data === 'admin:fs_add') {
            $this->state->setUserState($userId, 'admin', 'fs_add');
            $this->sendOrEditScreen(
                $chatId,
                $messageId,
                $this->translator->get('admin_fs_prompt_add', $lang),
                InlineKeyboard::make([
                    [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:fs')],
                ])
            );
            return false;
        }

        if ($data === 'admin:fs_remove') {
            $channels = $this->state->getForceSubChannels();
            if ($channels === []) {
                $this->showForceSubMenu($chatId, $lang, $messageId);
                return false;
            }
            $rows = [];
            foreach ($channels as $ch) {
                $label = (string) ($ch['title'] ?? $ch['username'] ?? $ch['id']);
                $rows[] = [InlineKeyboard::button('📢 ' . $label, 'admin:fs_del:' . $ch['id'])];
            }
            $rows[] = [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:fs')];

            $this->sendOrEditScreen(
                $chatId,
                $messageId,
                $this->translator->get('admin_fs_choose_remove', $lang),
                InlineKeyboard::make($rows)
            );
            return false;
        }

        if (str_starts_with($data, 'admin:fs_del:')) {
            $channelId = substr($data, 13);
            $this->state->removeForceSubChannel($channelId);
            $this->api->answerCallbackQuery($callbackId, $this->translator->get('admin_fs_removed', $lang));
            $this->showForceSubMenu($chatId, $lang, $messageId);
            return true;
        }

        if ($data === 'admin:lang') {
            $this->showDefaultLangMenu($chatId, $lang, $messageId);
            return false;
        }

        if (str_starts_with($data, 'admin:set_lang:')) {
            $selected = substr($data, 15);
            $normalized = $this->translator->normalizeLanguage($selected);
            $this->state->setDefaultLanguage($normalized);
            $this->api->answerCallbackQuery(
                $callbackId,
                $this->translator->get('admin_default_lang_updated', $lang, [
                    'lang' => $this->translator->languageLabel($normalized),
                ])
            );
            $this->showDefaultLangMenu($chatId, $lang, $messageId);
            return true;
        }

        if ($data === 'admin:stats') {
            $usersCount = count($this->state->getAllUsers());
            $accountsCount = $this->accounts->countAllAccounts();
            $channelsCount = count($this->state->getForceSubChannels());
            $defaultLang = $this->translator->languageLabel($this->state->getDefaultLanguage());
            $maintenance = $this->state->isMaintenanceMode()
                ? $this->translator->get('admin_status_on', $lang)
                : $this->translator->get('admin_status_off', $lang);

            $text = $this->translator->get('admin_stats_text', $lang, [
                'users' => $usersCount,
                'accounts' => $accountsCount,
                'channels' => $channelsCount,
                'lang' => $defaultLang,
                'maintenance' => $maintenance,
            ]);

            $this->sendOrEditScreen(
                $chatId,
                $messageId,
                $text,
                InlineKeyboard::make([
                    [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:home')],
                ])
            );
            return false;
        }

        if ($data === 'admin:maintenance') {
            $enabled = $this->state->toggleMaintenanceMode();
            $stateText = $enabled
                ? $this->translator->get('admin_status_on', $lang)
                : $this->translator->get('admin_status_off', $lang);
            $this->api->answerCallbackQuery(
                $callbackId,
                $this->translator->get('admin_maintenance_toggled', $lang, ['state' => $stateText])
            );
            $this->showAdminHome($chatId, $userId, $lang, $messageId);
            return true;
        }

        if ($data === 'admin:broadcast') {
            $this->state->setUserState($userId, 'admin', 'broadcast_text');
            $this->sendOrEditScreen(
                $chatId,
                $messageId,
                $this->translator->get('admin_broadcast_prompt', $lang),
                InlineKeyboard::make([
                    [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:home')],
                ])
            );
            return false;
        }

        if ($data === 'admin:broadcast_confirm') {
            @set_time_limit(0);
            $userState = $this->state->getUserState($userId);
            $broadcastText = (string) ($userState['data']['message'] ?? '');
            $this->state->clearUserState($userId);

            if ($broadcastText === '') {
                $this->showAdminHome($chatId, $userId, $lang, $messageId);
                return false;
            }

            $users = $this->state->getAllUsers();
            $sent = 0;
            $failed = 0;
            foreach ($users as $targetUser) {
                $targetId = (int) ($targetUser['id'] ?? 0);
                if ($targetId === 0) {
                    continue;
                }
                try {
                    $this->api->sendMessage($targetId, $broadcastText);
                    $sent++;
                } catch (Throwable $e) {
                    $failed++;
                }
            }

            $doneText = $this->translator->get('admin_broadcast_done', $lang, [
                'sent' => $sent,
                'failed' => $failed,
            ]);
            $markup = InlineKeyboard::make([
                [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:home')],
            ]);

            $this->sendOrEditScreen($chatId, $messageId, $doneText, $markup);
        }

        return false;
    }

    public function handleStatefulMessage(array $userState, int $userId, int $chatId, string $text, string $lang): void
    {
        if (!$this->config->isAdmin($userId)) {
            $this->state->clearUserState($userId);
            $this->sendOrEditScreen($chatId, null, $this->translator->get('admin_denied', $lang));
            return;
        }

        $step = (string) ($userState['step'] ?? '');

        if ($step === 'fs_add') {
            $res = $this->forceSub->validateAndBuildChannel($text);
            if (empty($res['ok'])) {
                $reason = (string) ($res['reason'] ?? 'api_error');
                if ($reason === 'bot_not_in_channel') {
                    $msg = $this->translator->get('admin_fs_bot_not_in_channel', $lang, ['channel' => $text]);
                } else {
                    $errDetail = (string) ($res['error'] ?? 'Invalid channel');
                    if (str_contains(strtolower($errDetail), 'sqlstate') || str_contains(strtolower($errDetail), 'pdo')) {
                        $errDetail = ErrorSanitizer::forUser(new \RuntimeException($errDetail), 'admin_fs_add');
                    }
                    $msg = $this->translator->get('admin_fs_check_error', $lang, [
                        'channel' => $text,
                        'error' => $errDetail,
                    ]);
                }
                $this->sendOrEditScreen(
                    $chatId,
                    null,
                    $msg,
                    InlineKeyboard::make([
                        [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:fs')],
                    ])
                );
                return;
            }

            /** @var array<string, mixed> $channel */
            $channel = $res['channel'];
            $added = $this->state->addForceSubChannel($channel);
            $this->state->clearUserState($userId);

            $label = (string) ($channel['title'] ?? $channel['username'] ?? $channel['id']);
            if (!$added) {
                $banner = $this->translator->get('admin_fs_already_added', $lang);
            } else {
                $banner = $this->translator->get('admin_fs_added', $lang, ['channel' => $label]);
                if (($res['warning'] ?? '') === 'bot_not_admin') {
                    $banner .= "\n\n" . $this->translator->get('admin_fs_bot_not_admin_warn', $lang, ['channel' => $label]);
                }
            }

            $this->showForceSubMenu($chatId, $lang, null, $banner);
            return;
        }

        if ($step === 'broadcast_text') {
            if ($text === '') {
                return;
            }
            $this->state->setUserState($userId, 'admin', 'broadcast_confirm', ['message' => $text]);
            $count = count($this->state->getAllUsers());
            $preview = $this->translator->get('admin_broadcast_confirm', $lang, [
                'message' => $text,
                'count' => $count,
            ]);
            $this->sendOrEditScreen(
                $chatId,
                null,
                $preview,
                InlineKeyboard::make([
                    [
                        InlineKeyboard::button($this->translator->get('btn_confirm', $lang), 'admin:broadcast_confirm'),
                        InlineKeyboard::button($this->translator->get('btn_cancel', $lang), 'admin:home'),
                    ],
                ])
            );
        }
    }

    private function showForceSubMenu(
        int $chatId,
        string $lang,
        ?int $editMessageId = null,
        ?string $banner = null
    ): void {
        $channels = $this->state->getForceSubChannels();
        if ($channels === []) {
            $list = $this->translator->get('admin_fs_empty', $lang);
        } else {
            $lines = [];
            foreach ($channels as $idx => $ch) {
                $handle = !empty($ch['username']) ? '@' . $ch['username'] : (string) $ch['id'];
                $lines[] = ($idx + 1) . '. ' . ($ch['title'] ?? $handle) . " ({$handle})";
            }
            $list = implode("\n", $lines);
        }

        $text = $this->translator->get('admin_fs_menu', $lang, [
            'count' => count($channels),
            'list' => $list,
        ]);
        if ($banner !== null && $banner !== '') {
            $text = $banner . "\n\n" . $text;
        }

        $markup = InlineKeyboard::make([
            [
                InlineKeyboard::button($this->translator->get('admin_btn_fs_add', $lang), 'admin:fs_add'),
                InlineKeyboard::button($this->translator->get('admin_btn_fs_remove', $lang), 'admin:fs_remove'),
            ],
            [
                InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:home'),
            ],
        ]);

        $this->sendOrEditScreen($chatId, $editMessageId, $text, $markup);
    }

    private function showDefaultLangMenu(int $chatId, string $lang, ?int $editMessageId = null): void
    {
        $currentDefault = $this->state->getDefaultLanguage();
        $flags = [
            'en' => '🇺🇸',
            'ar' => '🇸🇦',
            'es' => '🇪🇸',
            'ru' => '🇷🇺',
            'zh' => '🇨🇳',
        ];
        $btn = function (string $code) use ($currentDefault, $flags): array {
            $label = $this->translator->languageLabel($code);
            $prefix = $currentDefault === $code ? '✅ ' : ($flags[$code] ?? '🌐') . ' ';
            return InlineKeyboard::button($prefix . $label, 'admin:set_lang:' . $code);
        };

        $markup = InlineKeyboard::make([
            [$btn('en'), $btn('ar')],
            [$btn('es'), $btn('ru')],
            [$btn('zh')],
            [InlineKeyboard::button($this->translator->get('btn_back', $lang), 'admin:home')],
        ]);

        $text = $this->translator->get('admin_default_lang_prompt', $lang);

        $this->sendOrEditScreen($chatId, $editMessageId, $text, $markup);
    }

    /** @param array<string, mixed>|null $replyMarkup */
    private function sendOrEditScreen(
        int $chatId,
        ?int $editMessageId,
        string $text,
        ?array $replyMarkup = null
    ): int {
        if ($editMessageId !== null && $editMessageId > 0) {
            try {
                $this->api->editMessageText($chatId, $editMessageId, $text, $replyMarkup, null, true);
                $this->state->deleteTrackedBotMessages($this->api, $chatId, $editMessageId);
                $this->state->addTrackedBotMessage($chatId, $editMessageId);
                return $editMessageId;
            } catch (Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'message is not modified')) {
                    $this->state->addTrackedBotMessage($chatId, $editMessageId);
                    return $editMessageId;
                }
            }
        }

        $sent = $this->api->sendMessage($chatId, $text, $replyMarkup);
        $newId = (int) ($sent['result']['message_id'] ?? 0);
        $this->state->deleteTrackedBotMessages($this->api, $chatId, $newId > 0 ? $newId : null);
        if ($newId > 0) {
            $this->state->addTrackedBotMessage($chatId, $newId);
        }
        return $newId;
    }
}
