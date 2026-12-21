<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Reads and writes the static browser i18n catalogs. The catalogs remain
 * ordinary JSON-shaped ES modules so the browser can keep loading them
 * directly without a locale API or per-request server translation.
 */
final class I18nCatalogService
{
    public const LOCALES = ['en', 'de', 'ru'];
    private string $rootDir;

    public function __construct(?string $rootDir = null)
    {
        $this->rootDir = rtrim($rootDir ?? dirname(__DIR__, 2), '/\\');
    }

    /** @return array{locales: array<int, array{id: string, label: string}>, stats: array<string, array{total: int, missing: int, stub: int, mismatch: int}>, keys: array<int, array<string, mixed>>} */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireAccess($ctx);
        $catalogs = [];
        foreach (self::LOCALES as $locale) {
            $catalogs[$locale] = $this->readCatalog($locale);
        }
        $english = $catalogs['en'];
        $allKeys = array_keys($english);
        foreach (self::LOCALES as $locale) {
            if ($locale === 'en') {
                continue;
            }
            foreach (array_keys($catalogs[$locale]) as $key) {
                if (!in_array($key, $allKeys, true)) {
                    $allKeys[] = $key;
                }
            }
        }
        $keys = [];
        $stats = [];
        foreach (self::LOCALES as $locale) {
            $stats[$locale] = ['total' => count($allKeys), 'missing' => 0, 'stub' => 0, 'mismatch' => 0];
        }
        foreach ($allKeys as $key) {
            $values = [];
            $states = [];
            $enValue = isset($english[$key]) ? (string) $english[$key] : '';
            foreach (self::LOCALES as $locale) {
                $present = array_key_exists($key, $catalogs[$locale]);
                $value = $present ? (string) $catalogs[$locale][$key] : '';
                $values[$locale] = $value;
                if (!$present || trim($value) === '') {
                    $states[$locale] = 'missing';
                    $stats[$locale]['missing']++;
                } elseif ($locale !== 'en' && $value === $enValue) {
                    $states[$locale] = 'stub';
                    $stats[$locale]['stub']++;
                } elseif ($locale !== 'en' && !$this->placeholdersMatch($enValue, $value)) {
                    $states[$locale] = 'mismatch';
                    $stats[$locale]['mismatch']++;
                } else {
                    $states[$locale] = 'ok';
                }
            }
            $keys[] = ['key' => $key, 'values' => $values, 'states' => $states];
        }
        usort($keys, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));
        return [
            'locales' => [
                ['id' => 'en', 'label' => 'English'],
                ['id' => 'de', 'label' => 'Deutsch'],
                ['id' => 'ru', 'label' => 'Русский'],
            ],
            'stats' => $stats,
            'keys' => $keys,
        ];
    }

    /** @param array<string, mixed> $input @return array{locale: string, updated: int, catalogSize: int} */
    public function update(AuthContextDTO $ctx, string $locale, array $input): array
    {
        $this->requireAccess($ctx);
        if (!in_array($locale, self::LOCALES, true)) {
            throw HttpException::validation(['locale' => 'Choose a supported locale.']);
        }
        $translations = $input['translations'] ?? null;
        if (!is_array($translations)) {
            throw HttpException::validation(['translations' => 'Provide a translations object.']);
        }
        $en = $this->readCatalog('en');
        $catalog = $this->readCatalog($locale);
        $updated = 0;
        foreach ($translations as $key => $value) {
            $key = (string) $key;
            if (!array_key_exists($key, $en)) {
                throw HttpException::validation(['translations' => "Unknown translation key: {$key}"]);
            }
            if (!is_string($value) && $value !== null) {
                throw HttpException::validation(['translations' => "Translation value for {$key} must be text."]);
            }
            $value = $value === null ? '' : (string) $value;
            if (mb_strlen($value) > 20000) {
                throw HttpException::validation(['translations' => "Translation value for {$key} is too long."]);
            }
            if ($locale === 'en') {
                if (trim($value) === '') {
                    throw HttpException::validation(['translations' => "English source text for {$key} cannot be empty."]);
                }
            } else {
                $enValue = (string) $en[$key];
                // An empty value is stored as the English stub so the catalog
                // keeps key/placeholder parity while the admin fills the gap.
                if ($value === '') {
                    $value = $enValue;
                } elseif (!$this->placeholdersMatch($enValue, $value)) {
                    throw HttpException::validation(['translations' => "Placeholder mismatch for {$key}: keep the same {placeholders} as English."]);
                }
            }
            if (($catalog[$key] ?? null) !== $value) {
                $updated++;
            }
            $catalog[$key] = $value;
        }
        // Keep every locale on the same key set; missing keys are stored as stubs.
        foreach ($en as $key => $enValue) {
            if (!array_key_exists($key, $catalog)) {
                $catalog[$key] = $locale === 'en' ? $enValue : (string) $enValue;
                $updated++;
            }
        }
        if ($updated > 0) {
            $this->writeCatalog($locale, $catalog);
        }
        return ['locale' => $locale, 'updated' => $updated, 'catalogSize' => count($catalog)];
    }

    private function requireAccess(AuthContextDTO $ctx): void
    {
        if (!$ctx->isMasterAdmin() && !$ctx->can('core:admin.i18n')) {
            throw HttpException::forbidden('Only master administrators can edit installation translations.');
        }
    }

    /** @return array<string, string> */
    private function readCatalog(string $locale): array
    {
        $path = $this->catalogPath($locale);
        if (!is_file($path)) {
            return [];
        }
        $source = (string) file_get_contents($path);
        if (!preg_match('/^\s*export\s+default\s+(\{[\s\S]*\})\s*;?\s*$/', $source, $matches)) {
            throw new HttpException(500, 'i18n_catalog_invalid', "Locale catalog {$locale} is not in the expected format.");
        }
        $decoded = json_decode($matches[1], true);
        if (!is_array($decoded)) {
            throw new HttpException(500, 'i18n_catalog_invalid', "Locale catalog {$locale} could not be parsed.");
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }
        return $out;
    }

    /** @param array<string, string> $catalog */
    private function writeCatalog(string $locale, array $catalog): void
    {
        $path = $this->catalogPath($locale);
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new HttpException(500, 'i18n_write_failed', 'The locale catalog directory is not writable.');
        }
        $lines = ['export default {'];
        $entries = array_keys($catalog);
        $last = count($entries) - 1;
        foreach ($entries as $index => $key) {
            $line = '  ' . json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . ': ' . json_encode((string) $catalog[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $lines[] = $line . ($index < $last ? ',' : '');
        }
        $lines[] = '};';
        $lines[] = '';
        $tmp = tempnam($dir, '.i18n-');
        if ($tmp === false) {
            throw new HttpException(500, 'i18n_write_failed', 'Unable to create a temporary locale catalog file.');
        }
        try {
            if (file_put_contents($tmp, implode("\n", $lines), LOCK_EX) === false) {
                throw new HttpException(500, 'i18n_write_failed', 'Unable to write the locale catalog.');
            }
            @chmod($tmp, 0644);
            if (!@rename($tmp, $path)) {
                throw new HttpException(500, 'i18n_write_failed', 'Unable to replace the locale catalog.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function catalogPath(string $locale): string
    {
        return $this->rootDir . '/public/assets/js/i18n/locales/' . $locale . '.js';
    }

    private function placeholdersOf(string $value): string
    {
        preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $value, $matches);
        $names = array_values(array_unique($matches[1] ?? []));
        sort($names);
        return implode(',', $names);
    }

    private function placeholdersMatch(string $english, string $translated): bool
    {
        return $this->placeholdersOf($english) === $this->placeholdersOf($translated);
    }
}
