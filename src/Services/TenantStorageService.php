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
        $profile = TenantStorageProfile::normalize($input, $existingConfig, $existing->storage);
        try {
            $this->storage->probeProfile($tenantId, [
                'driver' => $profile['driver'],
                'config' => $profile['config'],
            ]);
            return ['ok' => true, 'message' => 'Storage connection successful.', 'driver' => $profile['driver']];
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
        $profile = TenantStorageProfile::normalize($input, $existingConfig, $existing->storage);
        $driver = $profile['driver'];
        $previousFingerprint = $this->locationFingerprint($previousDriver, $existingConfig);
        $nextFingerprint = $this->locationFingerprint($driver, $profile['config']);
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
        } catch (\Throwable $e) {
            throw HttpException::validation(['storage' => \TinyTickets\Data\Sql\PostgresConnection::sanitizeMessage($e->getMessage())]);
        }
        if ($locationChanged && $tenantHasVolume) {
            $this->storage->deleteTenantDirectory($tenantId);
        }
        $storage = [
            'driver' => $driver,
            'region' => $profile['region'],
            'state' => 'active',
            'blobRegion' => $profile['blobRegion'],
            'configEncrypted' => TenantStorageProfile::encryptConfig($profile['config'], $this->users->appSecret()),
        ];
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

    /** Effective physical volume identity used to detect backend/path changes. */
    private function locationFingerprint(string $driver, array $config): string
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
        if ($ctx->isMasterAdmin()) {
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
