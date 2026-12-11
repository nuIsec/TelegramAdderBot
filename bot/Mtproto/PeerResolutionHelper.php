<?php

declare(strict_types=1);

namespace App\Mtproto;

use danog\MadelineProto\API;
use danog\MadelineProto\RPCErrorException;
use RuntimeException;
use Throwable;

/**
 * Dedicated MTProto peer & access_hash resolution helper ported from
 * main.py (InputPeerUser, GetDialogsRequest warmup, target normalization)
 * and bd71zone.py (resolve_peer / PeerIdInvalid fallback recovery).
 */
final class PeerResolutionHelper
{
    /**
     * Normalizes raw CSV/DB/numeric/@username reference into structured metadata
     * for contact-add and peer resolution.
     *
     * @return array{
     *   user_id: ?int,
     *   access_hash: string,
     *   username: ?string,
     *   first_name: string,
     *   last_name: string
     * }
     */
    public static function extractMemberMetadata(mixed $rawRef): array
    {
        $uid = null;
        $accessHash = '';
        $username = null;
        $firstName = '';
        $lastName = '';

        if (is_array($rawRef)) {
            if (isset($rawRef['user_id']) && $rawRef['user_id'] !== null && $rawRef['user_id'] !== '') {
                $uid = (int) $rawRef['user_id'];
            }
            if (isset($rawRef['access_hash']) && $rawRef['access_hash'] !== null) {
                $candidateHash = trim((string) $rawRef['access_hash']);
                if ($candidateHash !== '' && preg_match('/^-?\d+$/', $candidateHash)) {
                    $accessHash = $candidateHash;
                }
            }
            if (!empty($rawRef['username'])) {
                $cleanUser = ltrim(trim((string) $rawRef['username']), '@');
                if ($cleanUser !== '') {
                    $username = '@' . $cleanUser;
                }
            }
            $firstName = trim((string) ($rawRef['first_name'] ?? ''));
            $lastName = trim((string) ($rawRef['last_name'] ?? ''));
        } elseif (is_int($rawRef) || (is_string($rawRef) && preg_match('/^\d+$/', trim($rawRef)))) {
            $uid = (int) $rawRef;
        } elseif (is_string($rawRef) && trim($rawRef) !== '') {
            $cleanUser = ltrim(trim($rawRef), '@');
            if ($cleanUser !== '') {
                $username = '@' . $cleanUser;
            }
        }

        // Telegram rejects contacts.addContact with FIRSTNAME_INVALID when first_name is empty
        $safeFirstName = $firstName !== ''
            ? mb_substr($firstName, 0, 64, 'UTF-8')
            : ($username !== null ? ltrim($username, '@') : ($uid !== null && $uid > 0 ? 'Member ' . $uid : 'Member'));
        $safeLastName = $lastName !== '' ? mb_substr($lastName, 0, 64, 'UTF-8') : '';

        return [
            'user_id' => $uid !== null && $uid > 0 ? $uid : null,
            'access_hash' => $accessHash,
            'username' => $username,
            'first_name' => $safeFirstName,
            'last_name' => $safeLastName,
        ];
    }

    /**
     * @return array{_: string, user_id: int, access_hash: int}|null
     */
    public static function buildInputUser(int $uid, string|int $accessHash): ?array
    {
        $hashStr = trim((string) $accessHash);
        if ($uid <= 0 || $hashStr === '' || $hashStr === '0' || preg_match('/^-?\d+$/', $hashStr) !== 1) {
            return null;
        }

        return [
            '_' => 'inputUser',
            'user_id' => $uid,
            'access_hash' => (int) $hashStr,
        ];
    }

    /**
     * Extracts an InputUser (user_id + access_hash) from a Telegram Updates / Chats / Users response.
     */
    public static function upgradeUserFromUpdates(mixed $updates, int $preferredUserId = 0): mixed
    {
        if (!is_array($updates)) {
            return null;
        }
        $users = $updates['users'] ?? null;
        if (!is_array($users) || $users === []) {
            return null;
        }

        foreach ($users as $user) {
            if (!is_array($user) || empty($user['id'])) {
                continue;
            }
            $uid = (int) $user['id'];
            if ($preferredUserId > 0 && $uid !== $preferredUserId) {
                continue;
            }
            $built = self::buildInputUser($uid, $user['access_hash'] ?? '');
            if ($built !== null) {
                return $built;
            }
        }

        return null;
    }

