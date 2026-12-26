<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\App;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;

/**
 * Offline installation app-secret rotation.
 *
 * Re-encrypts every AES-256-GCM value protected by the installation app
 * secret (tenant storage profiles, directory bind passwords, OIDC secrets,
 * webhook signing secrets, Doc Drawer connector credentials, MFA secrets and
 * remote provider credentials), preserves app-credential hash verification via
 * the stable credentialHashSecret, and finally rotates the signing secret so
 * every previously issued ttapp_ token and HMAC link is immediately invalid.
 * Run through bin/rotate-app-secret while the application is stopped and a
 * fresh backup exists.
 */
final class AppSecretRotationService
{
    public function __construct(private readonly App $app)
    {
    }

    /** @return array<string,mixed> */
    public function rotate(string $newSecret, bool $dryRun = false): array
    {
        if ($this->app->readOnly) {
            throw new RuntimeException('App-secret rotation requires a writable installation.');
        }
        $newSecret = trim($newSecret);
        if (strlen($newSecret) < 32) {
            throw new RuntimeException('The new application secret must be at least 32 characters long.');
        }
        $oldSecret = $this->app->usersRepo->appSecret();
        if (hash_equals($oldSecret, $newSecret)) {
            throw new RuntimeException('The new application secret must differ from the current secret.');
        }
        $store = $this->app->store;
        $backups = [];
        $documents = 0;
        $fields = 0;
        $tenants = 0;

        $reencrypt = function (mixed &$value) use ($oldSecret, $newSecret, &$fields, $dryRun): void {
            if (!is_string($value) || $value === '' || !str_starts_with($value, 'v1:')) {
                return;
            }
            $plain = Crypto::decrypt($value, $oldSecret);
            if ($plain === '') {
                throw new RuntimeException('Unable to decrypt an encrypted value with the current app secret.');
            }
            $fields++;
            if (!$dryRun) {
                $value = Crypto::encrypt($plain, $newSecret);
            }
        };

        $transformAndSave = function (
            string $scope,
            ?string $tenantId,
            string $file,
            array $default,
            callable $mutator,
        ) use ($store, $oldSecret, $newSecret, $dryRun, &$backups, &$documents, &$fields, $reencrypt): void {
            $original = $scope === 'control'
                ? $store->read($file, $default)
                : $store->readTenant((string) $tenantId, $file, $default);
            if ($original === [] && $default === []) {
                return;
            }
            $doc = $original;
            $before = 0;
            $mutator($doc, $reencrypt, $oldSecret, $newSecret);
            $changed = $doc !== $original;
            if (!$changed) {
                return;
            }
            $documents++;
            if ($dryRun) {
                return;
            }
            $backups[] = ['scope' => $scope, 'tenant' => $tenantId, 'file' => $file, 'default' => $default, 'doc' => $original];
            if ($scope === 'control') {
                $store->mutate($file, static function (array &$target) use ($doc): void {
                    $target = $doc;
                }, $default);
            } else {
                $store->mutateTenant((string) $tenantId, $file, static function (array &$target) use ($doc): void {
                    $target = $doc;
                }, $default);
            }
        };

        try {
            // Control-plane tenant storage profiles.
            $transformAndSave('control', null, 'tenants.json', ['version' => 1, 'items' => []], function (array &$doc, callable $re): void {
                if (!is_array($doc['items'] ?? null)) {
                    return;
                }
                foreach ($doc['items'] as &$tenantRow) {
                    if (!is_array($tenantRow)) {
                        continue;
                    }
                    $storage = &$tenantRow['storage'];
                    if (!is_array($storage)) {
                        continue;
                    }
                    if (array_key_exists('configEncrypted', $storage)) {
                        $re($storage['configEncrypted']);
                    }
                    if (is_array($storage['appBindings'] ?? null)) {
                        foreach ($storage['appBindings'] as &$binding) {
                            if (is_array($binding) && array_key_exists('configEncrypted', $binding)) {
                                $re($binding['configEncrypted']);
                            }
                        }
                        unset($binding);
                    }
                    unset($storage);
                }
                unset($tenantRow);
            });

            // Global MFA secrets (TOTP pending/active secrets).
            $transformAndSave('control', null, 'auth_mfa.json', ['version' => 1, 'users' => []], function (array &$doc, callable $re): void {
                if (!is_array($doc['users'] ?? null)) {
                    return;
                }
                foreach ($doc['users'] as &$entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    if (array_key_exists('secretEncrypted', $entry)) {
                        $re($entry['secretEncrypted']);
                    }
                    if (array_key_exists('pendingSecretEncrypted', $entry)) {
                        $re($entry['pendingSecretEncrypted']);
                    }
                }
                unset($entry);
            });

            foreach ($store->tenantIds() as $tenantId) {
                $tenants++;
                $transformAndSave('tenant', $tenantId, 'tenant_directories.json', ['version' => 1, 'items' => []], function (array &$doc, callable $re): void {
                    if (!is_array($doc['items'] ?? null)) {
                        return;
                    }
                    foreach ($doc['items'] as &$directory) {
                        if (is_array($directory) && array_key_exists('bindPasswordEncrypted', $directory)) {
                            $re($directory['bindPasswordEncrypted']);
                        }
                    }
                    unset($directory);
                });
                $transformAndSave('tenant', $tenantId, 'auth_config.json', [], function (array &$doc, callable $re): void {
                    if (is_array($doc['oidc'] ?? null) && array_key_exists('clientSecretEncrypted', $doc['oidc'])) {
                        $re($doc['oidc']['clientSecretEncrypted']);
                    }
                });
                $transformAndSave('tenant', $tenantId, 'webhook_subscriptions.json', ['version' => 1, 'items' => []], function (array &$doc, callable $re): void {
                    if (!is_array($doc['items'] ?? null)) {
                        return;
                    }
                    foreach ($doc['items'] as &$subscription) {
                        if (is_array($subscription) && array_key_exists('secretEncrypted', $subscription)) {
                            $re($subscription['secretEncrypted']);
                        }
                    }
                    unset($subscription);
                });
                $transformAndSave('tenant', $tenantId, 'drawer_connectors.json', ['version' => 1, 'items' => []], function (array &$doc, callable $re): void {
                    if (!is_array($doc['items'] ?? null)) {
                        return;
                    }
                    foreach ($doc['items'] as &$connector) {
                        if (is_array($connector) && array_key_exists('credentialCiphertext', $connector)) {
                            $re($connector['credentialCiphertext']);
                        }
                    }
                    unset($connector);
                });
                $transformAndSave('tenant', $tenantId, 'app_provider_endpoints.json', [], function (array &$doc, callable $re): void {
                    if (!is_array($doc['endpoints'] ?? null)) {
                        return;
                    }
                    foreach ($doc['endpoints'] as &$endpoint) {
                        if (is_array($endpoint) && array_key_exists('credentialsEncrypted', $endpoint)) {
                            $re($endpoint['credentialsEncrypted']);
                        }
                    }
                    unset($endpoint);
                });
                $transformAndSave('tenant', $tenantId, 'federation_peers.json', [], function (array &$doc, callable $re): void {
                    if (!is_array($doc['peers'] ?? null)) {
                        return;
                    }
                    foreach ($doc['peers'] as &$peer) {
                        if (is_array($peer) && array_key_exists('credentialsEncrypted', $peer)) {
                            $re($peer['credentialsEncrypted']);
                        }
                    }
                    unset($peer);
                });
            }

            if ($dryRun) {
                return [
                    'dryRun' => true,
                    'tenants' => $tenants,
                    'documents' => $documents,
                    'fields' => $fields,
                    'rotatedAt' => null,
                    'tokensInvalidated' => 0,
                ];
            }

            // Rotate the signing secret last so every encrypted value is already readable with the new key.
            $rotation = $this->app->usersRepo->rotateAppSecret($newSecret);
        } catch (\Throwable $e) {
            foreach (array_reverse($backups) as $backup) {
                $file = (string) $backup['file'];
                $doc = $backup['doc'];
                $default = $backup['default'];
                if ($backup['scope'] === 'control') {
                    $store->mutate($file, static function (array &$target) use ($doc): void {
                        $target = $doc;
                    }, $default);
                } else {
                    $store->mutateTenant((string) $backup['tenant'], $file, static function (array &$target) use ($doc): void {
                        $target = $doc;
                    }, $default);
                }
            }
            throw $e;
        }

        return [
            'dryRun' => false,
            'tenants' => $tenants,
            'documents' => $documents,
            'fields' => $fields,
            'rotatedAt' => $rotation['rotatedAt'] ?? Dates::now(),
            'credentialHashSecretPreserved' => (bool) ($rotation['credentialHashSecretPreserved'] ?? true),
            'tokensInvalidated' => true,
        ];
    }
}
