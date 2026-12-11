<?php

declare(strict_types=1);

namespace App\Mtproto;

use danog\MadelineProto\RPCErrorException;
use Throwable;

/**
 * Pure RPC & MTProto error classifier ported from Python Telethon/Pyrogram
 * (main.py and bd71zone.py) plus modern Telegram MTProto layer responses.
 * Maps exceptions and RPC codes into counter buckets, flood waits, peer-rescue flags,
 * and account/session failover decisions without side effects.
 */
final class TelegramErrorClassifier
{
    public static function extractRpcOrMessage(Throwable $e): string
    {
        if ($e instanceof RPCErrorException) {
            return (string) $e->rpc;
        }

        $msg = trim($e->getMessage());
        if (preg_match('/\b([A-Z][A-Z0-9_]{3,})\b/', $msg, $m)) {
            return $m[1];
        }

        return $msg !== '' ? mb_substr($msg, 0, 120, 'UTF-8') : get_class($e);
    }

    /**
     * @return array{
     *   code: string,
     *   bucket: string,
     *   flood_wait_seconds: int,
     *   is_account_fatal: bool,
     *   is_session_dead: bool,
     *   is_peer_resolvable_retry: bool,
     *   is_hidden_members_error: bool,
     *   is_connection_error: bool,
     *   is_contact_benign: bool,
     *   is_users_too_much: bool
     * }
     */
    public static function classifyThrowable(Throwable $e): array
    {
        $rawCode = $e instanceof RPCErrorException
            ? (string) $e->rpc
            : self::extractRpcOrMessage($e);
        $combined = trim($rawCode . ' ' . $e->getMessage());

        return self::classifyCode($combined, $rawCode);
    }

