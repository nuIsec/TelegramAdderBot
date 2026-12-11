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
 * - Phone/OTP/2FA session management with encrypted DB archive sync & clean auth->logOut()
 * - Group/channel member extraction with automatic access_hash, group, group_id & status capture
 * - Multi-query search sweep & hidden-member scraping via message history senders + sender peer resolution
 * - Multi-account rotation, fail-over, direct user_id + access_hash (InputUser) invitation,
 *   per-add 1..N countdown progress emission, and granular RPC error mapping
 */
final class MadelineProtoBridge implements MtprotoClientInterface
{
    public const CHUNK_SIZE = self::DEFAULT_CHUNK_SIZE;
    private const ROTATE_AFTER_ADDS = 5;
    private const MULTI_ACCOUNT_PER_ACCOUNT_CAP = 50;

    private readonly PeerResolutionHelper $peerHelper;
    private readonly ContactInvitePipeline $contactPipeline;

    public function __construct(
        private readonly Config $config,
        private readonly ?AccountRepository $accounts = null,
    ) {
        $this->peerHelper = new PeerResolutionHelper();
        $this->contactPipeline = new ContactInvitePipeline();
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

        SessionRecoveryHelper::prepareBeforeStart($sessionPath, true, $this->accounts);
        if (!SessionRecoveryHelper::hasLocalSessionArtifacts($sessionPath)) {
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

    public function logOutSession(string $sessionPath): void
    {
        try {
            if ($this->isAvailable() && $this->config->hasMtprotoCredentials()) {
                $this->accounts?->restoreSessionByPath($sessionPath);
                if (SessionRecoveryHelper::hasLocalSessionArtifacts($sessionPath)) {
                    $api = $this->createClient($sessionPath, false);
                    if ($api->getAuthorization() === API::LOGGED_IN) {
                        $api->auth->logOut();
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[TelegramAdderBot:logOutSession] ' . $e->getMessage());
        } finally {
            try {
                $this->accounts?->deleteStoredSessionByPath($sessionPath);
            } catch (Throwable $e) {
                error_log('[TelegramAdderBot:deleteStoredSessionByPath] ' . $e->getMessage());
            }
            $this->purgeLocalSession($sessionPath);
        }
    }

    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array
    {
        $api = $this->openAuthorizedClient($sessionPath);
        $peer = $this->peerHelper->resolveTargetPeer($api, $target);
        try {
            $info = $api->getInfo($peer);
        } catch (Throwable $e) {
            // Mirror main.py GetDialogsRequest warmup when target peer isn't cached locally
            $api->getDialogs();
            $info = $api->getInfo($peer);
        }

        $fullInfo = [];
        try {
            $fullInfo = $api->getFullInfo($peer);
        } catch (Throwable $e) {
            $fullInfo = [];
        }

        $type = (string) ($info['type'] ?? $fullInfo['type'] ?? '');
        $chatMeta = is_array($fullInfo['Chat'] ?? null)
            ? $fullInfo['Chat']
            : (is_array($info['Chat'] ?? null) ? $info['Chat'] : []);

        $groupTitle = trim((string) ($chatMeta['title'] ?? $target));
        if ($groupTitle === '') {
            $groupTitle = $target;
        }
        $groupId = (string) ($info['bot_api_id'] ?? $chatMeta['id'] ?? '');
        if ($groupId === '' && $chatMeta !== []) {
            $groupId = (string) $this->peerHelper->normalizeChatPeer($chatMeta);
        }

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
        $reportedTotal = max(0, (int) ($fullInfo['full']['participants_count'] ?? 0));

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
                    if (TelegramErrorClassifier::isHiddenMembersError((string) $e->rpc)) {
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

                $this->appendUsers($members, $seen, $users, $groupTitle, $groupId);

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
                $this->sweepParticipantsBySearch($api, $peer, $members, $seen, $reportedTotal, $reportProgress, $groupTitle, $groupId);
            }

            if ($fallbackToPwrChat) {
                $participantsRestricted = !$this->extractViaPwrChat($api, $peer, $members, $seen, $reportProgress, $groupTitle, $groupId);
            }
        } else {
            // Basic group chat fallback via getPwrChat (mirrors Telethon iter_participants on Chat)
            $participantsRestricted = !$this->extractViaPwrChat($api, $peer, $members, $seen, $reportProgress, $groupTitle, $groupId);
        }

        // Fallback: hidden-member scraping via message history senders (main.py option 3 / bd71zone.py option 13)
        if ($participantsRestricted || $members === []) {
            $this->scrapeUsersFromHistory($api, $peer, $members, $seen, $reportProgress, $groupTitle, $groupId);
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
        callable $reportProgress,
        string $groupTitle,
        string $groupId
    ): bool {
        try {
            $pwr = $api->getPwrChat($peer);
            $participants = is_array($pwr['participants'] ?? null) ? $pwr['participants'] : [];
            $total = max(1, count($participants));

            foreach ($participants as $entry) {
                $user = is_array($entry['user'] ?? null) ? $entry['user'] : $entry;
                if (is_array($user)) {
                    $this->appendUsers($members, $seen, [$user], $groupTitle, $groupId);
                }
                $reportProgress((int) floor((count($members) / $total) * 90), count($members), $total);
            }

            return $participants !== [];
        } catch (RPCErrorException $e) {
            if (TelegramErrorClassifier::isHiddenMembersError((string) $e->rpc)) {
                return false;
            }
            throw $e;
        }
    }

    public function addMembers(
        string|array $sessionPaths,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress,
        ?callable $controlChecker = null,
        ?callable $onEvent = null,
        int $chunkSize = self::CHUNK_SIZE
    ): array {
        $rawPool = is_array($sessionPaths)
            ? array_values(array_unique(array_filter($sessionPaths, static fn(mixed $p): bool => is_string($p) && $p !== '')))
            : [$sessionPaths];

        if ($rawPool === []) {
            throw new RuntimeException('No saved Telegram accounts found.');
        }

        $targets = [];
        foreach ($memberRefs as $rawRef) {
            if (is_array($rawRef) && !empty($rawRef['is_bot'])) {
                continue;
            }
            $targets[] = $rawRef;
        }

        $effectiveChunkSize = $chunkSize > 0 ? $chunkSize : self::CHUNK_SIZE;
        $chunks = $targets !== [] ? array_chunk($targets, $effectiveChunkSize) : [];
        $totalChunks = count($chunks);
        $total = count($targets);
        $processed = 0;
        $added = 0;
        $alreadyIn = 0;
        $privacyRestricted = 0;
        $flood = 0;
        $failed = 0;
        $chunksCompleted = 0;
        $currentChunkIndex = $totalChunks > 0 ? 1 : 0;
        $currentChunkSize = $totalChunks > 0 ? count($chunks[0]) : 0;
        $stoppedReason = null;
        $loggedOutSessions = [];

        $accountContexts = [];
        foreach ($rawPool as $path) {
            $phone = $this->accounts?->parsePhoneFromSessionPath($path) ?? basename($path, '.madeline');
            $accountContexts[] = [
                'session_path' => $path,
                'phone' => $phone,
                'api' => null,
                'peer' => null,
                'info' => null,
                'type' => '',
                'chat_id' => 0,
                'is_broadcast' => false,
                'participants_count' => 0,
                'added_count' => 0,
                'active' => true,
                'dialogs_warmed' => false,
                'error' => null,
            ];
        }
        $poolSize = count($accountContexts);

        $emitEvent = static function (string $eventType, array $payload = []) use ($onEvent): void {
            if ($onEvent === null) {
                return;
            }
            try {
                $onEvent($eventType, $payload);
            } catch (Throwable $ignored) {
                // Never allow telemetry/log hooks to break active MTProto loops
            }
        };

        $emitProgress = static function (int $countdown, string $activePhone = '') use (
            $onProgress,
            &$processed,
            &$added,
            $total,
            &$flood,
            &$alreadyIn,
            &$privacyRestricted,
            &$failed,
            &$currentChunkIndex,
            $totalChunks,
            &$currentChunkSize,
            $delaySeconds
        ): void {
            $onProgress([
                'processed' => $processed,
                'added' => $added,
                'already_in' => $alreadyIn,
                'privacy_restricted' => $privacyRestricted,
                'failed' => $failed,
                'total' => $total,
                'flood' => $flood,
                'errors' => $failed + $alreadyIn + $privacyRestricted,
                'chunk_index' => $currentChunkIndex,
                'total_chunks' => $totalChunks,
                'chunk_size' => $currentChunkSize,
                'countdown' => $countdown,
                'delay' => $delaySeconds,
                'active_phone' => $activePhone,
            ]);
        };

        $initContext = function (int $idx) use (&$accountContexts, $target, &$loggedOutSessions, $emitEvent): bool {
            $ctx = &$accountContexts[$idx];
            if (!$ctx['active']) {
                return false;
            }
            if ($ctx['api'] instanceof API) {
                return true;
            }

            try {
                $api = $this->openAuthorizedClient($ctx['session_path']);
                $peer = $this->peerHelper->resolveTargetPeer($api, $target);
                try {
                    $info = $api->getInfo($peer);
                } catch (Throwable $e) {
                    $api->getDialogs();
                    $ctx['dialogs_warmed'] = true;
                    $info = $api->getInfo($peer);
                }

                $type = (string) ($info['type'] ?? '');
                if ($type === 'chat' && !empty($info['Chat']['migrated_to']['channel_id'])) {
                    $peer = (int) ('-100' . $info['Chat']['migrated_to']['channel_id']);
                    $info = $api->getInfo($peer);
                    $type = (string) ($info['type'] ?? 'supergroup');
                }
                if (in_array($type, ['supergroup', 'channel'], true)) {
                    $this->ensureJoinedTarget($api, $peer);
                    $info = $api->getInfo($peer);
                    $type = (string) ($info['type'] ?? $type);
                }

                $fullInfo = [];
                try {
                    $fullInfo = $api->getFullInfo($peer);
                } catch (Throwable $e) {
                    $fullInfo = [];
                }

                $chatObj = is_array($fullInfo['Chat'] ?? null)
                    ? $fullInfo['Chat']
                    : (is_array($info['Chat'] ?? null) ? $info['Chat'] : []);

                $ctx['api'] = $api;
                $ctx['peer'] = $peer;
                $ctx['info'] = $info;
                $ctx['type'] = $type;
                $ctx['chat_id'] = abs((int) ($chatObj['id'] ?? $info['chat_id'] ?? $info['bot_api_id'] ?? 0));
                $ctx['is_broadcast'] = $type === 'channel'
                    || (!empty($chatObj['broadcast']) && empty($chatObj['megagroup']));
                $ctx['participants_count'] = (int) ($fullInfo['full']['participants_count'] ?? 0);

                $emitEvent('target_inspected', [
                    'phone' => $ctx['phone'],
                    'type' => $type,
                    'is_broadcast' => $ctx['is_broadcast'],
                    'participants_count' => $ctx['participants_count'],
                ]);
                return true;
            } catch (Throwable $e) {
                $classified = TelegramErrorClassifier::classifyThrowable($e);
                $errCode = $classified['code'];
                $ctx['active'] = false;
                $ctx['error'] = $errCode;
                if ($classified['is_session_dead']) {
                    $loggedOutSessions[] = $ctx['session_path'];
                    $emitEvent('session_dead', [
                        'phone' => $ctx['phone'],
                        'code' => $errCode,
                    ]);
                } else {
                    $emitEvent('rpc_limit', [
                        'phone' => $ctx['phone'],
                        'code' => $errCode,
                        'phase' => 'init',
                    ]);
                }
                error_log(sprintf(
                    '[TelegramAdderBot:add_init_fail] phone=%s target=%s error=%s',
                    $ctx['phone'],
                    $target,
                    $errCode
                ));
                unset($ctx);
                return false;
            }
        };

        $findNextActiveIndex = static function (int $fromIdx) use (&$accountContexts, $poolSize): ?int {
            for ($step = 1; $step <= $poolSize; $step++) {
                $candidate = ($fromIdx + $step) % $poolSize;
                if (!empty($accountContexts[$candidate]['active'])) {
                    return $candidate;
                }
            }
            return null;
        };

        $countActiveAccounts = static function () use (&$accountContexts): int {
            $n = 0;
            foreach ($accountContexts as $c) {
                if (!empty($c['active'])) {
                    $n++;
                }
            }
            return $n;
        };

        $accountIdx = 0;
        $addsSinceSwitch = 0;
        $consecutiveUsersTooMuch = 0;
        $customStoppedDiagnostic = null;
        $globalIndex = -1;

        foreach ($chunks as $chunkOffset => $chunkMembers) {
            $currentChunkIndex = $chunkOffset + 1;
            $currentChunkSize = count($chunkMembers);

            $chunkPauseNotice = static fn(bool $isNowPaused) => $emitProgress(0, (string) ($accountContexts[$accountIdx]['phone'] ?? ''));
            if ($this->waitWhilePaused($controlChecker, $chunkPauseNotice) === 'stopped') {
                $stoppedReason = 'USER_STOPPED';
                break;
            }

            $emitEvent('chunk_started', [
                'chunk_index' => $currentChunkIndex,
                'total_chunks' => $totalChunks,
                'chunk_size' => $currentChunkSize,
                'processed' => $processed,
                'total' => $total,
                'phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
            ]);

            foreach ($chunkMembers as $rawRef) {
                $globalIndex++;
                $resumeNotice = static fn(bool $isNowPaused) => $emitProgress(0, (string) ($accountContexts[$accountIdx]['phone'] ?? ''));
                if ($this->waitWhilePaused($controlChecker, $resumeNotice) === 'stopped') {
                    $stoppedReason = 'USER_STOPPED';
                    break 2;
                }

                $rpcInvoked = false;
                $retriedAccounts = 0;
                $memberMeta = PeerResolutionHelper::extractMemberMetadata($rawRef);

                while (true) {
                    if ($this->waitWhilePaused($controlChecker, $resumeNotice) === 'stopped') {
                        $stoppedReason = 'USER_STOPPED';
                        break 3;
                    }

                    if ($accountContexts[$accountIdx]['active'] === false || !$initContext($accountIdx)) {
                        $next = $findNextActiveIndex($accountIdx);
                        if ($next === null) {
                            $stoppedReason = $this->pickBestStopReason($accountContexts);
                            break 3;
                        }
                        $accountIdx = $next;
                        $addsSinceSwitch = 0;
                        continue;
                    }

                    $ctx = &$accountContexts[$accountIdx];
                    /** @var API $api */
                    $api = $ctx['api'];
                    $peer = $ctx['peer'];
                    $type = (string) $ctx['type'];
                    $chatId = (int) $ctx['chat_id'];
                    $activePhone = (string) $ctx['phone'];

                    $dialogsWarmed = (bool) $ctx['dialogs_warmed'];
                    $inputUser = $this->peerHelper->resolveInputUser($api, $rawRef, $dialogsWarmed);
                    $ctx['dialogs_warmed'] = $dialogsWarmed;

                    if ($inputUser === null) {
                        $failed++;
                        $processed++;
                        error_log(sprintf(
                            '[TelegramAdderBot:add_unresolved_user] phone=%s ref=%s',
                            $activePhone,
                            json_encode($rawRef, JSON_UNESCAPED_SLASHES) ?: ''
                        ));
                        $emitProgress(0, $activePhone);
                        break;
                    }

                    $retriedLocalPeer = false;
                    $retriedWithUsername = false;
                    $attempt = 0;

                    while (true) {
                        $innerResumeNotice = static fn(bool $isNowPaused) => $emitProgress(0, $activePhone);
                        if ($this->waitWhilePaused($controlChecker, $innerResumeNotice) === 'stopped') {
                            $stoppedReason = 'USER_STOPPED';
                            break 4;
                        }

                        $attempt++;
                        $rpcInvoked = true;
                        try {
                            $pipelineResult = $this->contactPipeline->execute(
                                $api,
                                $peer,
                                $type,
                                $chatId,
                                $inputUser,
                                $memberMeta,
                                $activePhone
                            );

                            $consecutiveUsersTooMuch = 0;

                            if ($pipelineResult['outcome'] === 'privacy_restricted') {
                                $privacyRestricted++;
                                $processed++;
                                $emitProgress(0, $activePhone);
                                break 2;
                            }

                            $added++;
                            $processed++;
                            $ctx['added_count']++;
                            $addsSinceSwitch++;
                            $emitProgress(0, $activePhone);

                            $activeCount = $countActiveAccounts();
                            if ($activeCount > 1) {
                                if ($ctx['added_count'] >= self::MULTI_ACCOUNT_PER_ACCOUNT_CAP) {
                                    $ctx['active'] = false;
                                    $ctx['error'] = 'CAP_' . self::MULTI_ACCOUNT_PER_ACCOUNT_CAP;
                                    $next = $findNextActiveIndex($accountIdx);
                                    if ($next !== null) {
                                        $accountIdx = $next;
                                        $addsSinceSwitch = 0;
                                        $emitEvent('account_rotated', [
                                            'from_phone' => $activePhone,
                                            'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                            'reason' => 'CAP_' . self::MULTI_ACCOUNT_PER_ACCOUNT_CAP,
                                        ]);
                                    }
                                } elseif ($addsSinceSwitch >= self::ROTATE_AFTER_ADDS) {
                                    $next = $findNextActiveIndex($accountIdx);
                                    if ($next !== null && $next !== $accountIdx) {
                                        $accountIdx = $next;
                                        $addsSinceSwitch = 0;
                                        $emitEvent('account_rotated', [
                                            'from_phone' => $activePhone,
                                            'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                            'reason' => 'BATCH_ROTATION',
                                        ]);
                                    }
                                }
                            }

                            break 2;
                        } catch (Throwable $e) {
                            $classified = TelegramErrorClassifier::classifyThrowable($e);
                            $rpc = $classified['code'];
                            $bucket = $classified['bucket'];

                            if ($bucket === 'already_in') {
                                $consecutiveUsersTooMuch = 0;
                                $alreadyIn++;
                                $processed++;
                                $emitProgress(0, $activePhone);
                                break 2;
                            }

                            if ($bucket === 'privacy_restricted') {
                                $consecutiveUsersTooMuch = 0;
                                $privacyRestricted++;
                                $processed++;
                                $emitProgress(0, $activePhone);
                                break 2;
                            }

                            if (str_contains(strtoupper($rpc), 'PEER_FLOOD')) {
                                $flood++;
                                $ctx['active'] = false;
                                $ctx['error'] = 'PEER_FLOOD';
                                error_log(sprintf('[TelegramAdderBot:add_peer_flood] phone=%s target=%s', $activePhone, $target));
                                $emitEvent('rpc_limit', [
                                    'phone' => $activePhone,
                                    'code' => 'PEER_FLOOD',
                                    'phase' => 'invite',
                                ]);
                                $emitProgress(0, $activePhone);

                                $next = $findNextActiveIndex($accountIdx);
                                if ($next !== null && $retriedAccounts < $poolSize) {
                                    $accountIdx = $next;
                                    $addsSinceSwitch = 0;
                                    $retriedAccounts++;
                                    $emitEvent('account_rotated', [
                                        'from_phone' => $activePhone,
                                        'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                        'reason' => 'PEER_FLOOD',
                                    ]);
                                    break; // Retry same target on next account
                                }

                                $stoppedReason = 'PEER_FLOOD';
                                break 4;
                            }

                            $wait = $classified['flood_wait_seconds'];
                            if ($wait > 0 || str_contains(strtoupper($rpc), 'FLOOD_WAIT')) {
                                $wait = max(1, $wait);
                                $flood++;
                                $emitEvent('rpc_limit', [
                                    'phone' => $activePhone,
                                    'code' => 'FLOOD_WAIT_' . $wait,
                                    'phase' => 'invite',
                                ]);
                                $emitProgress(0, $activePhone);

                                if ($countActiveAccounts() > 1 && $wait > 3 && $retriedAccounts < $poolSize) {
                                    $ctx['active'] = false;
                                    $ctx['error'] = 'FLOOD_WAIT_' . $wait;
                                    $next = $findNextActiveIndex($accountIdx);
                                    if ($next !== null) {
                                        $accountIdx = $next;
                                        $addsSinceSwitch = 0;
                                        $retriedAccounts++;
                                        $emitEvent('account_rotated', [
                                            'from_phone' => $activePhone,
                                            'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                            'reason' => 'FLOOD_WAIT_' . $wait,
                                        ]);
                                        break;
                                    }
                                }

                                if ($wait <= 45 && $attempt === 1) {
                                    $waitStatus = $this->waitSecondsWithCountdown(
                                        $wait + 1,
                                        $controlChecker,
                                        static fn(int $sec) => $emitProgress($sec, $activePhone)
                                    );
                                    if ($waitStatus === 'stopped') {
                                        $stoppedReason = 'USER_STOPPED';
                                        break 4;
                                    }
                                    continue;
                                }

                                $ctx['active'] = false;
                                $ctx['error'] = 'FLOOD_WAIT_' . $wait;
                                $stoppedReason = 'FLOOD_WAIT_' . $wait;
                                break 4;
                            }

                            if ($classified['is_peer_resolvable_retry']) {
                                $dialogsFlag = (bool) $ctx['dialogs_warmed'];
                                $rescued = $this->peerHelper->rescuePeerAfterInvalidError(
                                    $api,
                                    $rawRef,
                                    $dialogsFlag,
                                    $retriedLocalPeer,
                                    $retriedWithUsername
                                );
                                $ctx['dialogs_warmed'] = $dialogsFlag;
                                if ($rescued !== null) {
                                    $inputUser = $rescued;
                                    continue;
                                }
                            }

                            if ($classified['is_users_too_much']) {
                                $consecutiveUsersTooMuch++;

                                if ((int) ($ctx['participants_count'] ?? 0) === 0) {
                                    try {
                                        $freshFull = $api->getFullInfo($peer);
                                        $ctx['participants_count'] = (int) ($freshFull['full']['participants_count'] ?? 0);
                                        $freshChat = is_array($freshFull['Chat'] ?? null) ? $freshFull['Chat'] : [];
                                        if ($freshChat !== []) {
                                            $ctx['is_broadcast'] = $type === 'channel'
                                                || (!empty($freshChat['broadcast']) && empty($freshChat['megagroup']));
                                        }
                                    } catch (Throwable $ignored) {
                                        // Best-effort capacity diagnostic
                                    }
                                }

                                $chatParticipants = (int) ($ctx['participants_count'] ?? 0);
                                $isBroadcastTarget = !empty($ctx['is_broadcast']);
                                $isKnown200Cap = ($isBroadcastTarget || $type === 'chat') && $chatParticipants >= 200;

                                error_log(sprintf(
                                    '[TelegramAdderBot:add_users_too_much] phone=%s target=%s type=%s broadcast=%d members=%d consecutive=%d',
                                    $activePhone,
                                    $target,
                                    $type,
                                    $isBroadcastTarget ? 1 : 0,
                                    $chatParticipants,
                                    $consecutiveUsersTooMuch
                                ));
                                $emitEvent('rpc_limit', [
                                    'phone' => $activePhone,
                                    'code' => 'USERS_TOO_MUCH',
                                    'type' => $type,
                                    'is_broadcast' => $isBroadcastTarget,
                                    'participants_count' => $chatParticipants,
                                ]);

                                if ($isKnown200Cap) {
                                    $failed++;
                                    $processed++;
                                    $ctx['active'] = false;
                                    $ctx['error'] = 'USERS_TOO_MUCH';
                                    $customStoppedDiagnostic = $isBroadcastTarget
                                        ? sprintf('%s: Telegram caps direct invites to broadcast channels at 200 subscribers (current: %d). Use an invite link after 200 members.', $activePhone, $chatParticipants)
                                        : sprintf('%s: Basic Telegram groups are capped at 200 members (current: %d). Upgrade the group to a supergroup to add more.', $activePhone, $chatParticipants);
                                    $stoppedReason = 'USERS_TOO_MUCH';
                                    $emitProgress(0, $activePhone);
                                    break 4;
                                }

                                if ($countActiveAccounts() > 1 && $retriedAccounts < $poolSize && $consecutiveUsersTooMuch < 2) {
                                    $ctx['active'] = false;
                                    $ctx['error'] = 'USERS_TOO_MUCH';
                                    $next = $findNextActiveIndex($accountIdx);
                                    if ($next !== null) {
                                        $accountIdx = $next;
                                        $addsSinceSwitch = 0;
                                        $retriedAccounts++;
                                        $emitEvent('account_rotated', [
                                            'from_phone' => $activePhone,
                                            'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                            'reason' => 'USERS_TOO_MUCH',
                                        ]);
                                        break;
                                    }
                                }

                                $failed++;
                                $processed++;
                                $emitProgress(0, $activePhone);

                                if ($consecutiveUsersTooMuch >= 2) {
                                    $ctx['active'] = false;
                                    $ctx['error'] = 'USERS_TOO_MUCH';
                                    $customStoppedDiagnostic = sprintf(
                                        '%s: Target chat or account hit Telegram member/invite limit (USERS_TOO_MUCH, members=%d).',
                                        $activePhone,
                                        $chatParticipants
                                    );
                                    $stoppedReason = 'USERS_TOO_MUCH';
                                    break 4;
                                }

                                break 2;
                            }

                            if ($classified['is_account_fatal'] || ($classified['is_connection_error'] && !($e instanceof RPCErrorException))) {
                                $ctx['active'] = false;
                                $ctx['error'] = $rpc;
                                if ($classified['is_session_dead']) {
                                    $loggedOutSessions[] = $ctx['session_path'];
                                    $emitEvent('session_dead', [
                                        'phone' => $activePhone,
                                        'code' => $rpc,
                                    ]);
                                } else {
                                    $emitEvent('rpc_limit', [
                                        'phone' => $activePhone,
                                        'code' => $rpc,
                                        'phase' => 'invite',
                                    ]);
                                }
                                error_log(sprintf(
                                    '[TelegramAdderBot:add_account_failover] phone=%s target=%s err=%s',
                                    $activePhone,
                                    $target,
                                    $rpc
                                ));

                                $next = $findNextActiveIndex($accountIdx);
                                if ($next !== null && $retriedAccounts < $poolSize) {
                                    $accountIdx = $next;
                                    $addsSinceSwitch = 0;
                                    $retriedAccounts++;
                                    $emitEvent('account_rotated', [
                                        'from_phone' => $activePhone,
                                        'to_phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
                                        'reason' => $rpc,
                                    ]);
                                    break;
                                }

                                if (!$e instanceof RPCErrorException && $bucket === 'transient_retry') {
                                    $failed++;
                                    $processed++;
                                }
                                $stoppedReason = $rpc;
                                break 4;
                            }

                            $failed++;
                            $processed++;
                            error_log(sprintf('[TelegramAdderBot:add_rpc_skip] phone=%s err=%s', $activePhone, $rpc));
                            $emitProgress(0, $activePhone);
                            break 2;
                        }
                    }
                }

                if ($stoppedReason !== null) {
                    break 2;
                }

                if ($rpcInvoked && ($globalIndex + 1) < $total && $delaySeconds > 0) {
                    $activePhone = (string) ($accountContexts[$accountIdx]['phone'] ?? '');
                    $delayStatus = $this->waitSecondsWithCountdown(
                        $delaySeconds,
                        $controlChecker,
                        static fn(int $sec) => $emitProgress($sec, $activePhone)
                    );
                    if ($delayStatus === 'stopped') {
                        $stoppedReason = 'USER_STOPPED';
                        break 2;
                    }
                }
            }

            $chunksCompleted = $currentChunkIndex;
            foreach ($accountContexts as $ctxItem) {
                if ($ctxItem['api'] instanceof API) {
                    $this->syncSession($ctxItem['session_path']);
                }
            }

            $emitEvent('chunk_completed', [
                'chunk_index' => $currentChunkIndex,
                'total_chunks' => $totalChunks,
                'chunk_size' => $currentChunkSize,
                'processed' => $processed,
                'total' => $total,
                'added' => $added,
                'already_in' => $alreadyIn,
                'privacy_restricted' => $privacyRestricted,
                'flood' => $flood,
                'failed' => $failed,
                'phone' => (string) ($accountContexts[$accountIdx]['phone'] ?? ''),
            ]);

            if ($this->waitWhilePaused($controlChecker, $chunkPauseNotice) === 'stopped') {
                $stoppedReason = 'USER_STOPPED';
                break;
            }
        }

        unset($ctx);
        foreach ($accountContexts as $ctxItem) {
            if ($ctxItem['api'] instanceof API) {
                $this->syncSession($ctxItem['session_path']);
            }
        }

        $stoppedDiagnostic = $customStoppedDiagnostic;
        if ($stoppedDiagnostic === null && $stoppedReason !== null && $stoppedReason !== 'USER_STOPPED') {
            $stoppedDiagnostic = $this->buildStoppedDiagnostic($accountContexts);
        }

        return [
            'added' => $added,
            'already_in' => $alreadyIn,
            'privacy_restricted' => $privacyRestricted,
            'flood' => $flood,
            'failed' => $failed,
            'chunks_completed' => $chunksCompleted,
            'total_chunks' => $totalChunks,
            'chunk_size' => $effectiveChunkSize,
            'stopped_reason' => $stoppedReason,
            'stopped_diagnostic' => $stoppedDiagnostic,
            'logged_out_sessions' => array_values(array_unique($loggedOutSessions)),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $members
     * @param array<int, bool> $seen
     * @param array<int, mixed> $users
     */
    private function appendUsers(
        array &$members,
        array &$seen,
        array $users,
        string $groupTitle = '',
        string $groupId = ''
    ): void {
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
                'group' => $groupTitle,
                'group_id' => $groupId,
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
        callable $reportProgress,
        string $groupTitle,
        string $groupId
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

                $this->appendUsers($members, $seen, $users, $groupTitle, $groupId);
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
     * Also attempts getInfo(sender_uid) for senders missing from $history['users'] to capture access_hash.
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
        callable $reportProgress,
        string $groupTitle,
        string $groupId
    ): void {
        $offsetId = 0;
        $maxPages = 40; // Up to 4,000 recent messages
        $limit = 100;
        $extraResolveBudget = 120;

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
                $this->appendUsers($members, $seen, $users, $groupTitle, $groupId);
            }

            $messages = $history['messages'] ?? [];
            if (!is_array($messages) || $messages === []) {
                break;
            }

            // Mirror bd71zone.py message.from_user / resolve_peer for senders missing from $history['users']
            if ($extraResolveBudget > 0) {
                foreach ($messages as $msg) {
                    if ($extraResolveBudget <= 0) {
                        break;
                    }
                    if (!is_array($msg)) {
                        continue;
                    }
                    $senderUid = 0;
                    if (isset($msg['from_id']['user_id'])) {
                        $senderUid = (int) $msg['from_id']['user_id'];
                    } elseif (is_int($msg['from_id'] ?? null) && $msg['from_id'] > 0) {
                        $senderUid = (int) $msg['from_id'];
                    }
                    if ($senderUid <= 0 || isset($seen[$senderUid])) {
                        continue;
                    }

                    $extraResolveBudget--;
                    try {
                        $userInfo = $api->getInfo($senderUid);
                        if (is_array($userInfo['User'] ?? null)) {
                            $this->appendUsers($members, $seen, [$userInfo['User']], $groupTitle, $groupId);
                        }
                    } catch (Throwable $e) {
                        // Skip inaccessible sender peer
                    }
                }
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
                || str_contains($rpc, 'USER_DEACTIVATED')
            ) {
                throw $e;
            }
        }
    }

    /**
     * Polls control state while paused without dropping countdown position or crashing on transient errors.
     *
     * @param (callable(bool): void)|null $onPauseTransition
     */
    private function waitWhilePaused(?callable $controlChecker, ?callable $onPauseTransition = null): string
    {
        if ($controlChecker === null) {
            return 'running';
        }

        $wasPaused = false;
        $checkerFailures = 0;

        while (true) {
            try {
                $state = (string) $controlChecker();
                $checkerFailures = 0;
            } catch (Throwable $e) {
                $checkerFailures++;
                error_log('[TelegramAdderBot:control_check_warn] ' . $e->getMessage());
                if ($checkerFailures >= 5) {
                    return 'running';
                }
                sleep(1);
                continue;
            }

            if ($state === 'stopped') {
                return 'stopped';
            }
            if ($state !== 'paused') {
                if ($wasPaused && $onPauseTransition !== null) {
                    $onPauseTransition(false);
                }
                return 'running';
            }
            if (!$wasPaused) {
                $wasPaused = true;
                if ($onPauseTransition !== null) {
                    $onPauseTransition(true);
                }
            }
            sleep(1);
        }
    }

    /**
     * Sleeps $seconds while checking Pause/Stop every 1s and stepping live countdown 1..N.
     * Preserves exact step across pause -> resume transitions.
     *
     * @param callable(int): void $onCountdown
     */
    private function waitSecondsWithCountdown(int $seconds, ?callable $controlChecker, callable $onCountdown): string
    {
        if ($seconds <= 0) {
            return $this->waitWhilePaused($controlChecker);
        }

        for ($step = 1; $step <= $seconds; $step++) {
            $preStepNotice = static function (bool $isNowPaused) use ($onCountdown, $step): void {
                $onCountdown($step > 1 ? $step - 1 : 0);
            };
            if ($this->waitWhilePaused($controlChecker, $preStepNotice) === 'stopped') {
                return 'stopped';
            }

            $onCountdown($step);
            sleep(1);

            $postStepNotice = static function (bool $isNowPaused) use ($onCountdown, $step): void {
                $onCountdown($step);
            };
            if ($this->waitWhilePaused($controlChecker, $postStepNotice) === 'stopped') {
                return 'stopped';
            }
        }

        return 'running';
    }

    /** @param array<int, array<string, mixed>> $accountContexts */
    private function pickBestStopReason(array $accountContexts): string
    {
        foreach ($accountContexts as $ctx) {
            if (!empty($ctx['error']) && !str_starts_with((string) $ctx['error'], 'CAP_')) {
                return (string) $ctx['error'];
            }
        }
        return 'NO_ACTIVE_ACCOUNTS';
    }

    /** @param array<int, array<string, mixed>> $accountContexts */
    private function buildStoppedDiagnostic(array $accountContexts): string
    {
        $parts = [];
        foreach ($accountContexts as $ctx) {
            $err = (string) ($ctx['error'] ?? '');
            if ($err === '') {
                continue;
            }
            $parts[] = $ctx['phone'] . ': ' . $err;
        }
        return implode(' | ', array_slice($parts, 0, 5));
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

        SessionRecoveryHelper::prepareBeforeStart($sessionPath, $restoreFromDb, $this->accounts);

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

        return SessionRecoveryHelper::createWithRecovery(
            $sessionPath,
            $restoreFromDb,
            $this->accounts,
            static fn(): API => new API($sessionPath, $settings)
        );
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
