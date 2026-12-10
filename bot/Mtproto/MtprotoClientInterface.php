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
     * Adds user targets (user_id + access_hash or @username) directly to the target group or channel
     * via the MTProto user account (never sending DMs or join-request links) with configurable delays
     * and live Pause/Stop control.
     *
     * @param array<int, int|string|array{user_id?: int|string|null, access_hash?: int|string|null, username?: ?string, is_bot?: bool}> $memberRefs
     * @param callable(int, int): void $onProgress Called whenever a member is successfully added: ($addedCount, $totalCount)
     * @param (callable(): string)|null $controlChecker Returns 'running', 'paused', or 'stopped'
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
        callable $onProgress,
        ?callable $controlChecker = null
    ): array;
}