    /**
     * @return array{
     *   code: string,
     *   bucket: string,
     *   flood_wait_seconds: int,
     *   is_account_fatal: bool,
     *   is_session_dead: bool,
     *   is_peer_resolvable_retry: bool,
     *   is_hidden_members_error: bool,
     *   is_connection_error: bool,
     *   is_contact_benign: bool,
     *   is_users_too_much: bool
     * }
     */
    public static function classifyCode(string $codeOrMessage, ?string $preferredCode = null): array
    {
        $upper = strtoupper(trim($codeOrMessage));
        $lower = strtolower(trim($codeOrMessage));
        $code = $preferredCode !== null && trim($preferredCode) !== ''
            ? trim($preferredCode)
            : (preg_match('/\b([A-Z][A-Z0-9_]{3,})\b/', $upper, $m) ? $m[1] : mb_substr(trim($codeOrMessage), 0, 120, 'UTF-8'));

        $floodSeconds = 0;
        if (preg_match('/(?:FLOOD_WAIT|FLOOD_PREMIUM_WAIT|SLOWMODE_WAIT)_(\d+)/', $upper, $m)) {
            $floodSeconds = (int) $m[1];
        }

        $isSessionDead = self::containsAny($upper, [
            'AUTH_KEY_UNREGISTERED',
            'AUTH_KEY_INVALID',
            'AUTH_KEY_DUPLICATED',
            'AUTH_KEY_PERM_EMPTY',
            'AUTH_KEY_',
            'SESSION_REVOKED',
            'SESSION_EXPIRED',
            'SESSION_PASSWORD_NEEDED',
            'USER_DEACTIVATED',
            'USER_DEACTIVATED_BAN',
            'PHONE_NUMBER_BANNED',
            'SAVED SESSION IS NOT AUTHORIZED',
            'THIS SESSION WAS LOGGED OUT',
            'NOT AUTHORIZED',
            'NOT LOGGED IN',
            'UNAUTHORIZED',
        ]);

        $isAccountFatal = $isSessionDead || self::containsAny($upper, [
            'PEER_FLOOD',
            'CHAT_ADMIN_REQUIRED',
            'CHAT_ADMIN_INVITE_REQUIRED',
            'CHAT_WRITE_FORBIDDEN',
            'CHAT_FORBIDDEN',
            'USER_BANNED_IN_CHANNEL',
            'CHANNEL_PRIVATE',
            'CHANNEL_INVALID',
            'USER_NOT_PARTICIPANT',
        ]);

        $isPeerRetry = self::containsAny($upper, [
            'USER_ID_INVALID',
            'PEER_ID_INVALID',
            'INPUT_USER_INVALID',
            'CONTACT_ID_INVALID',
            'USER_NOT_FOUND',
        ]);

        $isHiddenMembers = self::containsAny($upper, [
            'CHAT_ADMIN_REQUIRED',
            'CHANNEL_INVALID',
            'USER_NOT_PARTICIPANT',
            'CHAT_FORBIDDEN',
        ]);

        $isConnectionError = self::containsAny($lower, [
            'ipc',
            'stream',
            'connection',
            'timed out',
            'timeout',
            'disconnected',
            'broken pipe',
            'reset by peer',
            'went away',
            'could not connect',
        ]);

        $isContactBenign = self::containsAny($upper, [
            'USER_ALREADY_MUTUAL',
            'CONTACT_ALREADY_EXISTS',
        ]);

        $isUsersTooMuch = str_contains($upper, 'USERS_TOO_MUCH')
            && !str_contains($upper, 'USER_CHANNELS_TOO_MUCH');

        $bucket = 'error';
        if (str_contains($upper, 'USER_ALREADY_PARTICIPANT')) {
            $bucket = 'already_in';
        } elseif (self::containsAny($upper, [
            'USER_PRIVACY_RESTRICTED',
            'USER_NOT_MUTUAL_CONTACT',
            'USER_PRIVACY',
        ])) {
            $bucket = 'privacy_restricted';
        } elseif (str_contains($upper, 'PEER_FLOOD') || $floodSeconds > 0 || str_contains($upper, 'FLOOD_WAIT')) {
            $bucket = 'flood_protection';
        } elseif ($isSessionDead) {
            $bucket = 'session_dead';
        } elseif ($isAccountFatal) {
            $bucket = 'account_limit';
        } elseif ($isUsersTooMuch) {
            $bucket = 'capacity_limit';
        } elseif ($isPeerRetry) {
            $bucket = 'peer_retry';
        } elseif ($isConnectionError && !self::containsAny($upper, ['INPUT_USER_DEACTIVATED', 'USERNAME_NOT_OCCUPIED'])) {
            $bucket = 'transient_retry';
        } elseif (self::containsAny($upper, [
            'USER_CHANNELS_TOO_MUCH',
            'USER_KICKED',
            'INPUT_USER_DEACTIVATED',
            'USER_IS_BOT',
            'USER_BOT',
            'USERNAME_NOT_OCCUPIED',
            'USERNAME_INVALID',
            'PHONE_NUMBER_INVALID',
            'PHONE_NUMBER_UNOCCUPIED',
            'FIRSTNAME_INVALID',
            'CHAT_MEMBER_ADD_FAILED',
        ])) {
            $bucket = 'error';
        }

        return [
            'code' => $code,
            'bucket' => $bucket,
            'flood_wait_seconds' => $floodSeconds,
            'is_account_fatal' => $isAccountFatal,
            'is_session_dead' => $isSessionDead,
            'is_peer_resolvable_retry' => $isPeerRetry,
            'is_hidden_members_error' => $isHiddenMembers,
            'is_connection_error' => $isConnectionError,
            'is_contact_benign' => $isContactBenign,
            'is_users_too_much' => $isUsersTooMuch,
        ];
    }

    public static function isHiddenMembersError(string $rpc): bool
    {
        return self::containsAny(strtoupper($rpc), [
            'CHAT_ADMIN_REQUIRED',
            'CHANNEL_INVALID',
            'USER_NOT_PARTICIPANT',
            'CHAT_FORBIDDEN',
        ]);
    }

    public static function isSessionDeadError(string $codeOrMessage): bool
    {
        return self::classifyCode($codeOrMessage)['is_session_dead'];
    }

    public static function isAccountFatalAddError(string $rpc): bool
    {
        return self::classifyCode($rpc)['is_account_fatal'];
    }

    /** @param string[] $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }
        return false;
    }
}
