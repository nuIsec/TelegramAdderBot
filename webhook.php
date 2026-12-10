<?php

declare(strict_types=1);

/**
 * Telegram Bot API webhook endpoint (strictly JSON API, zero web UI).
 * Always returns HTTP 200 OK for processed updates (even on caught runtime
 * errors) so Telegram does not enter infinite webhook retry loops, while
 * logging full internal errors safely to server error_log.
 */

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

$jobs = null;

try {
    /** @var array<string, mixed> $container */
    $container = require __DIR__ . '/bot/bootstrap.php';
    $config = $container['config'];
    $jobs = $container['jobs'] ?? null;

    if ($config->webhookSecret !== '') {
        $headerSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        if (!hash_equals($config->webhookSecret, $headerSecret)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Forbidden']);
            exit;
        }
    }

    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || trim($rawBody) === '') {
        http_response_code(200);
        echo json_encode(['ok' => false]);
        exit;
    }

    $update = json_decode($rawBody, true);
    if (!is_array($update)) {
        error_log('[TelegramAdderBot Webhook] Malformed JSON payload received.');
        http_response_code(200);
        echo json_encode(['ok' => false]);
        exit;
    }

    $container['app']->handleUpdate($update);

    if ($jobs === null || !$jobs->isWebhookResponseFlushed()) {
        if (!headers_sent()) {
            http_response_code(200);
        }
        echo json_encode(['ok' => true]);
    }
} catch (Throwable $e) {
    error_log('[TelegramAdderBot Webhook] ' . get_class($e) . ': ' . $e->getMessage());
    if ($jobs === null || !$jobs->isWebhookResponseFlushed()) {
        if (!headers_sent()) {
            http_response_code(200);
        }
        echo json_encode(['ok' => false]);
    }
}
