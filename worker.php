<?php

declare(strict_types=1);

/**
 * CLI background worker for long-running MTProto tasks (ID extraction & member addition):
 *   php worker.php <job_id>
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

@ignore_user_abort(true);
@set_time_limit(0);

$jobId = $argv[1] ?? '';
if ($jobId === '') {
    fwrite(STDERR, "Usage: php worker.php <job_id>\n");
    exit(1);
}

try {
    /** @var array<string, mixed> $container */
    $container = require __DIR__ . '/bot/bootstrap.php';
    $container['jobs']->runJob($jobId);
} catch (Throwable $e) {
    error_log('[TelegramAdderBot Worker] ' . get_class($e) . ': ' . $e->getMessage());
    exit(1);
}
