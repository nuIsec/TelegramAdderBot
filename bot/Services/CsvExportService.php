<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Telegram\BotApiClient;
use RuntimeException;

/**
 * Generates temporary UTF-8 ids.csv files (PHP 8.6 compliant with explicit $escape),
 * delivers them via Telegram Bot API, and immediately deletes the CSV file from
 * server storage right after sending.
 */
final class CsvExportService
{
    private const CSV_SEPARATOR = ',';
    private const CSV_ENCLOSURE = '"';
    private const CSV_ESCAPE = '\\';

    public function __construct(
        private readonly Config $config,
        private readonly BotApiClient $api,
    ) {
    }

    /**
     * @param array<int, array{
     *   user_id: int|string,
     *   access_hash?: int|string,
     *   username?: string,
     *   first_name?: string,
     *   last_name?: string,
     *   status?: string,
     *   is_bot?: bool
     * }> $members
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
            throw new RuntimeException('Unable to create temporary export file.');
        }

        try {
            // Write UTF-8 BOM so international names render properly in Excel & spreadsheet viewers
            fwrite($fp, "\xEF\xBB\xBF");

            $headerResult = fputcsv(
                $fp,
                ['user_id', 'access_hash', 'username', 'first_name', 'last_name', 'status', 'is_bot'],
                self::CSV_SEPARATOR,
                self::CSV_ENCLOSURE,
                self::CSV_ESCAPE
            );
            if ($headerResult === false) {
                throw new RuntimeException('Failed to write CSV header.');
            }

            foreach ($members as $member) {
                $rowResult = fputcsv(
                    $fp,
                    [
                        $this->cleanCsvCell((string) ($member['user_id'] ?? '')),
                        $this->cleanCsvCell((string) ($member['access_hash'] ?? '')),
                        $this->cleanCsvCell((string) ($member['username'] ?? '')),
                        $this->cleanCsvCell((string) ($member['first_name'] ?? '')),
                        $this->cleanCsvCell((string) ($member['last_name'] ?? '')),
                        $this->cleanCsvCell((string) ($member['status'] ?? '')),
                        !empty($member['is_bot']) ? 'true' : 'false',
                    ],
                    self::CSV_SEPARATOR,
                    self::CSV_ENCLOSURE,
                    self::CSV_ESCAPE
                );
                if ($rowResult === false) {
                    throw new RuntimeException('Failed to write CSV member row.');
                }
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
     * Parses member targets (user_id, access_hash, username) from uploaded ids.csv or teammember.csv payloads.
     * Supports header-based mapping as well as legacy headerless CSVs.
     *
     * @return array<int, array{user_id: ?int, access_hash: string, username: ?string}>
     */
    public function parseIdsFromCsvContent(string $content, bool $excludeBots = true): array
    {
        $normalized = $this->ensureUtf8($content);
        if (str_starts_with($normalized, "\xEF\xBB\xBF")) {
            $normalized = substr($normalized, 3);
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($normalized)) ?: [];
        $targets = [];
        $seen = [];

        $colMap = null;

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if ($index === 0 && str_starts_with($trimmed, "\xEF\xBB\xBF")) {
                $trimmed = substr($trimmed, 3);
            }

            $cols = str_getcsv(
                $trimmed,
                self::CSV_SEPARATOR,
                self::CSV_ENCLOSURE,
                self::CSV_ESCAPE
            );

            if ($index === 0) {
                $detected = $this->detectHeaderMap($cols);
                if ($detected !== null) {
                    $colMap = $detected;
                    continue;
                }
            }

            $userId = null;
            $accessHash = '';
            $username = null;
            $isBot = false;

            if ($colMap !== null) {
                if (isset($colMap['is_bot'])) {
                    $botVal = strtolower(trim((string) ($cols[$colMap['is_bot']] ?? '')));
                    $isBot = in_array($botVal, ['true', '1', 'yes'], true);
                }
                if ($excludeBots && $isBot) {
                    continue;
                }

                if (isset($colMap['user_id'])) {
                    $rawId = trim((string) ($cols[$colMap['user_id']] ?? ''));
                    if ($rawId !== '' && preg_match('/^\d+$/', $rawId)) {
                        $userId = (int) $rawId;
                    }
                }
                if (isset($colMap['access_hash'])) {
                    $rawHash = trim((string) ($cols[$colMap['access_hash']] ?? ''));
                    if ($rawHash !== '' && preg_match('/^-?\d+$/', $rawHash)) {
                        $accessHash = $rawHash;
                    }
                }
                if (isset($colMap['username'])) {
                    $rawUser = ltrim(trim((string) ($cols[$colMap['username']] ?? '')), '@');
                    if ($rawUser !== '' && preg_match('/^[A-Za-z0-9_]{3,}$/', $rawUser)) {
                        $username = '@' . $rawUser;
                    }
                }
            } else {
                // Headerless or legacy CSV fallback
                $c0 = trim((string) ($cols[0] ?? ''));
                $c1 = trim((string) ($cols[1] ?? ''));
                $c2 = trim((string) ($cols[2] ?? ''));

                if ($c0 !== '' && preg_match('/^\d+$/', $c0)) {
                    $userId = (int) $c0;
                    if ($c1 !== '' && preg_match('/^-?\d+$/', $c1)) {
                        $accessHash = $c1;
                        $candUser = ltrim($c2, '@');
                        if ($candUser !== '' && preg_match('/^[A-Za-z0-9_]{3,}$/', $candUser)) {
                            $username = '@' . $candUser;
                        }
                    } elseif ($c1 !== '' && preg_match('/^@?[A-Za-z0-9_]{3,}$/', $c1)) {
                        $username = '@' . ltrim($c1, '@');
                    }
                } elseif ($c0 !== '' && preg_match('/^@?[A-Za-z0-9_]{3,}$/', $c0)) {
                    $username = '@' . ltrim($c0, '@');
                } elseif ($c1 !== '' && preg_match('/^@?[A-Za-z0-9_]{3,}$/', $c1)) {
                    $username = '@' . ltrim($c1, '@');
                }
            }

            if ($userId === null && $username === null) {
                continue;
            }

            $dedupeKey = $userId !== null ? 'id:' . $userId : 'u:' . strtolower((string) $username);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $targets[] = [
                'user_id' => $userId,
                'access_hash' => $accessHash,
                'username' => $username,
            ];
        }

