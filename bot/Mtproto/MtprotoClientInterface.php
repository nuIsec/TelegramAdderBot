<?php

declare(strict_types=1);

namespace App\Mtproto;

/**
 * Contract for MTProto user-session operations ported from Python Telethon
 * (manager.py and run.py) to PHP (MadelineProto).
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
     * Extracts member records from a target group or channel, invoking $onProgress($percent, $collected, $total)
     * as extraction advances from 0% to 100%.
     *
     * @param callable(int, int, int): void $onProgress
     * @return array<int, array{user_id: int|string, username: string, first_name: string, last_name: string, is_bot: bool}>
     */
    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array;

    /**
     * Adds user IDs/usernames to the target group or channel with a configurable delay in seconds.
     *
     * @param array<int, int|string> $memberRefs
     * @param callable(int, int, int): void $onProgress
     * @return array{added: int, failed: int}
     */
    public function addMembers(
        string $sessionPath,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress
    ): array;
}
