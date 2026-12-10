<?php

declare(strict_types=1);

namespace App\Localization;

use App\Config\Config;

/**
 * Multi-language translator supporting English (en), Arabic (ar), Spanish (es),
 * Russian (ru), and Chinese (zh).
 */
final class Translator
{
    /** @var array<string, array<string, string>> */
    private array $catalog;

    public function __construct(?array $catalog = null)
    {
        $this->catalog = $catalog ?? require __DIR__ . '/messages.php';
    }

    public function normalizeLanguage(?string $lang, string $fallback = 'en'): string
    {
        $lang = strtolower(trim((string) $lang));
        if (in_array($lang, Config::SUPPORTED_LANGUAGES, true)) {
            return $lang;
        }
        return in_array($fallback, Config::SUPPORTED_LANGUAGES, true) ? $fallback : 'en';
    }

    /** @param array<string, string|int|float> $params */
    public function get(string $key, string $lang = 'en', array $params = []): string
    {
        $lang = $this->normalizeLanguage($lang);
        $template = $this->catalog[$lang][$key]
            ?? $this->catalog['en'][$key]
            ?? $key;

        if ($params === []) {
            return $template;
        }

        $replace = [];
        foreach ($params as $paramKey => $value) {
            $replace[':' . $paramKey] = (string) $value;
        }

        return strtr($template, $replace);
    }

    public function languageLabel(string $code): string
    {
        return match ($code) {
            'en' => 'English (EN)',
            'ar' => 'العربية (AR)',
            'es' => 'Español (ES)',
            'ru' => 'Русский (RU)',
            'zh' => '中文 (ZH)',
            default => strtoupper($code),
        };
    }
}
