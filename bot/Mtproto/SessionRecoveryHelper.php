<?php

declare(strict_types=1);

namespace App\Mtproto;

use App\Storage\AccountRepository;
use Throwable;

/**
 * Validates MadelineProto session files (.safe.php, .lightState.php, .madeline)
 * before opening a client and recovers corrupted/missing local cache files cleanly
 * from the encrypted MySQL `mtproto_sessions` archive.
 */
final class SessionRecoveryHelper
{
    public static function hasLocalSessionArtifacts(string $sessionPath): bool
    {
        return file_exists($sessionPath)
            || file_exists($sessionPath . '.safe.php')
            || file_exists($sessionPath . '.lightState.php');
    }

    public static function areLocalArtifactsHealthy(string $sessionPath): bool
    {
        $phpArtifacts = [
            $sessionPath . '.safe.php',
            $sessionPath . '.lightState.php',
        ];

        $anyPresent = file_exists($sessionPath);

        foreach ($phpArtifacts as $artifact) {
            if (!is_file($artifact)) {
                continue;
            }
            $anyPresent = true;
            $size = @filesize($artifact);
            if ($size === false || $size < 16) {
                return false;
            }
            $head = @file_get_contents($artifact, false, null, 0, 256);
            if (!is_string($head) || !str_contains($head, '<?php')) {
                return false;
            }
        }

        if (is_file($sessionPath) && !is_dir($sessionPath)) {
            $size = @filesize($sessionPath);
            if ($size === false || $size === 0) {
                return false;
            }
        }

        return $anyPresent;
    }

    public static function prepareBeforeStart(
        string $sessionPath,
        bool $restoreFromDb,
        ?AccountRepository $accounts
    ): void {
        if ($accounts === null || !$restoreFromDb) {
            return;
        }

        if (!self::hasLocalSessionArtifacts($sessionPath)) {
            $accounts->restoreSessionByPath($sessionPath);
            return;
        }

        if (!self::areLocalArtifactsHealthy($sessionPath)) {
            error_log('[TelegramAdderBot:session_recover] Unhealthy local cache detected, restoring from DB: ' . basename($sessionPath));
            self::removeCorruptLocalFiles($sessionPath, $accounts);
            $accounts->restoreSessionByPath($sessionPath);
        }
    }

    /**
     * Instantiates an MTProto client, retrying once from clean MySQL backup if
     * corrupted local `.safe.php` / `.lightState.php` / IPC / autoloader state fails.
     *
     * @template T
     * @param callable(): T $clientFactory
     * @return T
     */
    public static function createWithRecovery(
        string $sessionPath,
        bool $restoreFromDb,
        ?AccountRepository $accounts,
        callable $clientFactory
    ): mixed {
        try {
            return $clientFactory();
        } catch (Throwable $firstError) {
            if ($accounts === null || !$restoreFromDb || !self::shouldAttemptCacheRebuild($firstError)) {
                throw $firstError;
            }

            error_log(sprintf(
                '[TelegramAdderBot:session_retry] Recovering session %s after %s: %s',
                basename($sessionPath),
                get_class($firstError),
                $firstError->getMessage()
            ));

            self::removeCorruptLocalFiles($sessionPath, $accounts);
            $accounts->restoreSessionByPath($sessionPath);

            if (!self::hasLocalSessionArtifacts($sessionPath)) {
                throw $firstError;
            }

            return $clientFactory();
        }
    }

    public static function shouldAttemptCacheRebuild(Throwable $e): bool
    {
        if ($e instanceof \ParseError || $e instanceof \TypeError) {
            return true;
        }

        $msg = strtolower($e->getMessage());
        $markers = [
            'lightstate',
            'safe.php',
            'classloader',
            'ipc',
            'stream',
            'unserialize',
            'corrupt',
            'could not connect to madelineproto',
            'syntax error',
            'unexpected end of file',
            'lock',
        ];

        foreach ($markers as $marker) {
            if (str_contains($msg, $marker)) {
                return true;
            }
        }

        return false;
    }

    private static function removeCorruptLocalFiles(string $sessionPath, AccountRepository $accounts): void
    {
        try {
            $accounts->purgeLocalSessionPath($sessionPath);
        } catch (Throwable $ignored) {
            // Best effort
        }
    }
}
