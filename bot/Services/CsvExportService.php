<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Telegram\BotApiClient;
use RuntimeException;

/**
 * Generates temporary ids.csv files, delivers them via Telegram Bot API,
 * and immediately deletes the CSV file from server storage right after sending.
 */
final class CsvExportService
{
    public function __construct(
        private readonly Config $config,
        private readonly BotApiClient $api,
    ) {
    }

    /**
     * @param array<int, array{user_id: int|string, username: string, first_name: string, last_name: string, is_bot: bool}> $members
     */
    public function sendAndDestroyIdsCsv(int|string $chatId, array $members, string $caption): void
    {
        if (!is_dir($this->config->exportsPath)) {
            @mkdir($this->config->exportsPath, 0750, true);
        }

        $tempPath = $this->config->exportsPath
            . DIRECTORY_SEPARATOR
            . 'ids_' . bin2hex(random_bytes(6)) . '.csv';

        $fp = @fopen($tempPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException("Unable to create temporary export file: {$tempPath}");
        }

        try {
            fputcsv($fp, ['user_id', 'username', 'first_name', 'last_name', 'is_bot']);
            foreach ($members as $member) {
                fputcsv($fp, [
                    (string) ($member['user_id'] ?? ''),
                    (string) ($member['username'] ?? ''),
                    (string) ($member['first_name'] ?? ''),
                    (string) ($member['last_name'] ?? ''),
                    !empty($member['is_bot']) ? 'true' : 'false',
                ]);
            }
            fclose($fp);
            $fp = null;

            $this->api->sendDocument($chatId, $tempPath, 'ids.csv', $caption);
        } finally {
            if (is_resource($fp)) {
                fclose($fp);
            }
            // Immediately delete ids.csv from server storage after sending (even on error)
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Parses user IDs or @usernames from an uploaded ids.csv payload.
     *
     * @return array<int, int|string>
     */
    public function parseIdsFromCsvContent(string $content): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        $refs = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $cols = str_getcsv($trimmed);
            $first = trim((string) ($cols[0] ?? ''));
            $second = trim((string) ($cols[1] ?? ''));

            if ($index === 0 && strtolower($first) === 'user_id') {
                continue;
            }

            $ref = null;
            if ($first !== '' && preg_match('/^\d+$/', $first)) {
                $ref = (int) $first;
            } elseif ($second !== '' && preg_match('/^@?[A-Za-z0-9_]{3,}$/', $second)) {
                $ref = str_starts_with($second, '@') ? $second : '@' . $second;
            }

            if ($ref !== null) {
                $key = (string) $ref;
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $refs[] = $ref;
                }
            }
        }

        return $refs;
    }
}
