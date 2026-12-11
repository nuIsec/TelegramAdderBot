<?php

declare(strict_types=1);

namespace App\Telegram;

use CURLFile;
use RuntimeException;

/**
 * Lightweight Telegram Bot API client powered by ext-curl.
 */
final class BotApiClient
{
    private string $baseUrl;
    private string $fileBaseUrl;

    /** @var array<string, mixed>|null */
    private ?array $cachedMe = null;

    public function __construct(private readonly string $botToken)
    {
        $this->baseUrl = "https://api.telegram.org/bot{$botToken}/";
        $this->fileBaseUrl = "https://api.telegram.org/file/bot{$botToken}/";
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = [], int $timeout = 30, int $attempt = 0, bool $retryOn429 = true): array
    {
        $ch = curl_init($this->baseUrl . $method);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        try {
            $payload = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => $payload !== false ? $payload : '{}',
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $timeout,
            ]);

            $raw = curl_exec($ch);
            $err = curl_error($ch);
        } finally {
            $ch = null;
        }

        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException("Telegram Bot API request failed ({$method}): {$err}");
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON response from Telegram Bot API ({$method}).");
        }

        if (empty($decoded['ok'])) {
            $desc = (string) ($decoded['description'] ?? 'Unknown error');
            $code = (int) ($decoded['error_code'] ?? 0);
            $retryAfter = (int) ($decoded['parameters']['retry_after'] ?? 0);
            if ($retryOn429 && $code === 429 && $retryAfter > 0 && $retryAfter <= 5 && $attempt < 1) {
                sleep($retryAfter);
                return $this->call($method, $params, $timeout, $attempt + 1, $retryOn429);
            }
            throw new RuntimeException("Telegram API error [{$code}] on {$method}: {$desc}");
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>
     */
    public function sendMessage(
        int|string $chatId,
        string $text,
        ?array $replyMarkup = null,
        ?string $parseMode = null
    ): array {
        $params = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($parseMode !== null && $parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }
        return $this->call('sendMessage', $params);
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<string, mixed>|null
     */
    public function editMessageText(
        int|string $chatId,
        int $messageId,
        string $text,
        ?array $replyMarkup = null,
        ?string $parseMode = null,
        bool $retryOn429 = true
    ): ?array {
        $params = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($parseMode !== null && $parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }

        try {
            return $this->call('editMessageText', $params, 30, 0, $retryOn429);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'message is not modified')) {
                return null;
            }
            throw $e;
        }
    }

    public function deleteMessage(int|string $chatId, int $messageId): bool
    {
        if ($messageId <= 0) {
            return false;
        }

        try {
            $this->call('deleteMessage', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
            return true;
        } catch (RuntimeException $e) {
            // Message may already be deleted, >48h old, or inaccessible; ignore safely.
            return false;
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, string $text = '', bool $showAlert = false): void
    {
        $params = ['callback_query_id' => $callbackQueryId];
        if ($text !== '') {
            $params['text'] = $text;
            $params['show_alert'] = $showAlert;
        }
        try {
            $this->call('answerCallbackQuery', $params);
        } catch (RuntimeException $e) {
            // Callback query may already have expired; ignore safely.
        }
    }

    /** @return array<string, mixed> */
    public function sendDocument(
        int|string $chatId,
        string $filePath,
        string $uploadName = 'ids.csv',
        string $caption = ''
    ): array {
        if (!is_file($filePath)) {
            throw new RuntimeException('Document file does not exist for upload.');
        }

        $ch = curl_init($this->baseUrl . 'sendDocument');
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL for sendDocument.');
        }

        $postFields = [
            'chat_id' => (string) $chatId,
            'document' => new CURLFile($filePath, 'text/csv', $uploadName),
        ];
        if ($caption !== '') {
            $postFields['caption'] = $caption;
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POSTFIELDS => $postFields,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 60,
            ]);

            $raw = curl_exec($ch);
            $err = curl_error($ch);
        } finally {
            $ch = null;
        }

        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException("sendDocument failed: {$err}");
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['ok'])) {
            $desc = is_array($decoded) ? (string) ($decoded['description'] ?? 'Unknown error') : 'Invalid JSON';
            throw new RuntimeException("sendDocument API error: {$desc}");
        }

        return $decoded;
    }

    /** @return array<string, mixed> */
    public function getMe(): array
    {
        if ($this->cachedMe === null) {
            $res = $this->call('getMe');
            $this->cachedMe = is_array($res['result'] ?? null) ? $res['result'] : [];
        }
        return $this->cachedMe;
    }

    public function getBotId(): int
    {
        $parts = explode(':', $this->botToken, 2);
        if (isset($parts[0]) && ctype_digit($parts[0])) {
            return (int) $parts[0];
        }
        $me = $this->getMe();
        return (int) ($me['id'] ?? 0);
    }

    /** @return array<string, mixed> */
    public function getChat(int|string $chatId): array
    {
        $res = $this->call('getChat', ['chat_id' => $chatId]);
        return is_array($res['result'] ?? null) ? $res['result'] : [];
    }

    /** @return array<string, mixed> */
    public function getChatMember(int|string $chatId, int $userId): array
    {
        $res = $this->call('getChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
        return is_array($res['result'] ?? null) ? $res['result'] : [];
    }

    public function downloadFile(string $fileId): string
    {
        $res = $this->call('getFile', ['file_id' => $fileId]);
        $filePath = (string) ($res['result']['file_path'] ?? '');
        if ($filePath === '') {
            throw new RuntimeException('Telegram did not return a file_path.');
        }

        $ch = curl_init($this->fileBaseUrl . ltrim($filePath, '/'));
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL for downloadFile.');
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ]);
            $data = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
        } finally {
            $ch = null;
        }

        if (!is_string($data) || $httpCode >= 400) {
            throw new RuntimeException("Failed to download file (HTTP {$httpCode}): {$err}");
        }
        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    public function getUpdates(int $offset = 0, int $timeout = 25): array
    {
        $res = $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query'],
        ], $timeout + 10);

        return is_array($res['result'] ?? null) ? $res['result'] : [];
    }
}