    public function resolveInputUser(API $api, mixed $rawRef, bool &$dialogsWarmed): mixed
    {
        $meta = self::extractMemberMetadata($rawRef);
        $uid = $meta['user_id'];
        $accessHash = $meta['access_hash'];
        $username = $meta['username'];

        if ($uid !== null) {
            $built = self::buildInputUser($uid, $accessHash);
            if ($built !== null) {
                return $built;
            }

            $localPeer = $this->resolveUserIdViaLocalPeer($api, $uid);
            if ($localPeer !== null) {
                return $localPeer;
            }

            if (!$dialogsWarmed) {
                $this->warmDialogsSafely($api, $dialogsWarmed);
                $localPeer = $this->resolveUserIdViaLocalPeer($api, $uid);
                if ($localPeer !== null) {
                    return $localPeer;
                }
            }
        }

        if ($username !== null) {
            return $this->resolveUsernameOnly($api, $username);
        }

        if ($uid !== null && $uid > 0) {
            return $uid;
        }

        return null;
    }

    /**
     * Attempts cross-account peer recovery when Telegram rejects a cached user_id/access_hash
     * with PEER_ID_INVALID or USER_ID_INVALID.
     */
    public function rescuePeerAfterInvalidError(
        API $api,
        mixed $rawRef,
        bool &$dialogsWarmed,
        bool &$retriedLocalPeer,
        bool &$retriedWithUsername
    ): mixed {
        $meta = self::extractMemberMetadata($rawRef);
        $uid = $meta['user_id'];
        $username = $meta['username'];
        $originalHash = $meta['access_hash'];

        if (!$retriedLocalPeer && $uid !== null && $uid > 0) {
            $retriedLocalPeer = true;
            if (!$dialogsWarmed) {
                $this->warmDialogsSafely($api, $dialogsWarmed);
            }
            $localPeer = $this->resolveUserIdViaLocalPeer($api, $uid);
            if ($localPeer !== null) {
                $newHash = is_array($localPeer) ? (string) ($localPeer['access_hash'] ?? '') : '';
                if ($originalHash === '' || ($newHash !== '' && $newHash !== $originalHash)) {
                    return $localPeer;
                }
            }
        }

        if (!$retriedWithUsername && $username !== null) {
            $retriedWithUsername = true;
            $resolvedByName = $this->resolveUsernameOnly($api, $username);
            if ($resolvedByName !== null) {
                return $resolvedByName;
            }
        }

        return null;
    }

    public function resolveUserIdViaLocalPeer(API $api, int $uid): mixed
    {
        if ($uid <= 0) {
            return null;
        }

        try {
            $userInfo = $api->getInfo($uid);
            $resolvedHash = $userInfo['User']['access_hash'] ?? null;
            if ($resolvedHash !== null && $resolvedHash !== '') {
                return self::buildInputUser($uid, (string) $resolvedHash);
            }
        } catch (Throwable $e) {
            // Fall through
        }

        return null;
    }

    public function resolveUsernameOnly(API $api, string $username): mixed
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
                return self::buildInputUser($resolvedId, (string) $resolvedHash);
            }
        } catch (Throwable $e) {
            // Fall through to contacts->resolveUsername
        }

        try {
            $resolved = $api->contacts->resolveUsername(username: $clean);
            $users = is_array($resolved['users'] ?? null) ? $resolved['users'] : [];
            if (is_array($users[0] ?? null) && !empty($users[0]['id']) && isset($users[0]['access_hash'])) {
                return self::buildInputUser((int) $users[0]['id'], (string) $users[0]['access_hash']);
            }
        } catch (Throwable $e) {
            // Fall back to @username string below
        }

        return '@' . $clean;
    }

    public function resolveTargetPeer(API $api, string $target): mixed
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
                if (!str_contains((string) $e->rpc, 'USER_ALREADY_PARTICIPANT')) {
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
    public function normalizeChatPeer(array $chat): mixed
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

    private function warmDialogsSafely(API $api, bool &$dialogsWarmed): void
    {
        $dialogsWarmed = true;
        try {
            $api->getDialogs();
        } catch (Throwable $e) {
            // Dialog warmup is best-effort
        }
    }
}
