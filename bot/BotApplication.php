<?php

declare(strict_types=1);

namespace App;

use App\Config\Config;
use App\Handlers\AdminFlowHandler;
use App\Handlers\UserFlowHandler;
use App\Localization\Translator;
use App\Services\ForceSubscribeService;
use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use App\Telegram\InlineKeyboard;
use Throwable;

/**
 * Central update router for Telegram Bot API webhook and long-polling updates.
 * Enforces maintenance mode, Force Subscribe checks, command dispatch (including /unlink_N),
 * inline callback routing, tracked-message cleanup, and multi-step conversation states.
 */
final class BotApplication
{
    public function __construct(
        private readonly Config $config,
        private readonly BotApiClient $api,
        private readonly BotStateRepository $state,
        private readonly Translator $translator,
        private readonly ForceSubscribeService $forceSub,
        private readonly UserFlowHandler $userFlow,
        private readonly AdminFlowHandler $adminFlow,
    ) {
    }

    /** @param array<string, mixed> $update */
    public function handleUpdate(array $update): void
    {
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $this->handleCallbackQuery($update['callback_query']);
            return;
        }

        if (isset($update['message']) && is_array($update['message'])) {
            $this->handleMessage($update['message']);
        }
    }

    /** @param array<string, mixed> $callback */
    private function handleCallbackQuery(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $from = is_array($callback['from'] ?? null) ? $callback['from'] : [];
        $userId = (int) ($from['id'] ?? 0);
        $message = is_array($callback['message'] ?? null) ? $callback['message'] : [];
        $chatId = (int) ($message['chat']['id'] ?? $userId);
        $messageId = (int) ($message['message_id'] ?? 0);
        $data = (string) ($callback['data'] ?? '');

        if ($userId === 0 || $chatId === 0) {
            return;
        }

        $userRecord = $this->state->touchUser(
            $userId,
            isset($from['username']) ? (string) $from['username'] : null,
            (string) ($from['first_name'] ?? '')
        );
        $lang = (string) $userRecord['language'];
        $isAdmin = $this->config->isAdmin($userId);

        if (!$isAdmin && $this->state->isMaintenanceMode()) {
            $this->api->answerCallbackQuery($callbackId, $this->translator->get('maintenance_active', $lang), true);
            return;
        }

        if ($data === 'fs:check') {
            $missing = $this->forceSub->getMissingSubscriptions($userId);
            if ($missing !== []) {
                $this->api->answerCallbackQuery($callbackId, $this->translator->get('force_sub_not_joined', $lang), true);
                return;
            }
            $this->api->answerCallbackQuery($callbackId, $this->translator->get('force_sub_verified', $lang));
            $this->userFlow->sendMainMenu($chatId, $userId, $lang, $messageId > 0 ? $messageId : null);
            return;
        }

        if (str_starts_with($data, 'admin:')) {
            $answered = $this->adminFlow->handleCallback($callbackId, $data, $userId, $chatId, $messageId, $lang);
            if (!$answered) {
                $this->api->answerCallbackQuery($callbackId);
            }
            return;
        }

        if (!$isAdmin && !str_starts_with($data, 'lang:set:') && $data !== 'menu:lang') {
            $missing = $this->forceSub->getMissingSubscriptions($userId);
            if ($missing !== []) {
                $this->api->answerCallbackQuery($callbackId);
                $this->sendForceSubscribePrompt($chatId, $lang, $missing, $messageId > 0 ? $messageId : null);
                return;
            }
        }

        if (!str_starts_with($data, 'lang:set:') && $data !== 'menu:lang' && $data !== 'menu:add_account' && !str_starts_with($data, 'add_ctrl:')) {
            $this->userFlow->ensureBackgroundMonitor($userId, $chatId, $lang);
        }
        $this->api->answerCallbackQuery($callbackId);
        $this->userFlow->handleCallback($callback, $data, $userId, $chatId, $messageId, $lang);
    }

    /** @param array<string, mixed> $message */
    private function handleMessage(array $message): void
    {
        $chatType = (string) ($message['chat']['type'] ?? '');
        if ($chatType !== 'private') {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $userId = (int) ($from['id'] ?? 0);
        $chatId = (int) ($message['chat']['id'] ?? 0);
        if ($userId === 0 || $chatId === 0) {
            return;
        }

        $userRecord = $this->state->touchUser(
            $userId,
            isset($from['username']) ? (string) $from['username'] : null,
            (string) ($from['first_name'] ?? '')
        );
        $lang = (string) $userRecord['language'];
        $isAdmin = $this->config->isAdmin($userId);

        if (!$isAdmin && $this->state->isMaintenanceMode()) {
            $sent = $this->api->sendMessage($chatId, $this->translator->get('maintenance_active', $lang));
            $newId = (int) ($sent['result']['message_id'] ?? 0);
            $this->state->deleteTrackedBotMessages($this->api, $chatId, $newId > 0 ? $newId : null);
            if ($newId > 0) {
                $this->state->addTrackedBotMessage($chatId, $newId);
            }
            return;
        }

        $text = trim((string) ($message['text'] ?? ''));
        $command = $this->extractCommand($text);

        if ($command === '/admin') {
            $this->state->clearUserState($userId);
            $this->adminFlow->showAdminHome($chatId, $userId, $lang);
            return;
        }

        if ($command === '/lang') {
            $this->state->clearUserState($userId);
            $this->userFlow->showLanguageMenu($chatId, $lang);
            return;
        }

        if (!$isAdmin) {
            $missing = $this->forceSub->getMissingSubscriptions($userId);
            if ($missing !== []) {
                $this->sendForceSubscribePrompt($chatId, $lang, $missing);
                return;
            }
        }

        $userState = $command === null ? $this->state->getUserState($userId) : null;
        $inAddAccountFlow = $userState !== null && ($userState['flow'] ?? '') === 'add_account';

        if (!$inAddAccountFlow) {
            $this->userFlow->ensureBackgroundMonitor($userId, $chatId, $lang);
        }

        if ($command !== null) {
            $this->state->clearUserState($userId);

            if (preg_match('/^\/(?:unlink|detach|logout)_(\d+)$/', $command, $m)) {
                $this->userFlow->unlinkAccountByIndex($chatId, $userId, $lang, (int) $m[1]);
                return;
            }

            match ($command) {
                '/start' => $this->userFlow->sendMainMenu($chatId, $userId, $lang),
                '/help', '/info' => $this->userFlow->showInfo($chatId, $lang),
                '/addaccount' => $this->userFlow->startAddAccount($chatId, $userId, $lang),
                '/accounts', '/scan', '/unlink', '/detach', '/logout' => $this->userFlow->showAccountsMonitorMenu($chatId, $userId, $lang),
                '/extract' => $this->userFlow->startExtract($chatId, $userId, $lang),
                '/addmembers' => $this->userFlow->startAddMembers($chatId, $userId, $lang),
                '/logs' => $this->userFlow->showUserLogs($chatId, $userId, $lang),
                '/cancel' => $this->userFlow->sendMainMenu($chatId, $userId, $lang),
                default => $this->userFlow->sendMainMenu($chatId, $userId, $lang),
            };
            return;
        }

        if ($userState !== null) {
            if (($userState['flow'] ?? '') === 'admin') {
                $this->adminFlow->handleStatefulMessage($userState, $userId, $chatId, $text, $lang);
                return;
            }
            $this->userFlow->handleStatefulMessage($message, $userState, $userId, $chatId, $lang);
            return;
        }

        $this->userFlow->sendMainMenu($chatId, $userId, $lang);
    }

    /**
     * @param array<int, array<string, mixed>> $missingChannels
     */
    private function sendForceSubscribePrompt(
        int $chatId,
        string $lang,
        array $missingChannels,
        ?int $editMessageId = null
    ): void {
        $rows = [];
        foreach ($missingChannels as $ch) {
            $title = (string) ($ch['title'] ?? $ch['username'] ?? $ch['id']);
            $url = (string) ($ch['invite_link'] ?? '');
            if ($url === '' && !empty($ch['username'])) {
                $url = 'https://t.me/' . ltrim((string) $ch['username'], '@');
            }
            if ($url !== '') {
                $rows[] = [InlineKeyboard::urlButton('📢 ' . $title, $url)];
            }
        }
        $rows[] = [InlineKeyboard::button($this->translator->get('btn_check_sub', $lang), 'fs:check')];

        $text = $this->translator->get('force_sub_required', $lang);
        $markup = InlineKeyboard::make($rows);

        if ($editMessageId !== null && $editMessageId > 0) {
            try {
                $this->api->editMessageText($chatId, $editMessageId, $text, $markup, null, true);
                $this->state->deleteTrackedBotMessages($this->api, $chatId, $editMessageId);
                $this->state->addTrackedBotMessage($chatId, $editMessageId);
                return;
            } catch (Throwable $e) {
                if (str_contains(strtolower($e->getMessage()), 'message is not modified')) {
                    $this->state->addTrackedBotMessage($chatId, $editMessageId);
                    return;
                }
            }
        }

        $sent = $this->api->sendMessage($chatId, $text, $markup);
        $newId = (int) ($sent['result']['message_id'] ?? 0);
        $this->state->deleteTrackedBotMessages($this->api, $chatId, $newId > 0 ? $newId : null);
        if ($newId > 0) {
            $this->state->addTrackedBotMessage($chatId, $newId);
        }
    }

    private function extractCommand(string $text): ?string
    {
        if ($text === '' || !str_starts_with($text, '/')) {
            return null;
        }
        $firstToken = strtok($text, " \t\r\n");
        if ($firstToken === false) {
            return null;
        }
        $atPos = strpos($firstToken, '@');
        if ($atPos !== false) {
            $firstToken = substr($firstToken, 0, $atPos);
        }
        return strtolower($firstToken);
    }
}
