<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

/**
 * Authenticated AES-256-GCM encryption helper for protecting sensitive session
 * payloads and section/state secrets stored in the SQL database.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';
    private string $key;

    public function __construct(string $rawKey, string $fallbackEntropy = '')
    {
        $trimmed = trim($rawKey);
        if ($trimmed !== '') {
            if (str_starts_with($trimmed, 'base64:')) {
                $decoded = base64_decode(substr($trimmed, 7), true);
                if ($decoded !== false && strlen($decoded) >= 32) {
                    $this->key = substr($decoded, 0, 32);
                    return;
                }
            }
            $this->key = hash('sha256', $trimmed, true);
            return;
        }

        if ($fallbackEntropy === '') {
            throw new RuntimeException('Encryption key entropy is missing.');
        }

        $this->key = hash_hmac('sha256', 'telegram-bot-db-session-vault', $fallbackEntropy, true);
    }

    public function encrypt(string $plaintext): string
    {
        if (!function_exists('openssl_encrypt')) {
            throw new RuntimeException('The ext-openssl PHP extension is required for encrypted session storage.');
        }

        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new RuntimeException('Failed to encrypt session payload.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $encoded): string
    {
        if (!function_exists('openssl_decrypt')) {
            throw new RuntimeException('The ext-openssl PHP extension is required for encrypted session storage.');
        }

        if (!str_starts_with($encoded, self::PREFIX)) {
            throw new RuntimeException('Unsupported encrypted payload format.');
        }

        $raw = base64_decode(substr($encoded, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new RuntimeException('Corrupted encrypted payload.');
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new RuntimeException('Failed to decrypt session payload (authentication tag mismatch).');
        }

        return $plaintext;
    }
}
