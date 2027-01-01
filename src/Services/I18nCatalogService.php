<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Reads and writes installation translation sources:
 *  - static browser UI catalogs under public/assets/js/i18n/locales/
 *  - localized text blocks embedded in config/forms/*.json
 *
 * Form labels/help/placeholders live in the form data structure itself and
 * technical or user-created strings stay literal and never enter either file.
 */
final class I18nCatalogService
{
    public const LOCALES = ['en', 'de', 'ru'];
    private string $rootDir;

    public function __construct(?string $rootDir = null, private readonly ?AuthorizationService $authorization = null)
    {
        $this->rootDir = rtrim($rootDir ?? dirname(__DIR__, 2), '/\\');
    }

    /** @return array{locales: array<int, array{id: string, label: string}>, stats: array<string, array{total: int, missing: int, stub: int, mismatch: int}>, keys: array<int, array<string, mixed>>} */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireAccess($ctx, 'read');
        $catalogs = [];
        foreach (self::LOCALES as $locale) {
            $catalogs[$locale] = $this->readCatalog($locale);
        }
        $formRows = $this->collectFormRows();
        $rows = [];
        $seen = [];
        foreach ($catalogs['en'] as $key => $enValue) {
            $values = [];
            foreach (self::LOCALES as $locale) {
                $values[$locale] = array_key_exists($key, $catalogs[$locale]) ? (string) $catalogs[$locale][$key] : '';
            }
            $rows[] = ['key' => (string) $key, 'values' => $values, 'source' => 'catalog'];
            $seen[(string) $key] = true;
        }
        foreach ($formRows as $row) {
            if (isset($seen[$row['key']])) {
                continue;
            }
            $rows[] = ['key' => $row['key'], 'values' => $row['values'], 'source' => 'form'];
            $seen[$row['key']] = true;
        }
        $stats = [];
        foreach (self::LOCALES as $locale) {
            $stats[$locale] = ['total' => count($rows), 'missing' => 0, 'stub' => 0, 'mismatch' => 0];
        }
        foreach ($rows as &$row) {
            $enValue = (string) ($row['values']['en'] ?? '');
            $states = [];
            foreach (self::LOCALES as $locale) {
                $value = (string) ($row['values'][$locale] ?? '');
                if (trim($value) === '') {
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
            $row['states'] = $states;
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));
        return [
            'locales' => [
                ['id' => 'en', 'label' => 'English'],
                ['id' => 'de', 'label' => 'Deutsch'],
                ['id' => 'ru', 'label' => 'Русский'],
            ],
            'stats' => $stats,
            'keys' => $rows,
            'access' => $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'core_i18n')
                : ['read' => true, 'update' => true],
        ];
    }

    /** @param array<string, mixed> $input @return array{locale: string, updated: int, catalogSize: int} */
    public function update(AuthContextDTO $ctx, string $locale, array $input): array
    {
        $this->requireAccess($ctx, 'update');
        if (!in_array($locale, self::LOCALES, true)) {
            throw HttpException::validation(['locale' => 'Choose a supported locale.']);
        }
        $translations = $input['translations'] ?? null;
        if (!is_array($translations)) {
            throw HttpException::validation(['translations' => 'Provide a translations object.']);
        }
        $en = $this->readCatalog('en');
        $catalog = $this->readCatalog($locale);
        $forms = $this->loadForms();
        $formRows = $this->collectFormRows($forms);
        $dirtyForms = [];
        $dirtyCatalog = false;
        $updated = 0;
        foreach ($translations as $key => $value) {
            $key = (string) $key;
            if (!is_string($value) && $value !== null) {
                throw HttpException::validation(['translations' => "Translation value for {$key} must be text."]);
            }
            $value = $value === null ? '' : (string) $value;
            if (mb_strlen($value) > 20000) {
                throw HttpException::validation(['translations' => "Translation value for {$key} is too long."]);
            }
            if (isset($formRows[$key])) {
                $row = $formRows[$key];
                $enValue = (string) $row['values']['en'];
                if ($locale === 'en') {
                    if (trim($value) === '') {
                        throw HttpException::validation(['translations' => "English source text for {$key} cannot be empty."]);
                    }
                } else {
                    if ($value === '') {
                        $value = $enValue;
                    } elseif (!$this->placeholdersMatch($enValue, $value)) {
                        throw HttpException::validation(['translations' => "Placeholder mismatch for {$key}: keep the same {placeholders} as English."]);
                    }
                }
                if ((string) ($row['values'][$locale] ?? '') !== $value) {
                    $updated++;
                }
                $this->setFormValue($forms[$row['form']], $row['path'], $locale, $value);
                $dirtyForms[$row['form']] = true;
                continue;
            }
            if (!array_key_exists($key, $en)) {
                throw HttpException::validation(['translations' => "Unknown translation key: {$key}"]);
            }
            if ($locale === 'en') {
                if (trim($value) === '') {
                    throw HttpException::validation(['translations' => "English source text for {$key} cannot be empty."]);
                }
            } else {
                $enValue = (string) $en[$key];
                if ($value === '') {
                    $value = $enValue;
                } elseif (!$this->placeholdersMatch($enValue, $value)) {
                    throw HttpException::validation(['translations' => "Placeholder mismatch for {$key}: keep the same {placeholders} as English."]);
                }
            }
            if (($catalog[$key] ?? null) !== $value) {
                $updated++;
                $catalog[$key] = $value;
                $dirtyCatalog = true;
            }
        }
        if ($locale !== 'en') {
            foreach ($en as $key => $enValue) {
                if (!array_key_exists($key, $catalog)) {
                    $catalog[$key] = (string) $enValue;
                    $dirtyCatalog = true;
                    $updated++;
                }
            }
        }
        if ($dirtyCatalog) {
            $this->writeCatalog($locale, $catalog);
        }
        foreach (array_keys($dirtyForms) as $formName) {
            $this->writeForm($formName, $forms[$formName]);
        }
        return ['locale' => $locale, 'updated' => $updated, 'catalogSize' => count($catalog) + count($formRows)];
    }

    private function requireAccess(AuthContextDTO $ctx, string $operation = 'update'): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_i18n', $operation, CorePolicies::tenantObject($ctx->tenant->id, 'catalog'))
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.i18n'));
        if (!$allowed) {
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
        $json = (string) preg_replace('/,\s*([}\]])/', '$1', $matches[1]);
        $decoded = json_decode($json, true);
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
        $this->atomicWrite($path, implode("\n", $lines));
    }

    /** @return array<string, array<string, mixed>> */
    private function loadForms(): array
    {
        $out = [];
        $dir = $this->formsDir();
        if (!is_dir($dir)) {
            return [];
        }
        foreach ((glob($dir . '/*.json') ?: []) as $file) {
            $name = basename($file, '.json');
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $out[$name] = $decoded;
            }
        }
        return $out;
    }

    /** @param array<string, array<string, mixed>>|null $forms @return array<string, array<string, mixed>> */
    private function collectFormRows(?array $forms = null): array
    {
        $forms ??= $this->loadForms();
        $rows = [];
        $used = [];
        foreach ($forms as $formName => $data) {
            $this->walkForm($data, $formName, [], [], $rows, $used);
        }
        return $rows;
    }

    /** @param array<string, mixed> $node @param array<int, int|string> $path @param array<int, string> $tokens @param array<string, array<string, mixed>> $rows @param array<string, bool> $used */
    private function walkForm(array &$node, string $formName, array $path, array $tokens, array &$rows, array &$used): void
    {
        foreach ($node as $prop => &$value) {
            if (is_string($prop) && $this->isLocalizedText($value)) {
                $tokenPath = implode('.', array_map([$this, 'token'], [...$tokens, (string) $prop]));
                $key = 'forms.' . $formName . '.' . $tokenPath;
                $base = $key;
                $n = 2;
                while (isset($used[$key])) {
                    $key = $base . '.' . $n++;
                }
                $used[$key] = true;
                $rows[$key] = [
                    'key' => $key,
                    'form' => $formName,
                    'path' => [...$path, $prop],
                    'values' => [
                        'en' => (string) ($value['en'] ?? ''),
                        'de' => (string) ($value['de'] ?? ''),
                        'ru' => (string) ($value['ru'] ?? ''),
                    ],
                ];
                continue;
            }
            if (is_array($value)) {
                if (array_is_list($value)) {
                    $seenTokens = [];
                    foreach ($value as $index => &$item) {
                        $token = null;
                        if (is_array($item)) {
                            foreach (['id', 'name', 'value'] as $idKey) {
                                if (isset($item[$idKey]) && is_scalar($item[$idKey])) {
                                    $token = $this->token((string) $item[$idKey]);
                                    break;
                                }
                            }
                        }
                        $token ??= (string) $index;
                        $baseToken = $token;
                        $n = 2;
                        while (isset($seenTokens[$token])) {
                            $token = $baseToken . '_' . $n++;
                        }
                        $seenTokens[$token] = true;
                        if (is_array($item)) {
                            $this->walkForm($item, $formName, [...$path, $prop, $index], [...$tokens, (string) $prop, $token], $rows, $used);
                        }
                    }
                    unset($item);
                } else {
                    $this->walkForm($value, $formName, [...$path, $prop], [...$tokens, (string) $prop], $rows, $used);
                }
            }
        }
        unset($value);
    }

    /** @param array<string, mixed> $form @param array<int, int|string> $path */
    private function setFormValue(array &$form, array $path, string $locale, string $value): void
    {
        $node = &$form;
        foreach ($path as $step) {
            if (!is_array($node) || !array_key_exists($step, $node)) {
                throw new HttpException(500, 'i18n_write_failed', 'Translation target disappeared.');
            }
            $node = &$node[$step];
        }
        if (!is_array($node)) {
            $node = ['en' => (string) $node];
        }
        $node[$locale] = $value;
        if (!isset($node['en'])) {
            $node['en'] = $value;
        }
    }

    /** @param array<string, mixed> $data */
    private function writeForm(string $formName, array $data): void
    {
        if (preg_match('/^[a-z0-9_]+$/', $formName) !== 1) {
            throw new HttpException(500, 'i18n_write_failed', 'Invalid form name.');
        }
        $path = $this->formsDir() . '/' . $formName . '.json';
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new HttpException(500, 'i18n_write_failed', 'Unable to encode form translation data.');
        }
        // Normalise PHP's 4-space pretty indentation to the repository's 2 spaces.
        $json = preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 4) * 2), $json) ?? $json;
        $this->atomicWrite($path, $json . "\n");
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new HttpException(500, 'i18n_write_failed', 'The translation target directory is not writable.');
        }
        $tmp = tempnam($dir, '.i18n-');
        if ($tmp === false) {
            throw new HttpException(500, 'i18n_write_failed', 'Unable to create a temporary translation file.');
        }
        try {
            if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
                throw new HttpException(500, 'i18n_write_failed', 'Unable to write the translation file.');
            }
            @chmod($tmp, 0644);
            if (!@rename($tmp, $path)) {
                throw new HttpException(500, 'i18n_write_failed', 'Unable to replace the translation file.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** @param array<string, mixed> $value */
    private function isLocalizedText(mixed $value): bool
    {
        if (!is_array($value) || !isset($value['en']) || !is_string($value['en'])) {
            return false;
        }
        return array_key_exists('de', $value) || array_key_exists('ru', $value);
    }

    private function token(string $value): string
    {
        $token = preg_replace('/[^A-Za-z0-9_-]+/', '_', $value) ?? $value;
        return trim($token, '_') ?: 'item';
    }

    private function catalogPath(string $locale): string
    {
        return $this->rootDir . '/public/assets/js/i18n/locales/' . $locale . '.js';
    }

    private function formsDir(): string
    {
        return $this->rootDir . '/config/forms';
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
