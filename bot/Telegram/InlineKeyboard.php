<?php

declare(strict_types=1);

namespace App\Telegram;

/**
 * Helper for building clean, transparent/minimal inline keyboards.
 */
final class InlineKeyboard
{
    /**
     * @param array<int, array<int, array<string, string>>> $rows
     * @return array<string, mixed>
     */
    public static function make(array $rows): array
    {
        return [
            'inline_keyboard' => array_values(array_filter(
                $rows,
                static fn(array $row): bool => $row !== []
            )),
        ];
    }

    /** @return array<string, string> */
    public static function button(string $text, string $callbackData): array
    {
        return [
            'text' => $text,
            'callback_data' => $callbackData,
        ];
    }

    /** @return array<string, string> */
    public static function urlButton(string $text, string $url): array
    {
        return [
            'text' => $text,
            'url' => $url,
        ];
    }

    /**
     * Renders a continuous 10-block progress bar from 0% to 100%, e.g.:
     * ░░░░░░░░░░ 0%
     * ██░░░░░░░░ 20%
     * ██████████ 100%
     */
    public static function progressBar(int $percent): string
    {
        $clamped = max(0, min(100, $percent));
        $filled = (int) floor($clamped / 10);
        $empty = 10 - $filled;

        return str_repeat('█', $filled) . str_repeat('░', $empty) . ' ' . $clamped . '%';
    }
}
