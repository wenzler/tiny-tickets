<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use TinyTickets\Core\HttpException;

/**
 * Validation, encryption and public projection for a tenant's storage profile.
 * Credentials/DSNs live only in an encrypted config payload on the platform
 * control record and are never returned by APIs or written to tenant exports.
 */
final class TenantStorageProfile
{
    public const DRIVERS = ['json', 'sqlite', 'pgsql'];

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

    /** @return array<string, mixed> */
    public static function normalize(array $input, array $existingConfig = [], ?array $existingStorage = null): array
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

        $readString = static function (string $key, mixed $value, ?string $fallback = null): ?string {
            if ($value === null) {
                return $fallback;
            }
            $trimmed = trim((string) $value);
            return $trimmed === '' ? $fallback : $trimmed;
        };
        $validatePath = static function (string $key, ?string $path) use (&$errors): ?string {
            if ($path === null || $path === '') {
                return null;
            }
            if (str_contains($path, "\0") || str_contains($path, '..') || $path === '/' || $path === '.' || preg_match('#^[A-Za-z]:[\\/]?$#', $path) === 1) {
                $errors[$key] = 'Enter a valid tenant-specific filesystem path without traversal segments or filesystem roots.';
                return null;
            }
            return $path;
        };

        if ($driver === 'json') {
            $config['path'] = $validatePath('path', $readString('path', $input['path'] ?? null, $config['path'] ?? null));
            unset($config['dsn'], $config['password']);
        } elseif ($driver === 'sqlite') {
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
                    $errors['port'] = 'Enter a port between 1 and 65535.';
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
                $errors['dsn'] = 'Enter a PostgreSQL DSN or host and database name.';
            }
            $config['path'] = $validatePath('path', $readString('path', $input['path'] ?? null, $config['path'] ?? null));
        }

        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        $blobPath = $readString('blobPath', $input['blobPath'] ?? null, $blob['path'] ?? null);
        $blobPath = $validatePath('blobPath', $blobPath);
        if ($blobPath !== null) {
            $blob['path'] = $blobPath;
        } else {
            unset($blob['path']);
        }
        $coldPath = $readString('coldPath', $input['coldPath'] ?? null, $blob['coldPath'] ?? null);
        $coldPath = $validatePath('coldPath', $coldPath);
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
            $errors['blobRegion'] = 'Enter a valid blob storage region label.';
        }
        if ($blob !== []) {
            $config['blob'] = $blob;
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'driver' => $driver,
            'region' => $region,
            'state' => 'active',
            'blobRegion' => (string) ($blob['region'] ?? $region),
            'config' => $config,
        ];
    }

    /** @param array<string, mixed>|null $storage */
    public static function publicSummary(?array $storage): array
    {
        $storage ??= self::default();
        $driver = (string) ($storage['driver'] ?? 'json');
        return [
            'driver' => $driver,
            'region' => (string) ($storage['region'] ?? 'local'),
            'state' => (string) ($storage['state'] ?? 'active'),
            'blobRegion' => (string) ($storage['blobRegion'] ?? ($storage['region'] ?? 'local')),
            'configured' => $driver === 'json' || !empty($storage['configEncrypted']),
            'hasCredentials' => !empty($storage['configEncrypted']),
        ];
    }
}
