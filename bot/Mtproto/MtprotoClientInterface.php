<?php

declare(strict_types=1);

namespace App\Mtproto;

/**
 * Contract for MTProto user-session operations ported from Python Telethon/Pyrogram
 * (main.py and bd71zone.py) to PHP (MadelineProto).
 */
interface MtprotoClientInterface
{
    public function isAvailable(): bool;

    /**
     * Initiates user-account login and requests Telegram to send the OTP code.
     *
     * @return array{status: string, label?: string, username?: ?string}
     */
    public function startPhoneLogin(string $sessionPath, string $phone): array;

    /**
     * Completes phone code verification.
     *
     * @return array{status: string, label?: string, username?: ?string}
     */
    public function submitPhoneCode(string $sessionPath, string $code): array;

    /**
     * Completes 2FA password verification when required.
     *
     * @return array{status: string, label?: string, username?: ?string}
     */
    public function submitTwoFactorPassword(string $sessionPath, string $password): array;

    /**
     * Verifies whether a stored session is currently authorized.
     *
     * @return array{authorized: bool, label: string, username: ?string}
     */
    public function checkSession(string $sessionPath): array;

    /**
     * Extracts member records (including access_hash and status) from a target group or channel,
     * falling back to search queries and message-history sender scraping when member lists are hidden.
     *
     * @param callable(int, int, int): void $onProgress
     * @return array<int, array{
     *   user_id: int|string,
     *   access_hash: string,
     *   username: string,
     *   first_name: string,
     *   last_name: string,
     *   status: string,
     *   is_bot: bool
     * }>
     */
    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array;

    /**
     * Adds user targets (user_id + access_hash or @username) to the target group or channel
     * with a configurable delay in seconds and detailed Telegram RPC error tracking.
     *
     * @param array<int, int|string|array{user_id?: int|string|null, access_hash?: int|string|null, username?: ?string, is_bot?: bool}> $memberRefs
     * @param callable(int, int, int): void $onProgress
     * @return array{
     *   added: int,
     *   already_in: int,
     *   privacy_restricted: int,
     *   failed: int,
     *   stopped_reason: ?string
     * }
     */
    public function addMembers(
        string $sessionPath,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress
    ): array;
}
