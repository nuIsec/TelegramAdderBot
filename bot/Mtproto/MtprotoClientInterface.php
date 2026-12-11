<?php

declare(strict_types=1);

namespace App\Mtproto;

/**
 * Contract for MTProto user-session operations ported from Python Telethon/Pyrogram
 * (main.py and bd71zone.py) to PHP (MadelineProto).
 */
interface MtprotoClientInterface
{
    public const DEFAULT_CHUNK_SIZE = 30;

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
     * Logs out an authorized MTProto session cleanly via auth->logOut() and purges stored/local session artifacts.
     */
    public function logOutSession(string $sessionPath): void;

    /**
     * Extracts member records (including access_hash, group, group_id, and status) from a target group or channel,
     * falling back to search queries and message-history sender scraping when member lists are hidden.
     *
     * @param callable(int, int, int): void $onProgress
     * @return array<int, array{
     *   user_id: int|string,
     *   access_hash: string,
     *   username: string,
     *   first_name: string,
     *   last_name: string,
     *   group: string,
     *   group_id: string,
     *   status: string,
     *   is_bot: bool
     * }>
     */
    public function extractMembers(string $sessionPath, string $target, callable $onProgress): array;

    /**
     * Adds user targets (user_id + access_hash or @username) in sequential 30-member chunks
     * directly to the target group or channel via one or more MTProto user accounts
     * (with automatic rotation on flood/admin/session limits), configurable per-add delays
     * with 1..N second progress updates, and live Pause/Stop control.
     *
     * @param string|string[] $sessionPaths Ordered list of session paths (primary first) or single session path
     * @param array<int, int|string|array{user_id?: int|string|null, access_hash?: int|string|null, username?: ?string, is_bot?: bool}> $memberRefs
     * @param callable(array{
     *   processed: int,
     *   added: int,
     *   already_in: int,
     *   privacy_restricted: int,
     *   failed: int,
     *   total: int,
     *   flood: int,
     *   errors: int,
     *   chunk_index: int,
     *   total_chunks: int,
     *   chunk_size: int,
     *   countdown: int,
     *   delay: int,
     *   active_phone: string
     * }): void $onProgress
     * @param (callable(): string)|null $controlChecker Returns 'running', 'paused', or 'stopped'
     * @param (callable(string, array<string, mixed>): void)|null $onEvent Structured per-job log events
     * @return array{
     *   added: int,
     *   already_in: int,
     *   privacy_restricted: int,
     *   flood: int,
     *   failed: int,
     *   chunks_completed: int,
     *   total_chunks: int,
     *   chunk_size: int,
     *   stopped_reason: ?string,
     *   stopped_diagnostic: ?string,
     *   logged_out_sessions: string[]
     * }
     */
    public function addMembers(
        string|array $sessionPaths,
        string $target,
        array $memberRefs,
        int $delaySeconds,
        callable $onProgress,
        ?callable $controlChecker = null,
        ?callable $onEvent = null,
        int $chunkSize = self::DEFAULT_CHUNK_SIZE
    ): array;
}
