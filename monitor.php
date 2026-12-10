<?php

declare(strict_types=1);

/**
 * CLI 30-second session verification monitor:
 *   php monitor.php         (continuous daemon checking every 30 seconds)
 *   php monitor.php --once  (single sweep for AlwaysData Scheduled Tasks / cron)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

@ignore_user_abort(true);
@set_time_limit(0);

$runOnce = in_array('--once', $argv ?? [], true);

/** @var array<string, mixed> $container */
$container = require __DIR__ . '/bot/bootstrap.php';
$monitor = $container['monitor'];

if ($runOnce) {
    $checked = $monitor->tickDueChecks(30);
    fwrite(STDOUT, sprintf("[%s] Verified %d due account session(s).\n", gmdate('c'), $checked));
    exit(0);
}

fwrite(STDOUT, "Telegram Adder Bot 30-second session monitor started...\n");

while (true) {
    $startedAt = time();
    try {
        $checked = $monitor->tickDueChecks(30);
        if ($checked > 0) {
            fwrite(STDOUT, sprintf("[%s] Verified %d due account session(s).\n", gmdate('c'), $checked));
        }
    } catch (Throwable $e) {
        error_log('[TelegramAdderBot Monitor] ' . get_class($e) . ': ' . $e->getMessage());
        fwrite(STDERR, "[Monitor Error] Check server error_log for details.\n");
    }

    $elapsed = time() - $startedAt;
    $sleepSeconds = max(1, 30 - $elapsed);
    sleep($sleepSeconds);
}
