<?php

declare(strict_types=1);

/**
 * CLI background worker for long-running MTProto tasks (ID extraction & member addition):
 *   php worker.php <job_id>
 *
 * Spawned asynchronously by BackgroundJobService during webhook requests so
 * Telegram webhook HTTP responses stay fast while live progress updates stream
 * to the chat and ids.csv is unlinked immediately after delivery.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$jobId = $argv[1] ?? '';
if ($jobId === '') {
    fwrite(STDERR, "Usage: php worker.php <job_id>\n");
    exit(1);
}

/** @var array<string, mixed> $container */
$container = require __DIR__ . '/bot/bootstrap.php';
$container['jobs']->runJob($jobId);
