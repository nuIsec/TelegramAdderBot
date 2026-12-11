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
 * MadelineProto MTProto implementation porting workflows from Python Telethon/Pyrogram
 * (main.py and bd71zone.py):
 * - Phone/OTP/2FA session management with encrypted DB archive sync
 * - Group/channel member extraction with automatic access_hash & status capture
 * - Multi-query search sweep & hidden-member scraping via message history senders
 * - Direct user_id + access_hash (InputUser) invitation with RPC peer resolution fallback
 *   and granular FloodWait / PeerFlood / UserPrivacyRestricted / PeerIdInvalid handling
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
        // Always start a fresh phone login from a completely clean session path so
        // leftover IPC sockets, locks, or interrupted session caches never block or hang.
        $this->accounts?->deleteStoredSessionByPath($sessionPath);
        $this->purgeLocalSession($sessionPath);

        try {
            $api = $this->createClient($sessionPath, false);
            $api->phoneLogin($phone);
            $this->syncSession($sessionPath);

            if ($api->getAuthorization() === API::LOGGED_IN) {
                return $this->authorizedResult($api, $phone);
            }

            return ['status' => 'code_sent'];
        } catch (Throwable $e) {
            $this->purgeLocalSession($sessionPath);
            throw $e;
        }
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
        if (!$this->isAvailable()) {
            throw new RuntimeException('MadelineProto library is not installed.');
        }
        if (!$this->config->hasMtprotoCredentials()) {
            throw new RuntimeException('API_ID and API_HASH must be configured in .env.');
        }

        $this->accounts?->restoreSessionByPath($sessionPath);
        if (
            !file_exists($sessionPath)
            && !file_exists($sessionPath . '.safe.php')
            && !file_exists($sessionPath . '.lightState.php')
        ) {
            return [
                'authorized' => false,
                'label' => '',
                'username' => null,
            ];
        }

        $api = $this->createClient($sessionPath, false);
        if ($api->getAuthorization() !== API::LOGGED_IN) {
            return [
                'authorized' => false,
                'label' => '',
                'username' => null,
            ];
        }

        // Force a real live MTProto RPC to Telegram servers (getAuthorization() & getSelf()
        // read from local cached session files and would falsely report disconnected sessions as active).
        $auths = $api->account->getAuthorizations();
        $list = is_array($auths['authorizations'] ?? null) ? $auths['authorizations'] : [];
        $hasCurrentAuth = false;
        foreach ($list as $auth) {
            if (is_array($auth) && !empty($auth['current'])) {
                $hasCurrentAuth = true;
                break;
            }
        }
        if ($list === [] || !$hasCurrentAuth) {
            return [
                'authorized' => false,
                'label' => '',
                'username' => null,
            ];
        }

        // Retrieve current account profile via MadelineProto v8 wrapper methods (getSelf / getFullInfo)
        // instead of raw users->getUsers (blocked in MadelineProto v8).
        $me = $api->getSelf();
        if (is_array($me) && !empty($me['id'])) {
            try {
                $full = $api->getFullInfo((int) $me['id']);
                if (is_array($full['User'] ?? null) && !empty($full['User']['id'])) {
                    $me = $full['User'];
                }
            } catch (RPCErrorException $e) {
                $rpc = (string) $e->rpc;
                if (
                    str_contains($rpc, 'AUTH_KEY_')
                    || str_contains($rpc, 'SESSION_')
                    || str_contains($rpc, 'USER_DEACTIVATED')
                ) {
                    throw $e;
                }
            } catch (Throwable $e) {
                // Keep $me from getSelf() since getAuthorizations() already confirmed live server auth
            }
        }
        if (!is_array($me) || empty($me['id'])) {
            return [
                'authorized' => false,
                'label' => '',
                'username' => null,
            ];
        }

        $this->syncSession($sessionPath);

        $label = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? ''));
        $username = isset($me['username']) && $me['username'] !== '' ? (string) $me['username'] : null;

        return [
            'authorized' => true,
            'label' => $label !== '' ? $label : (string) ($me['phone'] ?? ''),
            'username' => $username,
        ];
    }

    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array
    {
        $api = $this->openAuthorizedClient($sessionPath);
        $peer = $this->resolveTargetPeer($api, $target);
        try {
            $info = $api->getInfo($peer);
        } catch (Throwable $e) {
            $api->getDialogs();
            $info = $api->getInfo($peer);
        }
        $type = (string) ($info['type'] ?? '');

        $onProgress(0, 0, 0);

        $members = [];
        $seen = [];
        $lastBucket = 0;

        $reportProgress = static function (int $percent, int $count, int $total) use ($onProgress, &$lastBucket): void {
            $bucket = (int) (floor(min(95, max(0, $percent)) / 10) * 10);
            if ($bucket > $lastBucket) {
                $lastBucket = $bucket;
                $onProgress($bucket, $count, $total);
            }
        };

        $participantsRestricted = false;
        $fallbackToPwrChat = false;
        $reportedTotal = 0;

        if (in_array($type, ['supergroup', 'channel'], true)) {
            $offset = 0;
            $limit = 200;

            while (true) {
                try {
                    $res = $api->channels->getParticipants(
                        channel: $peer,
                        filter: ['_' => 'channelParticipantsRecent'],
                        offset: $offset,
                        limit: $limit,
                        hash: 0,
                    );
                } catch (RPCErrorException $e) {
                    if ($this->isHiddenMembersError($e->rpc)) {
                        $participantsRestricted = true;
                        break;
                    }
                    throw $e;
                } catch (Throwable $e) {
                    if (str_contains(strtolower($e->getMessage()), 'cannot use this method directly')) {
                        $fallbackToPwrChat = true;
                        break;
                    }
                    throw $e;
                }

                if ($reportedTotal === 0) {
                    $reportedTotal = max(0, (int) ($res['count'] ?? 0));
                }

                $users = $res['users'] ?? [];
                $participants = $res['participants'] ?? [];
                if (!is_array($users) || $users === []) {
                    break;
                }

                $this->appendUsers($members, $seen, $users);

                $batchCount = is_array($participants) && $participants !== []
                    ? count($participants)
                    : count($users);
                if ($batchCount <= 0) {
                    break;
                }
                $offset += $batchCount;

                $denom = max(1, $reportedTotal, count($members));
                $reportProgress((int) floor((count($members) / $denom) * 80), count($members), $reportedTotal);

                if ($batchCount < $limit || ($reportedTotal > 0 && count($members) >= $reportedTotal)) {
                    break;
                }

                usleep(250000);
            }

            // If channelParticipantsRecent was capped below reportedTotal (common in big supergroups),
            // sweep ChannelParticipantsSearch across alphanumeric queries like main.py option 2.
            if (!$participantsRestricted && !$fallbackToPwrChat && $reportedTotal > count($members) && count($members) >= 180) {
                $this->sweepParticipantsBySearch($api, $peer, $members, $seen, $reportedTotal, $reportProgress);
            }

            if ($fallbackToPwrChat) {
                $participantsRestricted = !$this->extractViaPwrChat($api, $peer, $members, $seen, $reportProgress);
            }
        } else {
            // Basic group chat fallback via getPwrChat (mirrors Telethon iter_participants on Chat)
            $participantsRestricted = !$this->extractViaPwrChat($api, $peer, $members, $seen, $reportProgress);
        }

        // Fallback: hidden-member scraping via message history senders (main.py option 3 / bd71zone.py option 13)
        if ($participantsRestricted || $members === []) {
            $this->scrapeUsersFromHistory($api, $peer, $members, $seen, $reportProgress);
        }

        $this->syncSession($sessionPath);
        $onProgress(100, count($members), count($members));

        return $members;
    }

    /**
     * Extracts participants using MadelineProto's getPwrChat() wrapper.
     * Returns false when member list is hidden/restricted so history scraping can run.
     *
     * @param array<int, array<string, mixed>> $members
     * @param array<int, bool> $seen
     * @param callable(int, int, int): void $reportProgress
     */
    private function extractViaPwrChat(
        API $api,
        mixed $peer,
        array &$members,
        array &$seen,
        callable $reportProgress
    ): bool {
        try {
            $pwr = $api->getPwrChat($peer);
            $participants = is_array($pwr['participants'] ?? null) ? $pwr['participants'] : [];
            $total = max(1, count($participants));

            foreach ($participants as $entry) {
                $user = is_array($entry['user'] ?? null) ? $entry['user'] : $entry;
                if (is_array($user)) {
                    $this->appendUsers($members, $seen, [$user]);
                }
                $reportProgress((int) floor((count($members) / $total) * 90), count($members), $total);
            }

            return $participants !== [];
        } catch (RPCErrorException $e) {
            if ($this->isHiddenMembersError($e->rpc)) {
                return false;
            }
            throw $e;
        }
    }

    public function addMembers(
        string $sessionPath,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress,
        ?callable $controlChecker = null
    ): array {
        $api = $this->openAuthorizedClient($sessionPath);
        $peer = $this->resolveTargetPeer($api, $target);
        try {
            $info = $api->getInfo($peer);
        } catch (Throwable $e) {
            // Warm up dialog cache once when a numeric ID hasn't been seen locally yet
            $api->getDialogs();
            $info = $api->getInfo($peer);
        }
        $type = (string) ($info['type'] ?? '');

        // Mirror main.py (JoinChannelRequest) & bd71zone.py (join_chat): ensure the MTProto
        // user account itself is a participant of the target group/channel before adding members.
        if (in_array($type, ['supergroup', 'channel'], true)) {
            $this->ensureJoinedTarget($api, $peer);
            $info = $api->getInfo($peer);
            $type = (string) ($info['type'] ?? $type);
        }

        $targets = [];
        foreach ($memberRefs as $rawRef) {
            if (is_array($rawRef) && !empty($rawRef['is_bot'])) {
                continue;
            }
            $targets[] = $rawRef;
        }

        $total = count($targets);
        $added = 0;
        $alreadyIn = 0;
        $privacyRestricted = 0;
        $failed = 0;
        $stoppedReason = null;

        foreach ($targets as $index => $rawRef) {
            if ($this->waitWhilePaused($controlChecker) === 'stopped') {
                $stoppedReason = 'USER_STOPPED';
                break;
            }

            try {
                $inputUser = $this->resolveInputUser($api, $rawRef);
                if ($inputUser === null) {
                    $failed++;
                    continue;
                }

                $uid = is_array($rawRef) && isset($rawRef['user_id']) && $rawRef['user_id'] !== ''
                    ? (int) $rawRef['user_id']
                    : ((is_int($rawRef) || (is_string($rawRef) && preg_match('/^\d+$/', trim($rawRef)))) ? (int) $rawRef : null);
                $fallbackUsername = $this->extractUsernameRef($rawRef);
                $retriedLocalPeer = false;
                $retriedWithUsername = false;
                $attempt = 0;

                while (true) {
                    if ($this->waitWhilePaused($controlChecker) === 'stopped') {
                        $stoppedReason = 'USER_STOPPED';
                        break 2;
                    }

                    $attempt++;
                    try {
                        if (in_array($type, ['supergroup', 'channel'], true) || $type === '') {
                            $inviteRes = $api->channels->inviteToChannel(
                                channel: $peer,
                                users: [$inputUser],
                            );
                        } else {
                            $chatId = abs((int) ($info['Chat']['id'] ?? $info['chat_id'] ?? $info['bot_api_id'] ?? 0));
                            $inviteRes = $api->messages->addChatUser(
                                chat_id: $chatId,
                                user_id: $inputUser,
                                fwd_limit: 50,
                            );
                        }

                        // Modern Telegram MTProto layers return `missing_invitees` inside
                        // `messages.InvitedUsers` when privacy/mutual-contact settings block direct add.
                        $missingInvitees = is_array($inviteRes['missing_invitees'] ?? null)
                            ? $inviteRes['missing_invitees']
                            : [];
                        if ($missingInvitees !== []) {
                            $privacyRestricted++;
                            break;
                        }

                        $added++;
                        $onProgress($added, $total);
                        break;
                    } catch (RPCErrorException $e) {
                        $rpc = (string) $e->rpc;

                        if (str_contains($rpc, 'USER_ALREADY_PARTICIPANT')) {
                            $alreadyIn++;
                            break;
                        }

                        if (str_contains($rpc, 'USER_PRIVACY_RESTRICTED')) {
                            $privacyRestricted++;
                            break;
                        }

                        if (str_contains($rpc, 'PEER_FLOOD')) {
                            $stoppedReason = 'PEER_FLOOD';
                            break 2;
                        }

                        if (preg_match('/FLOOD_WAIT_(\d+)/', $rpc, $m)) {
                            $wait = (int) $m[1];
                            if ($wait <= 45 && $attempt === 1) {
                                if ($this->sleepWithControl($wait + 1, $controlChecker) === 'stopped') {
                                    $stoppedReason = 'USER_STOPPED';
                                    break 2;
                                }
                                continue;
                            }
                            $stoppedReason = 'FLOOD_WAIT_' . $wait;
                            break 2;
                        }

                        if (
                            str_contains($rpc, 'CHAT_ADMIN_REQUIRED')
                            || str_contains($rpc, 'CHAT_WRITE_FORBIDDEN')
                            || str_contains($rpc, 'USER_BANNED_IN_CHANNEL')
                            || str_contains($rpc, 'CHANNEL_PRIVATE')
                            || str_contains($rpc, 'AUTH_KEY_')
                            || str_contains($rpc, 'SESSION_')
                            || str_contains($rpc, 'USER_DEACTIVATED')
                        ) {
                            $stoppedReason = $rpc;
                            break 2;
                        }

                        if (str_contains($rpc, 'USER_ID_INVALID') || str_contains($rpc, 'PEER_ID_INVALID')) {
                            // Cross-account access_hash rescue 1: resolve via THIS account's own peer DB / getInfo
                            if (!$retriedLocalPeer && $uid !== null && $uid > 0) {
                                $retriedLocalPeer = true;
                                $localPeer = $this->resolveUserIdViaLocalPeer($api, $uid);
                                if ($localPeer !== null) {
                                    $inputUser = $localPeer;
                                    continue;
                                }
                            }
                            // Cross-account access_hash rescue 2: resolve @username live via contacts->resolveUsername
                            if (!$retriedWithUsername && $fallbackUsername !== null) {
                                $retriedWithUsername = true;
                                $resolvedByName = $this->resolveUsernameOnly($api, $fallbackUsername);
                                if ($resolvedByName !== null) {
                                    $inputUser = $resolvedByName;
                                    continue;
                                }
                            }
                        }

                        $failed++;
                        break;
                    }
                }
            } catch (Throwable $e) {
                $failed++;
            }

            if ($index + 1 < $total && $delaySeconds > 0) {
                if ($this->sleepWithControl($delaySeconds, $controlChecker) === 'stopped') {
                    $stoppedReason = 'USER_STOPPED';
                    break;
                }
            }
        }

        $this->syncSession($sessionPath);

        return [
            'added' => $added,
            'already_in' => $alreadyIn,
            'privacy_restricted' => $privacyRestricted,
            'failed' => $failed,
            'stopped_reason' => $stoppedReason,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $members
     * @param array<int, bool> $seen
     * @param array<int, mixed> $users
     */
    private function appendUsers(array &$members, array &$seen, array $users): void
    {
        foreach ($users as $user) {
            if (!is_array($user) || !isset($user['id'])) {
                continue;
            }
            if (!empty($user['deleted'])) {
                continue;
            }

            $uid = (int) $user['id'];
            if ($uid <= 0 || isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;

            $accessHash = isset($user['access_hash']) && $user['access_hash'] !== ''
                ? (string) $user['access_hash']
                : '';

            $members[] = [
                'user_id' => $uid,
                'access_hash' => $accessHash,
                'username' => (string) ($user['username'] ?? ''),
                'first_name' => (string) ($user['first_name'] ?? ''),
                'last_name' => (string) ($user['last_name'] ?? ''),
                'status' => $this->formatUserStatus($user['status'] ?? null),
                'is_bot' => !empty($user['bot']),
            ];
        }
    }

    /**
     * Sweeps ChannelParticipantsSearch queries like main.py option 2 when recent participant fetch is capped.
     *
     * @param array<int, array<string, mixed>> $members
     * @param array<int, bool> $seen
     * @param callable(int, int, int): void $reportProgress
     */
    private function sweepParticipantsBySearch(
        API $api,
        mixed $peer,
        array &$members,
        array &$seen,
        int $reportedTotal,
        callable $reportProgress
    ): void {
        $queries = array_merge(range('a', 'z'), array_map('strval', range(0, 9)));
        $limit = 200;

        foreach ($queries as $qIdx => $query) {
            $offset = 0;
            while (true) {
                try {
                    $res = $api->channels->getParticipants(
                        channel: $peer,
                        filter: ['_' => 'channelParticipantsSearch', 'q' => $query],
                        offset: $offset,
                        limit: $limit,
                        hash: 0,
                    );
                } catch (RPCErrorException $e) {
                    if (preg_match('/FLOOD_WAIT_(\d+)/', (string) $e->rpc, $m) && (int) $m[1] <= 15) {
                        sleep((int) $m[1] + 1);
                        continue;
                    }
                    return;
                } catch (Throwable $e) {
                    return;
                }

                $users = $res['users'] ?? [];
                $participants = $res['participants'] ?? [];
                if (!is_array($users) || $users === []) {
                    break;
                }

                $this->appendUsers($members, $seen, $users);
                $batchCount = is_array($participants) && $participants !== []
                    ? count($participants)
                    : count($users);

                if ($batchCount < $limit || $offset >= 1000 || count($members) >= $reportedTotal) {
                    break;
                }
                $offset += $batchCount;
                usleep(200000);
            }

            $pct = 80 + (int) floor((($qIdx + 1) / count($queries)) * 15);
            $reportProgress($pct, count($members), $reportedTotal);
            usleep(200000);
        }
    }

    /**
     * Scrapes unique message senders from chat history when participant list is hidden
     * (mirrors main.py option 3 & bd71zone.py option 13).
     *
     * @param array<int, array<string, mixed>> $members
     * @param array<int, bool> $seen
     * @param callable(int, int, int): void $reportProgress
     */
    private function scrapeUsersFromHistory(
        API $api,
        mixed $peer,
        array &$members,
        array &$seen,
        callable $reportProgress
    ): void {
        $offsetId = 0;
        $maxPages = 40; // Up to 4,000 recent messages
        $limit = 100;

        for ($page = 0; $page < $maxPages; $page++) {
            try {
                $history = $api->messages->getHistory(
                    peer: $peer,
                    offset_id: $offsetId,
                    offset_date: 0,
                    add_offset: 0,
                    limit: $limit,
                    max_id: 0,
                    min_id: 0,
                    hash: 0,
                );
            } catch (RPCErrorException $e) {
                if (preg_match('/FLOOD_WAIT_(\d+)/', (string) $e->rpc, $m) && (int) $m[1] <= 15) {
                    sleep((int) $m[1] + 1);
                    continue;
                }
                break;
            } catch (Throwable $e) {
                break;
            }

            $users = $history['users'] ?? [];
            if (is_array($users) && $users !== []) {
                $this->appendUsers($members, $seen, $users);
            }

            $messages = $history['messages'] ?? [];
            if (!is_array($messages) || $messages === []) {
                break;
            }

            $lastMsg = end($messages);
            $nextOffsetId = is_array($lastMsg) ? (int) ($lastMsg['id'] ?? 0) : 0;
            if ($nextOffsetId <= 0 || $nextOffsetId === $offsetId) {
                break;
            }
            $offsetId = $nextOffsetId;

            $pct = (int) floor((($page + 1) / $maxPages) * 90);
            $reportProgress($pct, count($members), count($members));

            if (count($messages) < $limit) {
                break;
            }

            usleep(220000);
        }
    }

    /**
     * Resolves a target member record (user_id + access_hash or @username) into an MTProto InputUser.
     * Mirrors bd71zone.py resolve_peer(int(user_id)) & main.py InputPeerUser(user_id, access_hash).
     */
    private function resolveInputUser(API $api, mixed $rawRef): mixed
    {
        $uid = null;
        $accessHash = '';
        $username = null;

        if (is_array($rawRef)) {
            if (isset($rawRef['user_id']) && $rawRef['user_id'] !== null && $rawRef['user_id'] !== '') {
                $uid = (int) $rawRef['user_id'];
            }
            if (isset($rawRef['access_hash']) && $rawRef['access_hash'] !== null) {
                $accessHash = trim((string) $rawRef['access_hash']);
            }
            if (!empty($rawRef['username'])) {
                $username = '@' . ltrim((string) $rawRef['username'], '@');
            }
        } elseif (is_int($rawRef) || (is_string($rawRef) && preg_match('/^\d+$/', trim($rawRef)))) {
            $uid = (int) $rawRef;
        } elseif (is_string($rawRef) && trim($rawRef) !== '') {
            $username = '@' . ltrim(trim($rawRef), '@');
        }

        // Fast path: direct InputUser constructed from extracted user_id + access_hash
        if ($uid !== null && $uid > 0 && $accessHash !== '' && preg_match('/^-?\d+$/', $accessHash) && $accessHash !== '0') {
            return [
                '_' => 'inputUser',
                'user_id' => $uid,
                'access_hash' => (int) $accessHash,
            ];
        }

        // Fallback 1: resolve peer by user_id from MadelineProto peer cache / Telegram
        if ($uid !== null && $uid > 0) {
            $localPeer = $this->resolveUserIdViaLocalPeer($api, $uid);
            if ($localPeer !== null) {
                return $localPeer;
            }
        }

        // Fallback 2: resolve via @username
        if ($username !== null) {
            return $this->resolveUsernameOnly($api, $username);
        }

        // Last resort if only numeric ID was provided
        if ($uid !== null && $uid > 0) {
            return $uid;
        }

        return null;
    }

    private function resolveUserIdViaLocalPeer(API $api, int $uid): mixed
    {
        try {
            $userInfo = $api->getInfo($uid);
            $resolvedHash = $userInfo['User']['access_hash'] ?? null;
            if ($resolvedHash !== null && $resolvedHash !== '') {
                return [
                    '_' => 'inputUser',
                    'user_id' => $uid,
                    'access_hash' => (int) $resolvedHash,
                ];
            }
        } catch (Throwable $e) {
            // Try contacts / getUsers fallback below
        }

        return null;
    }

    private function extractUsernameRef(mixed $rawRef): ?string
    {
        if (is_array($rawRef) && !empty($rawRef['username'])) {
            $clean = ltrim(trim((string) $rawRef['username']), '@');
            return $clean !== '' ? '@' . $clean : null;
        }
        if (is_string($rawRef)) {
            $clean = trim($rawRef);
            if ($clean !== '' && !preg_match('/^\d+$/', $clean)) {
                return '@' . ltrim($clean, '@');
            }
        }
        return null;
    }

    private function resolveUsernameOnly(API $api, string $username): mixed
    {
        $clean = ltrim(trim($username), '@');
        if ($clean === '') {
            return null;
        }

        try {
            $userInfo = $api->getInfo('@' . $clean);
            $resolvedId = (int) ($userInfo['User']['id'] ?? 0);
            $resolvedHash = $userInfo['User']['access_hash'] ?? null;
            if ($resolvedId > 0 && $resolvedHash !== null && $resolvedHash !== '') {
                return [
                    '_' => 'inputUser',
                    'user_id' => $resolvedId,
                    'access_hash' => (int) $resolvedHash,
                ];
            }
        } catch (Throwable $e) {
            // Fall through to resolveUsername
        }

        try {
            $resolved = $api->contacts->resolveUsername(username: $clean);
            $users = is_array($resolved['users'] ?? null) ? $resolved['users'] : [];
            if (is_array($users[0] ?? null) && !empty($users[0]['id']) && isset($users[0]['access_hash'])) {
                return [
                    '_' => 'inputUser',
                    'user_id' => (int) $users[0]['id'],
                    'access_hash' => (int) $users[0]['access_hash'],
                ];
            }
        } catch (Throwable $e) {
            // Return username string fallback below
        }

        return '@' . $clean;
    }

    private function ensureJoinedTarget(API $api, mixed $peer): void
    {
        try {
            $api->channels->joinChannel(channel: $peer);
        } catch (RPCErrorException $e) {
            $rpc = (string) $e->rpc;
            if (
                str_contains($rpc, 'USER_ALREADY_PARTICIPANT')
                || str_contains($rpc, 'INVITE_REQUEST_SENT')
            ) {
                return;
            }
            if (
                str_contains($rpc, 'CHANNEL_PRIVATE')
                || str_contains($rpc, 'CHANNEL_INVALID')
                || str_contains($rpc, 'USER_BANNED_IN_CHANNEL')
                || str_contains($rpc, 'AUTH_KEY_')
                || str_contains($rpc, 'SESSION_')
            ) {
                throw $e;
            }
        }
    }

    private function waitWhilePaused(?callable $controlChecker): string
    {
        if ($controlChecker === null) {
            return 'running';
        }

        while (true) {
            $state = (string) $controlChecker();
            if ($state === 'stopped') {
                return 'stopped';
            }
            if ($state !== 'paused') {
                return 'running';
            }
            sleep(1);
        }
    }

    private function sleepWithControl(int $seconds, ?callable $controlChecker): string
    {
        if ($seconds <= 0) {
            return $this->waitWhilePaused($controlChecker);
        }
        if ($controlChecker === null) {
            sleep($seconds);
            return 'running';
        }

        $remaining = $seconds;
        while ($remaining > 0) {
            if ($this->waitWhilePaused($controlChecker) === 'stopped') {
                return 'stopped';
            }
            sleep(1);
            $remaining--;
        }

        return $this->waitWhilePaused($controlChecker);
    }

    private function formatUserStatus(mixed $status): string
    {
        if (!is_array($status) || empty($status['_'])) {
            return 'hidden';
        }

        return match ((string) $status['_']) {
            'userStatusOnline' => 'online',
            'userStatusRecently' => 'recently',
            'userStatusLastWeek' => 'last_week',
            'userStatusLastMonth' => 'last_month',
            'userStatusOffline' => isset($status['was_online'])
                ? 'offline:' . gmdate('Y-m-d H:i:s', (int) $status['was_online'])
                : 'offline',
            default => 'hidden',
        };
    }

    private function isHiddenMembersError(string $rpc): bool
    {
        return str_contains($rpc, 'CHAT_ADMIN_REQUIRED')
            || str_contains($rpc, 'CHANNEL_INVALID')
            || str_contains($rpc, 'USER_NOT_PARTICIPANT');
    }

    private function createClient(string $sessionPath, bool $restoreFromDb = true): API
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException('MadelineProto library is not installed.');
        }
        if (!$this->config->hasMtprotoCredentials()) {
            throw new RuntimeException('API_ID and API_HASH must be configured in .env.');
        }

        $parent = dirname($sessionPath);
        if (!is_dir($parent)) {
            @mkdir($parent, 0700, true);
        }

        if ($restoreFromDb) {
            $this->accounts?->restoreSessionByPath($sessionPath);
        }

        $settings = new Settings();
        $settings->setAppInfo(
            (new AppInfo())
                ->setApiId($this->config->apiId)
                ->setApiHash($this->config->apiHash)
        );
        if (method_exists($settings, 'getConnection')) {
            $conn = $settings->getConnection();
            if (is_object($conn) && method_exists($conn, 'setIpv6')) {
                $conn->setIpv6(false);
            }
        }
        if (method_exists($settings, 'getIpc')) {
            $ipc = $settings->getIpc();
            if (is_object($ipc) && method_exists($ipc, 'setSlow')) {
                $ipc->setSlow(false);
            }
        }
        $settings->getLogger()->setLevel(Logger::ERROR);

        return new API($sessionPath, $settings);
    }

    private function purgeLocalSession(string $sessionPath): void
    {
        if ($this->accounts !== null) {
            try {
                $this->accounts->purgeLocalSessionPath($sessionPath);
                return;
            } catch (Throwable $e) {
                // Fallback to direct cleanup below
            }
        }

        $siblings = glob($sessionPath . '.*');
        if (is_array($siblings)) {
            foreach ($siblings as $sibling) {
                if (is_string($sibling)) {
                    $this->removePathRecursively($sibling);
                }
            }
        }
        $this->removePathRecursively($sessionPath);
    }

    private function removePathRecursively(string $target): void
    {
        if (!file_exists($target) && !is_link($target)) {
            return;
        }
        if (is_file($target) || is_link($target)) {
            @unlink($target);
            return;
        }
        if (!is_dir($target)) {
            return;
        }
        $items = @scandir($target);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->removePathRecursively($target . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($target);
    }

    private function syncSession(string $sessionPath): void
    {
        try {
            $this->accounts?->syncSessionByPath($sessionPath);
        } catch (Throwable $e) {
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
     * Resolves @username, t.me/telegram.me link, invite link, or numeric ID.
     */
    private function resolveTargetPeer(API $api, string $target): mixed
    {
        $clean = trim($target);
        if ($clean === '') {
            throw new RuntimeException('Target group or channel cannot be empty.');
        }

        if (
            preg_match('#^(?:https?://)?(?:t|telegram)\.me/\+([A-Za-z0-9_-]+)/?$#i', $clean, $m)
            || preg_match('#^(?:https?://)?(?:t|telegram)\.me/joinchat/([A-Za-z0-9_-]+)/?$#i', $clean, $m)
        ) {
            $hash = $m[1];
            try {
                $updates = $api->messages->importChatInvite(hash: $hash);
                $chats = $updates['chats'] ?? [];
                if (is_array($chats[0] ?? null) && isset($chats[0]['id'])) {
                    return $this->normalizeChatPeer($chats[0]);
                }
            } catch (RPCErrorException $e) {
                if (!str_contains($e->rpc, 'USER_ALREADY_PARTICIPANT')) {
                    throw new RuntimeException($e->getMessage(), 0, $e);
                }
                $checked = $api->messages->checkChatInvite(hash: $hash);
                if (is_array($checked['chat'] ?? null) && isset($checked['chat']['id'])) {
                    return $this->normalizeChatPeer($checked['chat']);
                }
            }
        }

        if (preg_match('#^(?:https?://)?(?:t|telegram)\.me/([A-Za-z0-9_]{3,})/?(?:\?.*)?$#i', $clean, $m)) {
            $clean = '@' . $m[1];
        } elseif (!str_starts_with($clean, '@') && preg_match('/^[A-Za-z][A-Za-z0-9_]{2,}$/', $clean)) {
            $clean = '@' . $clean;
        }

        if (preg_match('/^-?\d+$/', $clean)) {
            return (int) $clean;
        }

        return $clean;
    }

    /** @param array<string, mixed> $chat */
    private function normalizeChatPeer(array $chat): mixed
    {
        $id = (int) ($chat['id'] ?? 0);
        if ($id <= 0) {
            return $chat;
        }
        $ctor = (string) ($chat['_'] ?? '');
        if ($ctor === 'channel' || isset($chat['access_hash'])) {
            return (int) ('-100' . $id);
        }
        return -$id;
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
