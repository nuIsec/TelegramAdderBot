<?php

declare(strict_types=1);

/**
 * CLI long-polling runner for running the bot without a public HTTPS webhook:
 *   php poll.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

@ignore_user_abort(true);
@set_time_limit(0);

/** @var array<string, mixed> $container */
$container = require __DIR__ . '/bot/bootstrap.php';
$api = $container['api'];
$app = $container['app'];
$monitor = $container['monitor'];

fwrite(STDOUT, "Telegram Bot long-polling & 30s session monitor started...\n");

$offset = 0;
$lastMonitorAt = 0;
while (true) {
    try {
        if ((time() - $lastMonitorAt) >= 30) {
            $lastMonitorAt = time();
            try {
                $monitor->tickDueChecks(30);
            } catch (Throwable $monitorErr) {
                error_log('[TelegramAdderBot PollMonitor] ' . get_class($monitorErr) . ': ' . $monitorErr->getMessage());
            }
        }

        $updates = $api->getUpdates($offset, 25);
        foreach ($updates as $update) {
            $updateId = (int) ($update['update_id'] ?? 0);
            if ($updateId >= $offset) {
                $offset = $updateId + 1;
            }
            $app->handleUpdate($update);
        }
    } catch (Throwable $e) {
        error_log('[TelegramAdderBot Poll] ' . get_class($e) . ': ' . $e->getMessage());
        fwrite(STDERR, "[Poll Error] Check server error_log for details.\n");
        sleep(3);
    }
}
