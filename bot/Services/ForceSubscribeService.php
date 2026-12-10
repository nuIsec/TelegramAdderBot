<?php

declare(strict_types=1);

namespace App\Services;

use App\Storage\BotStateRepository;
use App\Telegram\BotApiClient;
use Throwable;

/**
 * Handles Force Subscribe validation:
 * 1. On Admin addition: enforces that the bot itself is a member/admin of the channel.
 * 2. On User requests: checks whether the user is subscribed to all configured channels.
 */
final class ForceSubscribeService
{
    public function __construct(
        private readonly BotApiClient $api,
        private readonly BotStateRepository $state,
    ) {
    }

    /**
     * Normalizes a channel input (@username, https://t.me/username, or -100... numeric ID).
     */
    public function normalizeChannelInput(string $input): string
    {
        $clean = trim($input);
        if (preg_match('#^(?:https?://)?(?:t|telegram)\.me/([A-Za-z0-9_]{3,})/?$#i', $clean, $m)) {
            return '@' . $m[1];
        }
        if (preg_match('/^-?\d+$/', $clean)) {
            return $clean;
        }
        if ($clean !== '' && !str_starts_with($clean, '@') && preg_match('/^[A-Za-z][A-Za-z0-9_]{2,}$/', $clean)) {
            return '@' . $clean;
        }
        return $clean;
    }

    /**
     * Validates that the bot itself is a member or administrator in the target channel
     * before allowing the Admin to add it to Force Subscribe.
     *
     * @return array{
     *   ok: bool,
     *   reason?: string,
     *   warning?: string,
     *   channel?: array{id: int|string, username: ?string, title: string, invite_link: ?string}
     * }
     */
    public function validateAndBuildChannel(string $rawInput): array
    {
        $target = $this->normalizeChannelInput($rawInput);
        if ($target === '') {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        try {
            $me = $this->api->getMe();
            $botId = (int) ($me['id'] ?? 0);
            $chat = $this->api->getChat($target);
            $chatId = $chat['id'] ?? $target;
            $member = $this->api->getChatMember($chatId, $botId);
            $status = (string) ($member['status'] ?? 'left');

            if (!in_array($status, ['administrator', 'creator', 'member'], true)) {
                return ['ok' => false, 'reason' => 'bot_not_in_channel'];
            }

            $username = isset($chat['username']) && $chat['username'] !== '' ? (string) $chat['username'] : null;
            $title = (string) ($chat['title'] ?? ($username !== null ? '@' . $username : (string) $chatId));
            $inviteLink = isset($chat['invite_link']) && $chat['invite_link'] !== ''
                ? (string) $chat['invite_link']
                : ($username !== null ? "https://t.me/{$username}" : null);

            $result = [
                'ok' => true,
                'channel' => [
                    'id' => $chatId,
                    'username' => $username,
                    'title' => $title,
                    'invite_link' => $inviteLink,
                ],
            ];

            if ($status === 'member') {
                $result['warning'] = 'bot_not_admin';
            }

            return $result;
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'reason' => 'api_error',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Checks whether the bot is an admin in the specified group/channel (used in Add Members verification).
     */
    public function isBotAdminInChat(string $targetInput): bool
    {
        $target = $this->normalizeChannelInput($targetInput);
        if ($target === '') {
            return false;
        }
        try {
            $me = $this->api->getMe();
            $botId = (int) ($me['id'] ?? 0);
            $member = $this->api->getChatMember($target, $botId);
            $status = (string) ($member['status'] ?? 'left');
            return in_array($status, ['administrator', 'creator'], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Returns any required Force Subscribe channels the user has NOT joined yet.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMissingSubscriptions(int $userId): array
    {
        $channels = $this->state->getForceSubChannels();
        if ($channels === []) {
            return [];
        }

        $missing = [];
        try {
            $me = $this->api->getMe();
            $botId = (int) ($me['id'] ?? 0);
        } catch (Throwable $e) {
            return [];
        }

        foreach ($channels as $channel) {
            $chatId = $channel['id'];
            try {
                // Ensure the bot is still a member/admin of the channel before enforcing it
                $botMember = $this->api->getChatMember($chatId, $botId);
                $botStatus = (string) ($botMember['status'] ?? 'left');
                if (!in_array($botStatus, ['administrator', 'creator', 'member'], true)) {
                    continue;
                }

                $userMember = $this->api->getChatMember($chatId, $userId);
                $userStatus = (string) ($userMember['status'] ?? 'left');
                if (in_array($userStatus, ['left', 'kicked'], true)) {
                    $missing[] = $channel;
                }
            } catch (Throwable $e) {
                // If Telegram denies checking this channel (e.g. bot was removed), skip blocking users
                continue;
            }
        }

        return $missing;
    }
}