        return $targets;
    }

    /**
     * @param array<int, ?string> $cols
     * @return array<string, int>|null
     */
    private function detectHeaderMap(array $cols): ?array
    {
        $map = [];
        foreach ($cols as $idx => $rawHeader) {
            $norm = strtolower(trim((string) $rawHeader));
            $norm = str_replace(['-', ' '], '_', $norm);

            if (in_array($norm, ['user_id', 'user_ids', 'userid', 'id', 'uid', 'telegram_id'], true)) {
                $map['user_id'] = (int) $idx;
            } elseif (in_array($norm, ['access_hash', 'accesshash', 'hash'], true)) {
                $map['access_hash'] = (int) $idx;
            } elseif (in_array($norm, ['username', 'user_name'], true)) {
                $map['username'] = (int) $idx;
            } elseif (in_array($norm, ['is_bot', 'bot'], true)) {
                $map['is_bot'] = (int) $idx;
            }
        }

        if (!isset($map['user_id']) && !isset($map['username'])) {
            return null;
        }

        return $map;
    }

    private function cleanCsvCell(string $value): string
    {
        $utf8 = $this->ensureUtf8($value);
        // Strip NUL and control chars except tab
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $utf8);
        return $cleaned ?? $utf8;
    }

    private function ensureUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $converted = @mb_convert_encoding($value, 'UTF-8', 'UTF-8,ISO-8859-1,Windows-1256,Windows-1251');
        return is_string($converted) ? $converted : $value;
    }
}
