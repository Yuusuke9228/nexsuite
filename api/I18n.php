<?php

final class AppLocale
{
    private const SUPPORTED = ['ja', 'en', 'vi', 'th', 'id', 'zh-CN', 'es'];
    private static ?string $current = null;

    public static function resolve(?array $payload = null): string
    {
        $candidates = [
            $_GET['lang'] ?? null,
            $_GET['locale'] ?? null,
            $_GET['language_code'] ?? null,
            is_array($payload) ? ($payload['lang'] ?? null) : null,
            is_array($payload) ? ($payload['locale'] ?? null) : null,
            is_array($payload) ? ($payload['content_language_code'] ?? null) : null,
            $_SERVER['HTTP_X_APP_LANGUAGE'] ?? null,
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
            defined('APP_DEFAULT_LOCALE') ? APP_DEFAULT_LOCALE : null,
            getenv('APP_DEFAULT_LOCALE') ?: null,
            getenv('APP_LANG') ?: null,
        ];

        foreach ($candidates as $candidate) {
            $resolved = self::normalize($candidate);
            if ($resolved !== null) {
                self::$current = $resolved;
                return $resolved;
            }
        }

        self::$current = 'ja';
        return self::$current;
    }

    public static function current(): string
    {
        return self::$current ?: 'ja';
    }

    public static function normalize($value): ?string
    {
        $raw = trim(strtolower(str_replace('_', '-', strval($value ?? ''))));
        if ($raw === '') {
            return null;
        }

        $parts = preg_split('/[,;]/', $raw);
        $first = trim(strval($parts[0] ?? ''));
        if ($first === '') {
            return null;
        }

        if (preg_match('/^(ja|en|vi|th|id|es)(?:-[a-z0-9]+)?$/', $first, $matches)) {
            return $matches[1];
        }

        if (str_starts_with($first, 'ja')) {
            return 'ja';
        }
        if (str_starts_with($first, 'en')) {
            return 'en';
        }
        if (str_starts_with($first, 'vi')) {
            return 'vi';
        }
        if (str_starts_with($first, 'th')) {
            return 'th';
        }
        if (str_starts_with($first, 'id')) {
            return 'id';
        }
        if ($first === 'zh' || str_starts_with($first, 'zh-')) {
            return 'zh-CN';
        }
        if (str_starts_with($first, 'es')) {
            return 'es';
        }

        return null;
    }

    public static function isSupported(string $locale): bool
    {
        return in_array($locale, self::SUPPORTED, true);
    }
}

final class AppTranslator
{
    private string $locale;
    private string $fallbackLocale;
    private array $catalog;
    private array $fallbackCatalog;

    private const MESSAGE_KEYS = [
        'message',
        'error',
        'reason',
        'hint',
        'warning',
        'details',
        'status_message',
        'status_label',
    ];

    public function __construct(string $locale)
    {
        $this->locale = AppLocale::isSupported($locale) ? $locale : 'ja';
        $this->fallbackLocale = 'ja';
        $this->catalog = $this->loadCatalog($this->locale);
        $this->fallbackCatalog = $this->locale === $this->fallbackLocale
            ? $this->catalog
            : $this->loadCatalog($this->fallbackLocale);
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function translate(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $this->locale === 'ja') {
            return $value;
        }

        $translated = $this->catalog['exact'][$trimmed]
            ?? $this->fallbackCatalog['exact'][$trimmed]
            ?? null;

        if ($translated === null || $translated === '') {
            return $value;
        }

        return str_replace($trimmed, $translated, $value);
    }

    public function localizePayload($payload)
    {
        if (is_array($payload)) {
            $localized = [];
            foreach ($payload as $key => $value) {
                if (is_string($value) && in_array(strval($key), self::MESSAGE_KEYS, true)) {
                    $localized[$key] = $this->translate($value);
                    continue;
                }

                if (is_array($value)) {
                    $localized[$key] = $this->localizePayload($value);
                    continue;
                }

                $localized[$key] = $value;
            }
            return $localized;
        }

        return $payload;
    }

    public function localizeJsonString(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $raw;
        }

        return json_encode(
            $this->localizePayload($decoded),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private function loadCatalog(string $locale): array
    {
        $path = dirname(__DIR__) . '/locales/ui/' . $locale . '.json';
        if (!is_file($path)) {
            return ['exact' => [], 'keys' => []];
        }

        $decoded = json_decode(strval(file_get_contents($path)), true);
        if (!is_array($decoded)) {
            return ['exact' => [], 'keys' => []];
        }

        return [
            'exact' => is_array($decoded['exact'] ?? null) ? $decoded['exact'] : [],
            'keys' => is_array($decoded['keys'] ?? null) ? $decoded['keys'] : [],
        ];
    }
}
