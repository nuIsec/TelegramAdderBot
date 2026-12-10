<?php

declare(strict_types=1);

namespace App\Mtproto;

use App\Config\Config;
use App\Storage\AccountRepository;
use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\RPCErrorException;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\AppInfo;
use RuntimeException;
use Throwable;

/**
 * MadelineProto MTProto implementation porting the Python Telethon workflow from:
 * - manager.py: phone session login, session authorization checks, session file isolation
 * - run.py: target group/channel resolution (username, invite link, or numeric ID),
 *   participant iteration, and member invitations with configurable delay.
 *
 * Requirements:
 * - PHP 8.6 (or 8.2+) with Composer package "danog/madelineproto" installed (`composer install`).
 * - Valid API_ID and API_HASH in .env (from https://my.telegram.org).
 */
final class MadelineProtoBridge implements MtprotoClientInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly ?AccountRepository $accounts = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return class_exists(API::class);
    }

    public function startPhoneLogin(string $sessionPath, string $phone): array
    {
        $api = $this->createClient($sessionPath);
        $api->phoneLogin($phone);
        $this->syncSession($sessionPath);

        if ($api->getAuthorization() === API::LOGGED_IN) {
            return $this->authorizedResult($api, $phone);
        }

        return ['status' => 'code_sent'];
    }

    public function submitPhoneCode(string $sessionPath, string $code): array
    {
        $api = $this->createClient($sessionPath);
        $cleanCode = preg_replace('/\s+/', '', trim($code)) ?? trim($code);

        try {
            $authorization = $api->completePhoneLogin($cleanCode);
        } catch (RPCErrorException $e) {
            if (str_contains($e->rpc, 'SESSION_PASSWORD_NEEDED')) {
                $this->syncSession($sessionPath);
                return ['status' => '2fa_required'];
            }
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        $this->syncSession($sessionPath);

        if ($authorization === API::WAITING_PASSWORD || $api->getAuthorization() === API::WAITING_PASSWORD) {
            return ['status' => '2fa_required'];
        }

        if ($api->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('Verification code was not accepted.');
        }

        return $this->authorizedResult($api, '');
    }

    public function submitTwoFactorPassword(string $sessionPath, string $password): array
    {
        $api = $this->createClient($sessionPath);
        $api->complete2faLogin($password);
        $this->syncSession($sessionPath);

        if ($api->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('2FA verification failed.');
        }

        return $this->authorizedResult($api, '');
    }

    public function checkSession(string $sessionPath): array
    {
        $api = $this->createClient($sessionPath);
        if ($api->getAuthorization() !== API::LOGGED_IN) {
            return [
                'authorized' => false,
                'label' => '',
                'username' => null,
            ];
        }

        $me = $api->getSelf();
        $label = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? ''));
        return [
            'authorized' => true,
            'label' => $label !== '' ? $label : (string) ($me['phone'] ?? ''),
            'username' => isset($me['username']) ? (string) $me['username'] : null,
        ];
    }

    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array
    {
        $api = $this->openAuthorizedClient($sessionPath);
        $peer = $this->resolveTargetPeer($api, $target);
        $info = $api->getInfo($peer);
        $type = (string) ($info['type'] ?? '');

        $onProgress(0, 0, 0);

        $members = [];
        $seen = [];

        if (in_array($type, ['supergroup', 'channel'], true)) {
            $offset = 0;
            $limit = 200;
            $total = 0;
            $lastBucket = 0;

            while (true) {
                $res = $api->channels->getParticipants(
                    channel: $peer,
                    filter: ['_' => 'channelParticipantsRecent'],
                    offset: $offset,
                    limit: $limit,
                    hash: 0,
                );

                if ($total === 0) {
                    $total = max(1, (int) ($res['count'] ?? 0));
                }

                $users = $res['users'] ?? [];
                if (!is_array($users) || $users === []) {
                    break;
                }

                foreach ($users as $user) {
                    if (!is_array($user) || !isset($user['id'])) {
                        continue;
                    }
                    $uid = (int) $user['id'];
                    if (isset($seen[$uid])) {
                        continue;
                    }
                    $seen[$uid] = true;
                    $members[] = [
                        'user_id' => $uid,
                        'username' => (string) ($user['username'] ?? ''),
                        'first_name' => (string) ($user['first_name'] ?? ''),
                        'last_name' => (string) ($user['last_name'] ?? ''),
                        'is_bot' => !empty($user['bot']),
                    ];
                }

                $batchCount = count($res['participants'] ?? $users);
                $offset += $batchCount;

                $percent = min(90, (int) floor((count($members) / max(1, $total)) * 100));
                $bucket = (int) (floor($percent / 10) * 10);
                if ($bucket > $lastBucket) {
                    $lastBucket = $bucket;
                    $onProgress($bucket, count($members), $total);
                }

                if ($batchCount < $limit || count($members) >= $total) {
                    break;
                }

                usleep(300000);
            }
        } else {
            // Basic group chat fallback via getPwrChat (mirrors Telethon iter_participants on Chat)
            $pwr = $api->getPwrChat($peer);
            $participants = $pwr['participants'] ?? [];
            $total = max(1, count($participants));
            $lastBucket = 0;

            foreach ($participants as $entry) {
                $user = $entry['user'] ?? $entry;
                if (!is_array($user) || !isset($user['id'])) {
                    continue;
                }
                $uid = (int) $user['id'];
                if (isset($seen[$uid])) {
                    continue;
                }
                $seen[$uid] = true;
                $members[] = [
                    'user_id' => $uid,
                    'username' => (string) ($user['username'] ?? ''),
                    'first_name' => (string) ($user['first_name'] ?? ''),
                    'last_name' => (string) ($user['last_name'] ?? ''),
                    'is_bot' => !empty($user['bot']),
                ];

                $percent = min(90, (int) floor((count($members) / $total) * 100));
                $bucket = (int) (floor($percent / 10) * 10);
                if ($bucket > $lastBucket) {
                    $lastBucket = $bucket;
                    $onProgress($bucket, count($members), $total);
                }
            }
        }

        $onProgress(100, count($members), count($members));
        return $members;
    }

    public function addMembers(
        string $sessionPath,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress
    ): array {
        $api = $this->openAuthorizedClient($sessionPath);
        $peer = $this->resolveTargetPeer($api, $target);
        $info = $api->getInfo($peer);
        $type = (string) ($info['type'] ?? '');

        $total = count($memberRefs);
        $added = 0;
        $failed = 0;
        $lastBucket = -1;

        foreach ($memberRefs as $index => $memberRef) {
            try {
                if (in_array($type, ['supergroup', 'channel'], true)) {
                    $api->channels->inviteToChannel(
                        channel: $peer,
                        users: [$memberRef],
                    );
                } else {
                    $chatId = (int) ($info['Chat']['id'] ?? $info['bot_api_id'] ?? 0);
                    $api->messages->addChatUser(
                        chat_id: $chatId,
                        user_id: $memberRef,
                        fwd_limit: 50,
                    );
                }
                $added++;
            } catch (RPCErrorException $e) {
                if (preg_match('/FLOOD_WAIT_(\d+)/', $e->rpc, $m)) {
                    $wait = min(120, (int) $m[1] + 1);
                    sleep($wait);
                }
                $failed++;
            } catch (Throwable) {
                $failed++;
            }

            $processed = $index + 1;
            $percent = $total > 0 ? (int) floor(($processed / $total) * 100) : 100;
            $bucket = (int) (floor($percent / 10) * 10);
            if ($bucket > $lastBucket) {
                $lastBucket = $bucket;
                $onProgress($bucket, $processed, $total);
            }

            if ($processed < $total && $delaySeconds > 0) {
                sleep($delaySeconds);
            }
        }

        if ($lastBucket < 100) {
            $onProgress(100, $total, $total);
        }

        return [
            'added' => $added,
            'failed' => $failed,
        ];
    }

    private function createClient(string $sessionPath): API
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException('MadelineProto library is not installed.');
        }
        if (!$this->config->hasMtprotoCredentials()) {
            throw new RuntimeException('API_ID and API_HASH must be configured in .env.');
        }

        $this->accounts?->restoreSessionByPath($sessionPath);

        $settings = new Settings();
        $settings->setAppInfo(
            (new AppInfo())
                ->setApiId($this->config->apiId)
                ->setApiHash($this->config->apiHash)
        );
        $settings->getLogger()->setLevel(Logger::ERROR);

        return new API($sessionPath, $settings);
    }

    private function syncSession(string $sessionPath): void
    {
        try {
            $this->accounts?->syncSessionByPath($sessionPath);
        } catch (Throwable) {
            // Do not interrupt active MTProto session on background snapshot warning.
        }
    }

    private function openAuthorizedClient(string $sessionPath): API
    {
        $api = $this->createClient($sessionPath);
        if ($api->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('Saved session is not authorized. Please log in again using Add Account.');
        }
        return $api;
    }

    /**
     * Ports run.py group_entity(): resolves @username, t.me link, invite link, or numeric ID.
     */
    private function resolveTargetPeer(API $api, string $target): mixed
    {
        $clean = trim($target);
        if ($clean === '') {
            throw new RuntimeException('Target group or channel cannot be empty.');
        }

        if (preg_match('#^(?:https?://)?t\.me/\+([A-Za-z0-9_-]+)$#i', $clean, $m) ||
            preg_match('#^(?:https?://)?t\.me/joinchat/([A-Za-z0-9_-]+)$#i', $clean, $m)) {
            $hash = $m[1];
            try {
                $updates = $api->messages->importChatInvite(hash: $hash);
                $chats = $updates['chats'] ?? [];
                if (isset($chats[0]['id'])) {
                    return $chats[0];
                }
            } catch (RPCErrorException $e) {
                if (!str_contains($e->rpc, 'USER_ALREADY_PARTICIPANT')) {
                    throw new RuntimeException($e->getMessage(), 0, $e);
                }
                $checked = $api->messages->checkChatInvite(hash: $hash);
                if (isset($checked['chat'])) {
                    return $checked['chat'];
                }
            }
        }

        if (preg_match('#^(?:https?://)?t\.me/([A-Za-z0-9_]{3,})$#i', $clean, $m)) {
            $clean = '@' . $m[1];
        }

        if (preg_match('/^-?\d+$/', $clean)) {
            return (int) $clean;
        }

        return $clean;
    }

    /** @return array{status: string, label: string, username: ?string} */
    private function authorizedResult(API $api, string $fallbackPhone): array
    {
        $me = $api->getSelf();
        $label = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? ''));
        $username = isset($me['username']) ? (string) $me['username'] : null;

        return [
            'status' => 'authorized',
            'label' => $label !== '' ? $label : ($username !== null ? '@' . $username : $fallbackPhone),
            'username' => $username,
        ];
    }
}
