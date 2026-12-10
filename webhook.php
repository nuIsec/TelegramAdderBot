<?php

declare(strict_types=1);

/**
 * Minimal Telegram Bot API webhook endpoint (strictly JSON API, zero web UI).
 */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

try {
    /** @var array<string, mixed> $container */
    $container = require __DIR__ . '/bot/bootstrap.php';
    $config = $container['config'];

    if ($config->webhookSecret !== '') {
        $headerSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        if (!hash_equals($config->webhookSecret, $headerSecret)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Forbidden']);
            exit;
        }
    }

    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || $rawBody === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Empty payload']);
        exit;
    }

    $update = json_decode($rawBody, true);
    if (!is_array($update)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
        exit;
    }

    $container['app']->handleUpdate($update);

    http_response_code(200);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    error_log('[TelegramBot Webhook] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
