<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use TinyTickets\Core\HttpException;

/**
 * Validation, encryption and public projection for a tenant's storage profile.
 *
 * A profile has a default tenant volume (JSON directory, SQLite file or
 * dedicated PostgreSQL database), a tenant blob store and optional per-app
 * bindings. An app binding can override the record backend (separate file or
 * database) and/or the blob location/region; every binding remains owned by
 * exactly one tenant. Credentials/DSNs live only in encrypted config payloads
 * on the platform control record and are never returned by APIs or exports.
 */
final class TenantStorageProfile
{
    public const DRIVERS = ['json', 'sqlite', 'pgsql'];
    public const APP_ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    /** @return array<string, mixed> */
    public static function default(): array
    {
        return [
            'driver' => 'json',
            'region' => 'local',
            'state' => 'active',
            'blobRegion' => 'local',
        ];
    }

    public static function encryptConfig(array $config, string $secret): string
    {
        return Crypto::encrypt((string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $secret);
    }

    /** @return array<string, mixed> */
    public static function decryptConfig(?string $encrypted, string $secret): array
    {
        if (!is_string($encrypted) || $encrypted === '') {
            return [];
        }
        $raw = Crypto::decrypt($encrypted, $secret);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $existingConfig
     * @param array<string, mixed>|null $existingStorage
     * @param array<string, array<string, mixed>> $existingBindings decrypted app binding configs
     * @return array<string, mixed>
     */
    public static function normalize(array $input, array $existingConfig = [], ?array $existingStorage = null, array $existingBindings = []): array
    {
        $driver = strtolower(trim((string) ($input['driver'] ?? ($existingStorage['driver'] ?? 'json'))));
        if (!in_array($driver, self::DRIVERS, true)) {
            throw HttpException::validation(['driver' => 'Select json, sqlite or pgsql storage.']);
        }
        $region = trim((string) ($input['region'] ?? ($existingStorage['region'] ?? 'local')));
        if ($region === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $region) !== 1) {
            throw HttpException::validation(['region' => 'Enter a valid storage region label (up to 64 letters, digits, dots, underscores or hyphens).']);
        }
        $errors = [];
        $config = $existingConfig;
        $config['driver'] = $driver;
        $config = self::normalizeBackendConfig($input, $config, $driver, $errors, '');
        $config = self::normalizeBlobConfig($input, $config, $errors, '');

        $appBindings = [];
        $rawBindings = $input['appBindings'] ?? null;
        if ($rawBindings !== null && !is_array($rawBindings)) {
            $errors['appBindings'] = 'App storage bindings must be an object keyed by app id.';
            $rawBindings = [];
        }
        $existingStorageBindings = is_array($existingStorage['appBindings'] ?? null) ? $existingStorage['appBindings'] : [];
        $bindingIds = [];
        foreach (array_keys($existingStorageBindings) as $appId) {
            if (is_string($appId) && $appId !== '') {
                $bindingIds[$appId] = true;
            }
        }
        foreach (array_keys(is_array($rawBindings) ? $rawBindings : []) as $appId) {
            if (is_string($appId) && $appId !== '') {
                $bindingIds[$appId] = true;
            }
        }
        foreach (array_keys($bindingIds) as $appId) {
            if (preg_match(self::APP_ID_PATTERN, $appId) !== 1) {
                $errors['appBindings.' . $appId] = 'Invalid app identifier in storage binding.';
                continue;
            }
            $provided = is_array($rawBindings) && array_key_exists($appId, $rawBindings);
            if ($provided && $rawBindings[$appId] === null) {
                continue;
            }
            $bindingInput = $provided && is_array($rawBindings[$appId]) ? $rawBindings[$appId] : [];
            $existingMeta = is_array($existingStorageBindings[$appId] ?? null) ? $existingStorageBindings[$appId] : [];
            $existingBindingConfig = is_array($existingBindings[$appId] ?? null) ? $existingBindings[$appId] : [];
            if ($provided && $bindingInput === [] && $existingMeta === []) {
                continue;
            }
            $bindingDriver = strtolower(trim((string) ($bindingInput['driver'] ?? ($existingMeta['driver'] ?? $driver))));
            if (!in_array($bindingDriver, self::DRIVERS, true)) {
                $errors['appBindings.' . $appId . '.driver'] = 'Select json, sqlite or pgsql storage for this app binding.';
                continue;
            }
            $bindingRegion = trim((string) ($bindingInput['region'] ?? ($existingMeta['region'] ?? $region)));
            if ($bindingRegion === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $bindingRegion) !== 1) {
                $errors['appBindings.' . $appId . '.region'] = 'Enter a valid storage region label.';
                continue;
            }
            $recordKeys = ['driver', 'path', 'dsn', 'host', 'port', 'dbname', 'user', 'password', 'sslmode'];
            $hasRecordInput = false;
            foreach ($recordKeys as $key) {
                if (array_key_exists($key, $bindingInput)) {
                    $hasRecordInput = true;
                    break;
                }
            }
            $recordOverride = $hasRecordInput || (bool) ($existingMeta['recordOverride'] ?? false);
            $bindingConfig = $existingBindingConfig;
            if ($recordOverride) {
                $bindingConfig['driver'] = $bindingDriver;
                $bindingConfig = self::normalizeBackendConfig($bindingInput, $bindingConfig, $bindingDriver, $errors, 'appBindings.' . $appId . '.');
            } else {
                unset($bindingConfig['driver'], $bindingConfig['path'], $bindingConfig['dsn'], $bindingConfig['host'], $bindingConfig['port'], $bindingConfig['dbname'], $bindingConfig['user'], $bindingConfig['password'], $bindingConfig['sslmode']);
            }
            $bindingConfig = self::normalizeBlobConfig($bindingInput, $bindingConfig, $errors, 'appBindings.' . $appId . '.');
            $blob = is_array($bindingConfig['blob'] ?? null) ? $bindingConfig['blob'] : [];
            $appBindings[$appId] = [
                'driver' => $recordOverride ? $bindingDriver : $driver,
                'region' => $bindingRegion,
                'state' => 'active',
                'blobRegion' => (string) ($blob['region'] ?? $bindingRegion),
                'recordOverride' => $recordOverride,
                'blobConfigured' => isset($blob['path']) || isset($blob['endpoint']) || isset($blob['bucket']),
                'config' => $bindingConfig,
            ];
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        return [
            'driver' => $driver,
            'region' => $region,
            'state' => 'active',
            'blobRegion' => (string) ($blob['region'] ?? $region),
            'config' => $config,
            'appBindings' => $appBindings,
        ];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $config @param array<string, string> $errors */
    private static function normalizeBackendConfig(array $input, array $config, string $driver, array &$errors, string $prefix): array
    {
        $readString = static function (string $key, mixed $value, ?string $fallback = null): ?string {
            if ($value === null) {
                return $fallback;
            }
            $trimmed = trim((string) $value);
            return $trimmed === '' ? $fallback : $trimmed;
        };
        $validatePath = static function (string $key, ?string $path) use (&$errors, $prefix): ?string {
            if ($path === null || $path === '') {
                return null;
            }
            if (str_contains($path, "\0") || str_contains($path, '..') || $path === '/' || $path === '.' || preg_match('#^[A-Za-z]:[\\\\/]?$#', $path) === 1) {
                $errors[$prefix . $key] = 'Enter a valid tenant-specific filesystem path without traversal segments or filesystem roots.';
                return null;
            }
            return $path;
        };
        if ($driver === 'json' || $driver === 'sqlite') {
            $config['path'] = $validatePath('path', $readString('path', $input['path'] ?? null, $config['path'] ?? null));
            unset($config['dsn'], $config['password']);
        } else {
            $config['dsn'] = $readString('dsn', $input['dsn'] ?? null, $config['dsn'] ?? null);
            foreach (['host', 'dbname', 'user', 'sslmode'] as $key) {
                $config[$key] = $readString($key, $input[$key] ?? null, $config[$key] ?? null);
            }
            if (array_key_exists('port', $input) && $input['port'] !== '' && $input['port'] !== null) {
                $port = (int) $input['port'];
                if ($port < 1 || $port > 65535) {
                    $errors[$prefix . 'port'] = 'Enter a port between 1 and 65535.';
                } else {
                    $config['port'] = $port;
                }
            } elseif (!isset($config['port'])) {
                $config['port'] = 5432;
            }
            $password = array_key_exists('password', $input) && is_string($input['password']) ? $input['password'] : null;
            if ($password !== null && $password !== '') {
                $config['password'] = $password;
            }
            if (($config['dsn'] ?? '') === '' && (($config['dbname'] ?? '') === '' || ($config['host'] ?? '') === '')) {
                $errors[$prefix . 'dsn'] = 'Enter a PostgreSQL DSN or host and database name.';
            }
            $config['path'] = $validatePath('path', $readString('path', $input['path'] ?? null, $config['path'] ?? null));
        }
        return $config;
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $config @param array<string, string> $errors */
    private static function normalizeBlobConfig(array $input, array $config, array &$errors, string $prefix): array
    {
        $readString = static function (string $key, mixed $value, ?string $fallback = null): ?string {
            if ($value === null) {
                return $fallback;
            }
            $trimmed = trim((string) $value);
            return $trimmed === '' ? $fallback : $trimmed;
        };
        $validatePath = static function (string $key, ?string $path) use (&$errors, $prefix): ?string {
            if ($path === null || $path === '') {
                return null;
            }
            if (str_contains($path, "\0") || str_contains($path, '..') || $path === '/' || $path === '.' || preg_match('#^[A-Za-z]:[\\\\/]?$#', $path) === 1) {
                $errors[$prefix . $key] = 'Enter a valid tenant-specific filesystem path without traversal segments or filesystem roots.';
                return null;
            }
            return $path;
        };
        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        $blobPath = $validatePath('blobPath', $readString('blobPath', $input['blobPath'] ?? null, $blob['path'] ?? null));
        if ($blobPath !== null) {
            $blob['path'] = $blobPath;
        } else {
            unset($blob['path']);
        }
        $coldPath = $validatePath('coldPath', $readString('coldPath', $input['coldPath'] ?? null, $blob['coldPath'] ?? null));
        if ($coldPath !== null) {
            $blob['coldPath'] = $coldPath;
        } else {
            unset($blob['coldPath']);
        }
        foreach (['region' => 'blobRegion', 'endpoint' => 'blobEndpoint', 'bucket' => 'blobBucket'] as $configKey => $inputKey) {
            $value = $readString($inputKey, $input[$inputKey] ?? null, $blob[$configKey] ?? null);
            if ($value !== null) {
                $blob[$configKey] = $value;
            }
        }
        if (isset($blob['region']) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $blob['region']) !== 1) {
            $errors[$prefix . 'blobRegion'] = 'Enter a valid blob storage region label.';
        }
        if ($blob !== []) {
            $config['blob'] = $blob;
        } else {
            unset($config['blob']);
        }
        return $config;
    }

    /** @param array<string, mixed>|null $storage */
    public static function publicSummary(?array $storage): array
    {
        $storage ??= self::default();
        $driver = (string) ($storage['driver'] ?? 'json');
        $region = (string) ($storage['region'] ?? 'local');
        $blobRegion = (string) ($storage['blobRegion'] ?? $region);
        $bindings = [];
        foreach ((is_array($storage['appBindings'] ?? null) ? $storage['appBindings'] : []) as $appId => $binding) {
            if (!is_string($appId) || !is_array($binding)) {
                continue;
            }
            $bindingDriver = (string) ($binding['driver'] ?? $driver);
            $bindings[$appId] = [
                'driver' => $bindingDriver,
                'region' => (string) ($binding['region'] ?? $region),
                'blobRegion' => (string) ($binding['blobRegion'] ?? $blobRegion),
                'state' => (string) ($binding['state'] ?? 'active'),
                'recordOverride' => (bool) ($binding['recordOverride'] ?? false),
                'configured' => $bindingDriver === 'json' || !empty($binding['configEncrypted']),
                'hasCredentials' => !empty($binding['configEncrypted']),
                'blobConfigured' => (bool) ($binding['blobConfigured'] ?? false),
            ];
        }
        return [
            'driver' => $driver,
            'region' => $region,
            'state' => (string) ($storage['state'] ?? 'active'),
            'blobRegion' => $blobRegion,
            'configured' => $driver === 'json' || !empty($storage['configEncrypted']),
            'hasCredentials' => !empty($storage['configEncrypted']),
            'defaultVolume' => [
                'driver' => $driver,
                'region' => $region,
                'configured' => $driver === 'json' || !empty($storage['configEncrypted']),
                'hasCredentials' => !empty($storage['configEncrypted']),
            ],
            'blobStore' => [
                'region' => $blobRegion,
                'configured' => (bool) ($storage['blobConfigured'] ?? false),
            ],
            'appBindings' => $bindings,
        ];
    }
}
