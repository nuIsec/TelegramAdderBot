<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;

/**
 * Sanitizes exceptions before displaying error messages to end users in Telegram chat,
 * logging full details to server error_log while keeping Telegram RPC errors clear
 * and hiding raw SQL/filesystem internals.
 */
final class ErrorSanitizer
{
    public static function forUser(Throwable $e, string $context = 'bot'): string
    {
        $raw = trim($e->getMessage());
        error_log("[TelegramAdderBot:{$context}] " . get_class($e) . ': ' . $raw);

        // Hide database, PDO, filesystem paths, and encryption errors from end users
        $lower = strtolower($raw);
        if (
            str_contains($lower, 'sqlstate')
            || str_contains($lower, 'pdo')
            || str_contains($lower, 'mysql')
            || str_contains($lower, '/home/')
            || str_contains($lower, '/var/')
            || str_contains($lower, 'c:\\')
            || str_contains($lower, 'openssl')
            || str_contains($lower, 'stack trace')
        ) {
            return 'Internal service error. Please try again later.';
        }

        // Map common Telegram MTProto RPC codes to clear user-friendly hints
        if (preg_match('/FLOOD_WAIT_(\d+)/', $raw, $m)) {
            return "Telegram rate limit active (wait {$m[1]} seconds).";
        }
        if (str_contains($raw, 'PEER_FLOOD')) {
            return 'Telegram temporarily limited this account (PEER_FLOOD). Rest the account before trying again.';
        }
        if (str_contains($raw, 'PHONE_NUMBER_INVALID')) {
            return 'Invalid Telegram phone number.';
        }
        if (str_contains($raw, 'PHONE_NUMBER_BANNED')) {
            return 'This Telegram phone number is banned.';
        }
        if (str_contains($raw, 'PHONE_NUMBER_FLOOD')) {
            return 'Too many login attempts for this phone number. Please wait before trying again.';
        }
        if (str_contains($raw, 'API_ID_INVALID') || str_contains($raw, 'API_ID_PUBLISHED_FLOOD')) {
            return 'Invalid or restricted API_ID / API_HASH in .env.';
        }
        if (str_contains($raw, 'PHONE_CODE_INVALID') || str_contains($raw, 'PHONE_CODE_EXPIRED') || str_contains($raw, 'PHONE_CODE_EMPTY')) {
            return 'Verification code is invalid or expired.';
        }
        if (str_contains($raw, 'PASSWORD_HASH_INVALID')) {
            return 'Incorrect 2FA password.';
        }
        if (str_contains($raw, 'CHAT_ADMIN_REQUIRED') || str_contains($raw, 'CHAT_ADMIN_INVITE_REQUIRED')) {
            return 'Admin permission is required to invite members in this group or channel.';
        }
        if (str_contains($raw, 'CHAT_WRITE_FORBIDDEN') || str_contains($raw, 'USER_BANNED_IN_CHANNEL')) {
            return 'This account is restricted or banned from adding members to the target chat.';
        }
        if (str_contains($raw, 'CHANNEL_PRIVATE')) {
            return 'Target channel or group is private or inaccessible to this account.';
        }
        if (str_contains($raw, 'USERNAME_NOT_OCCUPIED') || str_contains($raw, 'USERNAME_INVALID')) {
            return 'The specified @username was not found.';
        }
        if (str_contains($raw, 'AUTH_KEY_') || str_contains($raw, 'SESSION_REVOKED') || str_contains($raw, 'SESSION_EXPIRED')) {
            return 'Session expired or revoked. Please re-add this account.';
        }
        if (
            $context === 'session_verify'
            && (
                str_contains($lower, 'ipc')
                || str_contains($lower, 'stream')
                || str_contains($lower, 'closed')
                || str_contains($lower, 'connection')
                || str_contains($lower, 'timed out')
                || str_contains($lower, 'disconnected')
            )
        ) {
            return 'Session connection interrupted or disconnected.';
        }
        if (
            str_contains($lower, 'could not connect to madelineproto')
            || str_contains($lower, 'ipc')
        ) {
            return 'Could not initialize Telegram MTProto worker. Please retry.';
        }

        if ($raw === '') {
            return 'Unexpected error. Please try again.';
        }

        return mb_substr($raw, 0, 220, 'UTF-8');
    }
}
