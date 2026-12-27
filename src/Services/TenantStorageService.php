<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\TenantStorageProfile;

/**
 * Tenant storage profile administration. Credentials are write-only, encrypted
 * at rest on the control record and verified against the target backend before
 * being saved. Switching backends creates/uses a fresh tenant volume; no data
 * migration is performed here (backup/restore is the supported path).
 */
final class TenantStorageService
{
    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantStorageRouter $storage,
        private readonly UserRepositoryInterface $users,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?HaRuntimeService $ha = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function summary(AuthContextDTO $ctx, string $tenantId): array
    {
        $this->requireManage($ctx, $tenantId);
        $tenant = $this->requireTenant($tenantId);
        return array_merge($this->storage->profileSummary($tenantId), [
            'tenantId' => $tenant->id,
            'tenantSlug' => $tenant->slug,
        ]);
    }

    /** @return array<string, mixed> */
    public function test(AuthContextDTO $ctx, string $tenantId, array $input): array
    {
        $this->requireManage($ctx, $tenantId);
        $existing = $this->requireTenant($tenantId);
        $existingConfig = $this->decryptExisting($existing);
        $existingBindings = $this->decryptExistingBindings($existing);
        $profile = TenantStorageProfile::normalize($input, $existingConfig, $existing->storage, $existingBindings);
        $haBlock = $this->haStorageError($profile);
        if ($haBlock !== null) {
            return ['ok' => false, 'message' => $haBlock, 'driver' => $profile['driver']];
        }
        try {
            $this->storage->probeProfile($tenantId, [
                'driver' => $profile['driver'],
                'config' => $profile['config'],
            ]);
            foreach ($profile['appBindings'] as $appId => $binding) {
                $this->storage->probeAppBinding($tenantId, $appId, $binding);
            }
            return ['ok' => true, 'message' => 'Storage connection successful.', 'driver' => $profile['driver'], 'appBindings' => array_keys($profile['appBindings'])];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => \TinyTickets\Data\Sql\PostgresConnection::sanitizeMessage($e->getMessage()), 'driver' => $profile['driver']];
        }
    }

    /** @return array<string, mixed> */
    public function configure(AuthContextDTO $ctx, string $tenantId, array $input): array
    {
        $this->requireManage($ctx, $tenantId);
        $existing = $this->requireTenant($tenantId);
        $previousDriver = (string) ($existing->storage['driver'] ?? 'json');
        $existingConfig = $this->decryptExisting($existing);
        $existingBindings = $this->decryptExistingBindings($existing);
        $profile = TenantStorageProfile::normalize($input, $existingConfig, $existing->storage, $existingBindings);
        $driver = $profile['driver'];
        $haBlock = $this->haStorageError($profile);
        if ($haBlock !== null) {
            throw HttpException::validation(['storage' => $haBlock]);
        }
        $previousFingerprint = $this->locationFingerprint($previousDriver, $existingConfig, $existingBindings);
        $nextFingerprint = $this->locationFingerprint($driver, $profile['config'], $profile['appBindings']);
        $locationChanged = $previousFingerprint !== $nextFingerprint;
        $tenantHasVolume = $existing->storage !== [] || $this->storage->tenantFileExists($tenantId, 'mail_queues.json');
        if ($locationChanged && $tenantHasVolume
            && !\TinyTickets\Support\Input::bool($input['confirmStorageReset'] ?? false, false)
        ) {
            // Any effective storage-volume change starts a fresh volume and never migrates data.
            throw new HttpException(409, 'storage_reset_confirmation_required', 'Changing this tenant storage backend or volume path starts a fresh volume and does not migrate old data. Confirm the reset or use tenant backup/restore.');
        }
        try {
            $this->storage->probeProfile($tenantId, ['driver' => $driver, 'config' => $profile['config']]);
            foreach ($profile['appBindings'] as $appId => $binding) {
                $this->storage->probeAppBinding($tenantId, $appId, $binding);
            }
        } catch (\Throwable $e) {
            throw HttpException::validation(['storage' => \TinyTickets\Data\Sql\PostgresConnection::sanitizeMessage($e->getMessage())]);
        }
        if ($locationChanged && $tenantHasVolume) {
            $this->storage->deleteTenantDirectory($tenantId);
        }
        $secret = $this->users->appSecret();
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        $storage = [
            'driver' => $driver,
            'region' => $profile['region'],
            'state' => 'active',
            'blobRegion' => $profile['blobRegion'],
            'blobConfigured' => isset($blob['path']) || isset($blob['endpoint']) || isset($blob['bucket']),
            'configEncrypted' => TenantStorageProfile::encryptConfig($profile['config'], $secret),
            'appBindings' => [],
        ];
        foreach ($profile['appBindings'] as $appId => $binding) {
            $storage['appBindings'][$appId] = [
                'driver' => $binding['driver'],
                'region' => $binding['region'],
                'state' => 'active',
                'blobRegion' => $binding['blobRegion'],
                'recordOverride' => $binding['recordOverride'],
                'blobConfigured' => $binding['blobConfigured'],
                'configEncrypted' => TenantStorageProfile::encryptConfig($binding['config'], $secret),
            ];
        }
        $now = Dates::now();
        $updated = new TenantDTO(
            id: $existing->id,
            name: $existing->name,
            slug: $existing->slug,
            supportEmail: $existing->supportEmail,
            timezone: $existing->timezone,
            brandColor: $existing->brandColor,
            createdAt: $existing->createdAt,
            updatedAt: $now,
            strictFourEyes: $existing->strictFourEyes,
            domains: $existing->domains,
            logoUrl: $existing->logoUrl,
            loginMessage: $existing->loginMessage,
            storage: $storage,
        );
        $this->tenants->save($updated);
        $this->storage->invalidate($tenantId);
        return $this->summary($ctx, $tenantId);
    }

    /** @param array<string, mixed> $profile */
    private function haStorageError(array $profile): ?string
    {
        if ($this->ha === null || !$this->ha->enabled()) {
            return null;
        }
        if (strtolower((string) ($profile['driver'] ?? 'json')) !== 'pgsql') {
            return 'HA mode requires PostgreSQL tenant volumes; JSON/SQLite storage is single-node only.';
        }
        foreach (is_array($profile['appBindings'] ?? null) ? $profile['appBindings'] : [] as $binding) {
            if (is_array($binding) && !empty($binding['recordOverride']) && strtolower((string) ($binding['driver'] ?? 'json')) !== 'pgsql') {
                return 'HA mode requires PostgreSQL record volumes for app bindings; JSON/SQLite record overrides are single-node only.';
            }
        }
        return null;
    }

    /** Effective physical volume identity used to detect backend/path changes. */
    private function locationFingerprint(string $driver, array $config, array $bindings = []): string
    {
        $parts = [$this->singleLocationFingerprint($driver, $config)];
        $bindingParts = [];
        foreach ($bindings as $appId => $binding) {
            if (!is_array($binding) || empty($binding['recordOverride'])) {
                continue;
            }
            $bindingParts[(string) $appId] = (string) $appId . '=' . $this->singleLocationFingerprint(
                (string) ($binding['driver'] ?? $driver),
                is_array($binding['config'] ?? null) ? $binding['config'] : []
            );
        }
        ksort($bindingParts);
        foreach ($bindingParts as $part) {
            $parts[] = $part;
        }
        return implode(';', $parts);
    }

    private function singleLocationFingerprint(string $driver, array $config): string
    {
        if ($driver === 'pgsql') {
            $target = trim((string) ($config['dsn'] ?? ''));
            if ($target === '') {
                $target = implode('|', [
                    (string) ($config['host'] ?? ''),
                    (string) ($config['port'] ?? ''),
                    (string) ($config['dbname'] ?? ''),
                    (string) ($config['user'] ?? ''),
                ]);
            }
            return 'pgsql|' . $target;
        }
        return $driver . '|' . trim((string) ($config['path'] ?? ''));
    }

    /** @return array<string, mixed> */
    private function decryptExisting(TenantDTO $tenant): array
    {
        $encrypted = $tenant->storage['configEncrypted'] ?? null;
        if (is_string($encrypted) && $encrypted !== '') {
            return TenantStorageProfile::decryptConfig($encrypted, $this->users->appSecret());
        }
        if (is_array($tenant->storage['config'] ?? null)) {
            return $tenant->storage['config'];
        }
        return [];
    }

    /** @return array<string, array<string, mixed>> */
    private function decryptExistingBindings(TenantDTO $tenant): array
    {
        $out = [];
        $bindings = is_array($tenant->storage['appBindings'] ?? null) ? $tenant->storage['appBindings'] : [];
        foreach ($bindings as $appId => $binding) {
            if (!is_string($appId) || !is_array($binding)) {
                continue;
            }
            $encrypted = $binding['configEncrypted'] ?? null;
            if (is_string($encrypted) && $encrypted !== '') {
                $out[$appId] = TenantStorageProfile::decryptConfig($encrypted, $this->users->appSecret());
            } elseif (is_array($binding['config'] ?? null)) {
                $out[$appId] = $binding['config'];
            } else {
                $out[$appId] = [];
            }
        }
        return $out;
    }

    private function requireTenant(string $tenantId): TenantDTO
    {
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return $tenant;
    }

    private function requireManage(AuthContextDTO $ctx, string $tenantId): void
    {
        if ($ctx->isPlatformAdmin()) {
            return;
        }
        if ($ctx->tenant->id !== $tenantId) {
            throw HttpException::forbidden('You may only manage storage for your own tenant.');
        }
        $allowed = $this->authorization !== null
            ? $this->authorization->allowsCapability($ctx, 'core:admin.storage')
            : $ctx->can('core:admin.storage');
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to configure tenant storage.');
        }
    }
}
