<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Pure-PHP .env file loader (no external dependency required).
 * Loads variables into $_ENV, $_SERVER, and putenv() without overwriting
 * variables already defined in the OS environment.
 */
final class EnvLoader
{
    public static function load(string $envFile): void
    {
        if (!is_file($envFile) || !is_readable($envFile)) {
            return;
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }

            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $eqPos));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            $rawValue = trim(substr($trimmed, $eqPos + 1));
            $value = self::parseValue($rawValue);

            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        $first = $raw[0];
        $last = $raw[strlen($raw) - 1];

        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $inner = substr($raw, 1, -1);
            if ($first === '"') {
                $inner = str_replace(['\\n', '\\r', '\\t', '\\"', '\\\\'], ["\n", "\r", "\t", '"', '\\'], $inner);
            }
            return $inner;
        }

        $hashPos = strpos($raw, ' #');
        if ($hashPos !== false) {
            $raw = substr($raw, 0, $hashPos);
        }

        return trim($raw);
    }
}
