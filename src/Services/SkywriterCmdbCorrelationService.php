<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\SkywriterCmdbLinkDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
use TinyTickets\Dto\SkywriterVirtualMachineDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Explicit, auditable CMDB correlation for Skywriter resources.
 *
 * Ownership model:
 * - Tenant virtual machines own managed or manually linked CIs inside their
 *   owning tenant; links live in tenant `skywriter_cmdb_links.json`.
 * - Platform fleet hosts are never auto-created in a tenant CMDB; an optional
 *   platform link associates a host with a CI in the explicitly acting tenant,
 *   lives in platform `skywriter_fleet.json` `cmdb_links`, and is never exposed
 *   through tenant host projections.
 *
 * Tiny Tickets CMDB remains authoritative for CI identity, ownership,
 * criticality, service/customer links, compliance and governance fields; this
 * service only creates managed CIs and updates `customFields['skywriter']`
 * provenance/placement/lifecycle snapshots, or invokes governed AssetService
 * decommissioning. CMDB edits always win; conflicts are recorded explicitly.
 */
final class SkywriterCmdbCorrelationService
{
    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly AssetService $assets,
        private readonly AssetRepositoryInterface $assetsRepo,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly bool $readOnly = false,
        private readonly ?\Closure $tenantById = null,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function configIds(string $key, array $fallback = []): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : (is_string($row) ? $row : '');
            if ($id !== '' && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out === [] ? $fallback : $out;
    }

    private function labelFor(string $key, string $id): string
    {
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) return (string) ($row['label'] ?? $id);
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['cmdbLimits'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) throw HttpException::forbidden('This deployment is read-only. Skywriter CMDB correlation cannot be changed.', 'read_only');
    }

    private function cmdbManage(AuthContextDTO $ctx): bool
    {
        return $ctx->tokenAllows('app:skywriter:cmdb.manage') && $ctx->can('app:skywriter:cmdb.manage');
    }

    /** @param array<string, mixed> $object */
    private function assertCan(AuthContextDTO $ctx, string $operation, array $object): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_cmdb_link', $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter CMDB links.');
        }
    }

    /** @param array<string, mixed> $object @return array<string, mixed> */
    private function objectFor(string $scope, string $tenantId, string $resourceType = '', string $id = ''): array
    {
        return ['id' => $id !== '' ? $id : 'cmdb-links', 'tenantId' => $scope === 'platform' ? '' : $tenantId, 'scope' => $scope, 'resourceType' => $resourceType];
    }

    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
        }
    }

    /**
     * A dedicated internal integration context used strictly for the bounded
     * managed-CI create/update/decommission calls this service performs after
     * Skywriter authorization succeeded. It never broadens caller API access.
     */
    private function integrationContext(AuthContextDTO $ctx, string $tenantId): AuthContextDTO
    {
        $tenant = $tenantId === $ctx->tenant->id ? $ctx->tenant : ($this->tenantById !== null ? ($this->tenantById)($tenantId) : null);
        if ($tenant === null) {
            throw HttpException::conflict('The configuration item tenant is not available.', 'cmdb_tenant_unavailable', ['tenantId' => $tenantId]);
        }
        // Always use a bounded synthetic integration actor for CMDB writes so
        // a non-CMDB caller (for example a platform host operator) never gains
        // broader asset permissions than this service explicitly performs.
        $user = new UserDTO(
            id: 'sys_skywriter_cmdb', tenantId: $tenant->id, name: 'Skywriter CMDB integration',
            email: 'skywriter-cmdb@example.invalid', title: 'System integration', passwordHash: '',
            roles: [Roles::MASTER], groupIds: [], active: true, createdAt: Dates::now(), updatedAt: Dates::now(),
            assignments: [new RoleAssignmentDTO(Roles::MASTER, RoleAssignmentDTO::SCOPE_GLOBAL, null)],
            accountType: 'service', apiOnly: true,
        );
        $rolePermissions = [Roles::MASTER => ['*']];
        return new AuthContextDTO(
            user: $user,
            tenant: $tenant,
            permissions: ['*'],
            tokenAbilities: null,
            rolePermissionsByRole: $rolePermissions,
            actorType: 'service_principal',
        );
    }

    /** @param array<string, mixed> $value */
    private function rejectSecretFields(array $value, int $depth = 0): void
    {
        if ($depth > 6) throw HttpException::validation(['metadata' => 'CMDB link metadata is too deeply nested.']);
        foreach ($value as $key => $item) {
            $name = (string) $key;
            if (preg_match('/(secretvalue|secretkey|password|passwd|privatekey|private_key|passphrase|credential|api_?key|access_?key|token)/i', $name) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted in CMDB link metadata.']);
            }
            if (is_array($item)) {
                $this->rejectSecretFields($item, $depth + 1);
            } elseif (is_string($item) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $item) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted in CMDB link metadata.']);
            }
        }
    }

    /** @return array<string, mixed> */
    public function linkView(AuthContextDTO $ctx, SkywriterCmdbLinkDTO $link): array
    {
        $raw = $link->toArray();
        $raw['scopeLabel'] = $this->labelFor('cmdbLinkScopes', $link->scope);
        $raw['resourceTypeLabel'] = $this->labelFor('cmdbResourceTypes', $link->resourceType);
        $raw['syncModeLabel'] = $this->labelFor('cmdbLinkSyncModes', $link->syncMode);
        $raw['statusLabel'] = $this->labelFor('cmdbLinkStatuses', $link->status);
        $raw['ciDeepLink'] = $link->ciId !== '' ? '#/configuration?view=' . rawurlencode($link->ciId) : '';
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_cmdb_link', $this->objectFor($link->scope, $link->tenantId, $link->resourceType, $link->id));
        if ($link->scope === 'platform' && !SkywriterPolicies::fleetMutable($ctx)) {
            unset($raw['ciTenantId'], $raw['metadata'], $raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['ciTenantId', 'metadata', 'createdBy', 'updatedBy'];
        }
        return $raw;
    }

    private function externalIdentity(string $resourceType, string $resourceId): string
    {
        return $resourceType . ':' . $resourceId;
    }

    private function findLink(string $scope, string $tenantId, string $resourceType, string $resourceId): ?SkywriterCmdbLinkDTO
    {
        return $scope === 'platform'
            ? $this->repo->findPlatformCmdbLinkForResource($resourceType, $resourceId)
            : $this->repo->findCmdbLinkForResource($tenantId, $resourceType, $resourceId);
    }

    private function saveLink(SkywriterCmdbLinkDTO $link): void
    {
        if ($link->scope === 'platform') $this->repo->savePlatformCmdbLink($link);
        else $this->repo->saveCmdbLink($link);
    }

    private function deleteLink(SkywriterCmdbLinkDTO $link): void
    {
        if ($link->scope === 'platform') $this->repo->deletePlatformCmdbLink($link->id);
        else $this->repo->deleteCmdbLink($link->tenantId, $link->id);
    }

    /** @return array<string, mixed> */
    private function eventPayload(SkywriterCmdbLinkDTO $link, string $resourceName, string $provenance = ''): array
    {
        return [
            'linkId' => $link->id, 'sourceSystem' => 'skywriter', 'scope' => $link->scope,
            'resourceType' => $link->resourceType, 'resourceId' => $link->resourceId, 'resourceName' => $resourceName,
            'ciId' => $link->ciId, 'ciNumber' => $link->ciNumber, 'ciName' => $link->ciName,
            'ciLifecycleStatus' => $link->ciLifecycleStatus, 'syncMode' => $link->syncMode,
            'status' => $link->status, 'errorCode' => $link->errorCode, 'provenance' => $provenance,
            'lastSyncedAt' => $link->lastSyncedAt, 'lastObservedAt' => $link->lastObservedAt,
        ];
    }

    private function publishConflict(AuthContextDTO $ctx, SkywriterCmdbLinkDTO $link, string $resourceName, string $errorCode, string $provenance): void
    {
        $this->publish($ctx, 'cmdb.conflict', $this->eventPayload($link, $resourceName, $provenance) + ['errorCode' => $errorCode], 'cmdb-conflict-' . $link->id . '-' . $errorCode . '-' . substr(hash('sha256', $link->resourceId . '|' . $link->ciId), 0, 12));
    }

    private function baseLink(
        ?SkywriterCmdbLinkDTO $existing,
        string $scope,
        string $tenantId,
        string $ciTenantId,
        string $resourceType,
        string $resourceId,
        string $syncMode,
        AuthContextDTO $ctx,
    ): SkywriterCmdbLinkDTO {
        $now = Dates::now();
        $actor = $ctx->actorId() ?? $ctx->actorName();
        return new SkywriterCmdbLinkDTO(
            id: $existing?->id ?? Ids::new('swcmdb'),
            tenantId: $scope === 'platform' ? '' : $tenantId,
            scope: $scope,
            resourceType: $resourceType,
            resourceId: $resourceId,
            externalIdentity: $this->externalIdentity($resourceType, $resourceId),
            ciTenantId: $ciTenantId,
            ciId: $existing?->ciId ?? '',
            ciNumber: $existing?->ciNumber ?? '',
            ciName: $existing?->ciName ?? '',
            ciType: $existing?->ciType ?? '',
            ciLifecycleStatus: $existing?->ciLifecycleStatus ?? '',
            syncMode: $syncMode,
            status: $existing?->status ?? 'linked',
            errorCode: $existing?->errorCode ?? '',
            lastSyncedAt: $existing?->lastSyncedAt ?? '',
            lastObservedAt: $existing?->lastObservedAt ?? '',
            metadata: $existing?->metadata ?? [],
            createdBy: $existing?->createdBy ?: $actor,
            updatedBy: $actor,
            createdAt: $existing?->createdAt ?: $now,
            updatedAt: $now,
        );
    }

    private function applyCiSnapshot(SkywriterCmdbLinkDTO $link, AssetDTO $asset): void
    {
        $link->ciId = $asset->id;
        $link->ciNumber = $asset->ciNumber;
        $link->ciName = mb_substr($asset->name, 0, 160);
        $link->ciType = $asset->type;
        $link->ciLifecycleStatus = $asset->lifecycleStatus;
    }

    private function linkError(SkywriterCmdbLinkDTO $link, string $status, string $errorCode): SkywriterCmdbLinkDTO
    {
        $link->status = $status;
        $link->errorCode = $errorCode;
        $link->updatedAt = Dates::now();
        return $link;
    }

    private function validateCiId(string $ciId, array &$errors): string
    {
        $ciId = trim($ciId);
        if ($ciId === '') {
            $errors['ciId'] = 'Choose an existing configuration item in this tenant.';
            return '';
        }
        if (strlen($ciId) > 80 || preg_match('/^[A-Za-z0-9._:-]+$/', $ciId) !== 1) {
            $errors['ciId'] = 'Enter a valid configuration item identifier.';
            return '';
        }
        return $ciId;
    }

    private function ciBelongsToAnotherLink(string $scope, string $tenantId, string $ciTenantId, string $ciId, string $resourceType, string $resourceId): bool
    {
        if ($scope === 'tenant') {
            $tenantLink = $this->repo->findCmdbLinkByCi($ciTenantId, $ciId);
            if ($tenantLink !== null && !($tenantLink->resourceType === $resourceType && $tenantLink->resourceId === $resourceId)) return true;
        }
        $platformLink = $this->repo->findPlatformCmdbLinkByCi($ciTenantId, $ciId);
        if ($platformLink !== null && !($platformLink->resourceType === $resourceType && $platformLink->resourceId === $resourceId)) return true;
        return false;
    }

    private function identityConflict(AssetDTO $asset, string $resourceType, string $resourceId): bool
    {
        $sky = is_array($asset->customFields['skywriter'] ?? null) ? $asset->customFields['skywriter'] : [];
        $existingType = trim((string) ($sky['resourceType'] ?? ''));
        $existingId = trim((string) ($sky['resourceId'] ?? ''));
        if ($existingType === '' && $existingId === '') return false;
        return $existingType !== $resourceType || $existingId !== $resourceId;
    }

    /** @param array<string, mixed> $placement @return array<string, mixed> */
    private function skywriterCustomFields(AssetDTO $asset, array $customFields): array
    {
        $out = $customFields;
        if (!is_array($out['skywriter'] ?? null)) $out['skywriter'] = [];
        return $out;
    }

    private function bounds(string $name, string $message): string
    {
        return mb_substr(trim($name), 0, 120) ?: mb_substr($message, 0, 120);
    }

    /** Internal unlink used when a linked host is deleted; never touches the CI. */
    public function unlinkForResourceInternal(AuthContextDTO $ctx, string $resourceType, string $resourceId): void
    {
        $scope = $resourceType === 'host' ? 'platform' : 'tenant';
        $link = $this->findLink($scope, $ctx->tenant->id, $resourceType, $resourceId);
        if ($link === null) return;
        if ($resourceType === 'virtual_machine') {
            $vm = $this->repo->findVm($link->tenantId !== '' ? $link->tenantId : $ctx->tenant->id, $resourceId);
            if ($vm !== null && $vm->ciId === $link->ciId) {
                $vm->ciId = null; $vm->updatedAt = Dates::now(); $this->repo->saveVm($vm);
            }
        } else {
            $host = $this->repo->findHost($resourceId);
            if ($host !== null && $host->ciId === $link->ciId) {
                $host->ciId = null; $host->updatedAt = Dates::now(); $this->repo->saveHost($host);
            }
        }
        $asset = $link->ciId !== '' ? $this->assetsRepo->find($link->ciTenantId, $link->ciId) : null;
        if ($asset !== null && !$asset->isDecommissioned()) {
            try {
                $ctxInt = $this->integrationContext($ctx, $link->ciTenantId);
                $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
                unset($customFields['skywriter']);
                $this->assets->update($ctxInt, $asset->id, ['customFields' => $customFields]);
            } catch (\Throwable) {
            }
        }
        $this->deleteLink($link);
        $this->publish($ctx, 'cmdb.unlinked', $this->eventPayload($link, $resourceId, 'cmdb.unlink'), 'cmdb-unlinked-' . $link->id . '-' . Dates::now());
    }

    /**
     * Internal lifecycle sync for a tenant virtual machine. Never throws for
     * CMDB conflicts; records conflict state on the link instead.
     *
     * @param array<string, mixed> $placement
     */
    public function syncVirtualMachine(AuthContextDTO $ctx, SkywriterVirtualMachineDTO $vm, string $provenance = 'skywriter', bool $allowAutoCreate = true, ?string $manualSyncMode = null, array $placement = []): ?SkywriterCmdbLinkDTO
    {
        if ($this->readOnly) return null;
        $tenantId = $vm->tenantId;
        $existing = $this->repo->findCmdbLinkForResource($tenantId, 'virtual_machine', $vm->id);
        $syncMode = $manualSyncMode ?? ($existing?->syncMode ?? ($vm->ciId !== null && $vm->ciId !== '' ? 'linked' : 'managed'));
        $ciId = trim((string) ($vm->ciId ?? ''));
        if ($ciId === '' && $existing !== null && $existing->ciId !== '') {
            $ciId = $existing->ciId;
        }
        if ($ciId === '') {
            if (!$allowAutoCreate || in_array($vm->state, ['deleting', 'deleted'], true)) return null;
            $ctxInt = $this->integrationContext($ctx, $tenantId);
            $now = Dates::now();
            $metadata = [
                'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'externalIdentity' => $this->externalIdentity('virtual_machine', $vm->id),
                'tenantId' => $tenantId, 'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''),
                'hostId' => $vm->observedHostId !== '' ? $vm->observedHostId : (string) ($vm->hostId ?? ''),
                'status' => $vm->state, 'observedState' => $vm->observedState, 'provenance' => $provenance, 'observedAt' => $now,
            ];
            try {
                $asset = $this->assets->create($ctxInt, [
                    'name' => $this->bounds($vm->name, 'Skywriter virtual machine ' . $vm->id),
                    'type' => 'server',
                    'description' => 'Managed by Skywriter for virtual machine ' . $vm->id . '. CMDB-owned fields remain authoritative.',
                    'lifecycleStatus' => 'active',
                    'criticality' => 'medium',
                    'environment' => 'production',
                    'customFields' => ['skywriter' => $metadata],
                ]);
            } catch (\Throwable) {
                $link = $this->baseLink($existing, 'tenant', $tenantId, $tenantId, 'virtual_machine', $vm->id, 'managed', $ctx);
                $this->linkError($link, 'conflict', 'cmdb_ci_create_failed');
                $this->saveLink($link);
                $this->publishConflict($ctx, $link, $vm->name, 'cmdb_ci_create_failed', $provenance);
                return $link;
            }
            $vm->ciId = $asset->id;
            $vm->updatedAt = Dates::now();
            $this->repo->saveVm($vm);
            $link = $this->baseLink($existing, 'tenant', $tenantId, $tenantId, 'virtual_machine', $vm->id, 'managed', $ctx);
            $link->ciId = $asset->id;
            $this->applyCiSnapshot($link, $asset);
            $link->status = 'synced';
            $link->errorCode = '';
            $link->lastSyncedAt = Dates::now();
            $link->lastObservedAt = $vm->lastObservedAt ?: Dates::now();
            $link->metadata = ['resourceState' => $vm->state, 'observedState' => $vm->observedState, 'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => $vm->observedHostId !== '' ? $vm->observedHostId : (string) ($vm->hostId ?? ''), 'provenance' => $provenance];
            $this->saveLink($link);
            $this->publish($ctx, 'cmdb.linked', $this->eventPayload($link, $vm->name, $provenance), 'cmdb-linked-' . $link->id . '-' . $asset->id);
            return $link;
        }

        $link = $this->baseLink($existing, 'tenant', $tenantId, $tenantId, 'virtual_machine', $vm->id, $syncMode, $ctx);
        $asset = $this->assetsRepo->find($tenantId, $ciId);
        if ($asset === null) {
            $link = $this->linkError($link, 'orphaned', 'ci_not_found');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, 'ci_not_found', $provenance);
            return $link;
        }
        $link->ciId = $ciId;
        $this->applyCiSnapshot($link, $asset);
        if ($this->ciBelongsToAnotherLink('tenant', $tenantId, $tenantId, $ciId, 'virtual_machine', $vm->id)) {
            $link = $this->linkError($link, 'conflict', 'ci_already_linked');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, 'ci_already_linked', $provenance);
            return $link;
        }
        if ($asset->isDecommissioned()) {
            if ($vm->state === 'deleted') {
                $link->status = 'decommissioned';
                $link->errorCode = '';
                $link->updatedAt = Dates::now();
                $this->saveLink($link);
                return $link;
            }
            $link = $this->linkError($link, 'conflict', 'ci_decommissioned');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, 'ci_decommissioned', $provenance);
            return $link;
        }
        if ($this->identityConflict($asset, 'virtual_machine', $vm->id)) {
            $link = $this->linkError($link, 'conflict', 'cmdb_identity_conflict');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, 'cmdb_identity_conflict', $provenance);
            return $link;
        }
        $ctxInt = $this->integrationContext($ctx, $tenantId);
        $now = Dates::now();
        if ($vm->state === 'deleted') {
            if ($asset->lifecycleStatus !== 'decommissioned') {
                try {
                    $asset = $this->assets->decommission($ctxInt, $ciId, ['reason' => 'Skywriter virtual machine deleted (' . $vm->id . ').']);
                } catch (HttpException $e) {
                    $code = $e->errorCode === 'asset_in_use' ? 'asset_in_use' : 'cmdb_decommission_failed';
                    $link = $this->linkError($link, 'decommission_blocked', $code);
                    $this->saveLink($link);
                    $this->publishConflict($ctx, $link, $vm->name, $code, $provenance);
                    return $link;
                } catch (\Throwable) {
                    $link = $this->linkError($link, 'decommission_blocked', 'cmdb_decommission_failed');
                    $this->saveLink($link);
                    $this->publishConflict($ctx, $link, $vm->name, 'cmdb_decommission_failed', $provenance);
                    return $link;
                }
            }
            $this->applyCiSnapshot($link, $asset);
            $link->status = 'decommissioned';
            $link->errorCode = '';
            $link->lastSyncedAt = $now;
            $link->lastObservedAt = $vm->lastObservedAt ?: $now;
            $link->metadata = ['resourceState' => 'deleted', 'observedState' => $vm->observedState, 'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => $vm->observedHostId !== '' ? $vm->observedHostId : (string) ($vm->hostId ?? ''), 'provenance' => $provenance];
            $this->saveLink($link);
            if (($existing?->status ?? '') !== 'decommissioned') {
                $this->publish($ctx, 'cmdb.decommissioned', $this->eventPayload($link, $vm->name, $provenance), 'cmdb-decommissioned-' . $link->id . '-' . $vm->id);
            }
            return $link;
        }

        $hostId = trim((string) ($placement['hostId'] ?? ''));
        if ($hostId === '') $hostId = $vm->observedHostId !== '' ? $vm->observedHostId : (string) ($vm->hostId ?? '');
        $siteId = trim((string) ($placement['siteId'] ?? $vm->siteId));
        $clusterId = trim((string) ($placement['clusterId'] ?? ($vm->clusterId ?? '')));
        $providerStatus = trim((string) ($placement['status'] ?? $vm->state));
        $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
        $existingSky = is_array($customFields['skywriter'] ?? null) ? $customFields['skywriter'] : [];
        $sky = array_replace($existingSky, [
            'resourceType' => 'virtual_machine',
            'resourceId' => $vm->id,
            'externalIdentity' => $this->externalIdentity('virtual_machine', $vm->id),
            'tenantId' => $tenantId,
            'siteId' => $siteId,
            'clusterId' => $clusterId,
            'hostId' => $hostId,
            'syncMode' => $syncMode,
            'status' => $providerStatus,
            'observedState' => $vm->observedState,
            'provenance' => $provenance,
            'observedAt' => $now,
        ]);
        $customFields['skywriter'] = $sky;
        try {
            $asset = $this->assets->update($ctxInt, $ciId, ['customFields' => $customFields]);
        } catch (HttpException $e) {
            $code = $e->errorCode === 'asset_decommissioned' ? 'ci_decommissioned' : 'cmdb_update_failed';
            $link = $this->linkError($link, 'conflict', $code);
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, $code, $provenance);
            return $link;
        } catch (\Throwable) {
            $link = $this->linkError($link, 'conflict', 'cmdb_update_failed');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $vm->name, 'cmdb_update_failed', $provenance);
            return $link;
        }
        $this->applyCiSnapshot($link, $asset);
        $link->status = 'synced';
        $link->errorCode = '';
        $link->lastSyncedAt = $now;
        $link->lastObservedAt = $vm->lastObservedAt ?: $now;
        $link->metadata = ['resourceState' => $vm->state, 'observedState' => $vm->observedState, 'siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $hostId, 'provenance' => $provenance];
        $this->saveLink($link);
        $stateHash = substr(hash('sha256', $link->ciId . '|' . $providerStatus . '|' . $vm->observedState . '|' . $hostId . '|' . $siteId . '|' . $syncMode), 0, 16);
        if ($existing === null) {
            $this->publish($ctx, 'cmdb.linked', $this->eventPayload($link, $vm->name, $provenance), 'cmdb-linked-' . $link->id . '-' . $stateHash);
        } elseif (
            $existing->status !== $link->status || $existing->errorCode !== $link->errorCode
            || ($existing->metadata['resourceState'] ?? '') !== $vm->state || ($existing->metadata['hostId'] ?? '') !== $hostId
            || ($existing->metadata['observedState'] ?? '') !== $vm->observedState || $existing->ciId !== $link->ciId
        ) {
            $this->publish($ctx, 'cmdb.synced', $this->eventPayload($link, $vm->name, $provenance), 'cmdb-synced-' . $link->id . '-' . $stateHash);
        }
        return $link;
    }

    /**
     * Internal lifecycle sync for a platform fleet host linked to a CI in an
     * explicit tenant context. Hosts are never auto-created as CIs.
     *
     * @param array<string, mixed> $placement
     */
    public function syncHost(AuthContextDTO $ctx, SkywriterKvmHostDTO $host, string $provenance = 'skywriter', ?string $manualSyncMode = null, array $placement = []): ?SkywriterCmdbLinkDTO
    {
        if ($this->readOnly) return null;
        $existing = $this->repo->findPlatformCmdbLinkForResource('host', $host->id);
        $ciId = trim((string) ($host->ciId ?? ''));
        if ($ciId === '' && $existing !== null) $ciId = $existing->ciId;
        if ($ciId === '') return null;
        $ciTenantId = ($existing !== null && $existing->ciTenantId !== '') ? $existing->ciTenantId : $ctx->tenant->id;
        $syncMode = $manualSyncMode ?? ($existing?->syncMode ?? 'linked');
        $link = $this->baseLink($existing, 'platform', '', $ciTenantId, 'host', $host->id, $syncMode, $ctx);
        $asset = $this->assetsRepo->find($ciTenantId, $ciId);
        if ($asset === null) {
            $link = $this->linkError($link, 'orphaned', 'ci_not_found');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $host->name, 'ci_not_found', $provenance);
            return $link;
        }
        $link->ciId = $ciId;
        $this->applyCiSnapshot($link, $asset);
        if ($this->ciBelongsToAnotherLink('platform', '', $ciTenantId, $ciId, 'host', $host->id)) {
            $link = $this->linkError($link, 'conflict', 'ci_already_linked');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $host->name, 'ci_already_linked', $provenance);
            return $link;
        }
        if ($asset->isDecommissioned()) {
            $link = $this->linkError($link, $host->state === 'retired' ? 'decommissioned' : 'conflict', $host->state === 'retired' ? '' : 'ci_decommissioned');
            $this->saveLink($link);
            if ($link->status === 'conflict') $this->publishConflict($ctx, $link, $host->name, 'ci_decommissioned', $provenance);
            return $link;
        }
        if ($this->identityConflict($asset, 'host', $host->id)) {
            $link = $this->linkError($link, 'conflict', 'cmdb_identity_conflict');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $host->name, 'cmdb_identity_conflict', $provenance);
            return $link;
        }
        $ctxInt = $this->integrationContext($ctx, $ciTenantId);
        $now = Dates::now();
        if ($host->state === 'retired') {
            $retiredStatus = trim((string) ($placement['status'] ?? 'retired')) ?: 'retired';
            $retiredHostId = trim((string) ($placement['hostId'] ?? $host->id)) ?: $host->id;
            $retiredSiteId = trim((string) ($placement['siteId'] ?? $host->siteId));
            $retiredClusterId = trim((string) ($placement['clusterId'] ?? ($host->clusterId ?? '')));
            if ($asset->lifecycleStatus !== 'decommissioned') {
                // Record the final provider placement snapshot before governed
                // decommissioning so replacement provenance survives even when
                // an open incident blocks the lifecycle change.
                $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
                $existingSky = is_array($customFields['skywriter'] ?? null) ? $customFields['skywriter'] : [];
                $customFields['skywriter'] = array_replace($existingSky, [
                    'resourceType' => 'host', 'resourceId' => $host->id,
                    'externalIdentity' => $this->externalIdentity('host', $host->id),
                    'tenantId' => $ciTenantId, 'siteId' => $retiredSiteId, 'clusterId' => $retiredClusterId, 'hostId' => $retiredHostId,
                    'syncMode' => $syncMode, 'status' => $retiredStatus, 'provenance' => $provenance, 'observedAt' => $now,
                ]);
                try {
                    $asset = $this->assets->update($ctxInt, $ciId, ['customFields' => $customFields]);
                } catch (\Throwable) {
                    // A projection conflict is surfaced below when decommission fails or via link state.
                }
                try {
                    $asset = $this->assets->decommission($ctxInt, $ciId, ['reason' => 'Skywriter host retired (' . $host->id . ').']);
                } catch (HttpException $e) {
                    $code = $e->errorCode === 'asset_in_use' ? 'asset_in_use' : 'cmdb_decommission_failed';
                    $link = $this->linkError($link, 'decommission_blocked', $code);
                    $link->lastSyncedAt = $now;
                    $link->metadata = ['resourceState' => 'retired', 'siteId' => $retiredSiteId, 'clusterId' => $retiredClusterId, 'hostId' => $retiredHostId, 'provenance' => $provenance];
                    $this->saveLink($link);
                    $this->publishConflict($ctx, $link, $host->name, $code, $provenance);
                    return $link;
                } catch (\Throwable) {
                    $link = $this->linkError($link, 'decommission_blocked', 'cmdb_decommission_failed');
                    $link->lastSyncedAt = $now;
                    $link->metadata = ['resourceState' => 'retired', 'siteId' => $retiredSiteId, 'clusterId' => $retiredClusterId, 'hostId' => $retiredHostId, 'provenance' => $provenance];
                    $this->saveLink($link);
                    $this->publishConflict($ctx, $link, $host->name, 'cmdb_decommission_failed', $provenance);
                    return $link;
                }
            }
            $this->applyCiSnapshot($link, $asset);
            $link->status = 'decommissioned';
            $link->errorCode = '';
            $link->lastSyncedAt = $now;
            $link->lastObservedAt = $host->lastObservedAt !== null && $host->lastObservedAt !== '' ? $host->lastObservedAt : $now;
            $link->metadata = ['resourceState' => 'retired', 'siteId' => $retiredSiteId, 'clusterId' => $retiredClusterId, 'hostId' => $retiredHostId, 'provenance' => $provenance];
            $this->saveLink($link);
            if (($existing?->status ?? '') !== 'decommissioned') {
                $this->publish($ctx, 'cmdb.decommissioned', $this->eventPayload($link, $host->name, $provenance), 'cmdb-decommissioned-' . $link->id . '-' . $host->id);
            }
            return $link;
        }
        $siteId = trim((string) ($placement['siteId'] ?? $host->siteId));
        $clusterId = trim((string) ($placement['clusterId'] ?? ($host->clusterId ?? '')));
        $hostId = trim((string) ($placement['hostId'] ?? $host->id));
        $providerStatus = trim((string) ($placement['status'] ?? $host->state));
        $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
        $existingSky = is_array($customFields['skywriter'] ?? null) ? $customFields['skywriter'] : [];
        $customFields['skywriter'] = array_replace($existingSky, [
            'resourceType' => 'host', 'resourceId' => $host->id,
            'externalIdentity' => $this->externalIdentity('host', $host->id),
            'tenantId' => $ciTenantId, 'siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $hostId,
            'syncMode' => $syncMode, 'status' => $providerStatus, 'provenance' => $provenance, 'observedAt' => $now,
        ]);
        try {
            $asset = $this->assets->update($ctxInt, $ciId, ['customFields' => $customFields]);
        } catch (\Throwable) {
            $link = $this->linkError($link, 'conflict', 'cmdb_update_failed');
            $this->saveLink($link);
            $this->publishConflict($ctx, $link, $host->name, 'cmdb_update_failed', $provenance);
            return $link;
        }
        $this->applyCiSnapshot($link, $asset);
        $link->status = 'synced';
        $link->errorCode = '';
        $link->lastSyncedAt = $now;
        $link->lastObservedAt = $host->lastObservedAt !== null && $host->lastObservedAt !== '' ? $host->lastObservedAt : $now;
        $link->metadata = ['resourceState' => $host->state, 'siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $hostId, 'provenance' => $provenance];
        $this->saveLink($link);
        $stateHash = substr(hash('sha256', $link->ciId . '|' . $providerStatus . '|' . $host->state . '|' . $hostId), 0, 16);
        if ($existing === null) {
            $this->publish($ctx, 'cmdb.linked', $this->eventPayload($link, $host->name, $provenance), 'cmdb-linked-' . $link->id . '-' . $stateHash);
        } elseif ($existing->status !== $link->status || $existing->errorCode !== $link->errorCode || ($existing->metadata['resourceState'] ?? '') !== $host->state || ($existing->metadata['hostId'] ?? '') !== $hostId) {
            $this->publish($ctx, 'cmdb.synced', $this->eventPayload($link, $host->name, $provenance), 'cmdb-synced-' . $link->id . '-' . $stateHash);
        }
        return $link;
    }

    /**
     * Compatibility bridge for existing placement/migration hooks.
     *
     * @param array<string, mixed> $placement
     */
    public function syncResource(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $provenance = 'skywriter', ?string $ciId = null, array $placement = []): ?SkywriterCmdbLinkDTO
    {
        if ($resourceType === 'virtual_machine') {
            $vm = $this->repo->findVm($ctx->tenant->id, $resourceId);
            if ($vm === null) return null;
            $ci = trim((string) ($ciId ?? $vm->ciId ?? ''));
            if ($ci !== '' && ($vm->ciId === null || $vm->ciId === '')) {
                $vm->ciId = $ci;
                $this->repo->saveVm($vm);
            }
            return $this->syncVirtualMachine($ctx, $vm, $provenance, false, null, $placement);
        }
        if ($resourceType === 'host') {
            $host = $this->repo->findHost($resourceId);
            if ($host === null) return null;
            $ci = trim((string) ($ciId ?? $host->ciId ?? ''));
            if ($ci !== '' && ($host->ciId === null || $host->ciId === '')) {
                $host->ciId = $ci;
                $this->repo->saveHost($host);
            }
            return $this->syncHost($ctx, $host, $provenance, null, $placement);
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function linkForResource(AuthContextDTO $ctx, string $resourceType, string $resourceId): ?array
    {
        if (!$this->authorization->can($ctx, 'skywriter_cmdb_link', 'read', $this->objectFor($resourceType === 'host' ? 'platform' : 'tenant', $ctx->tenant->id, $resourceType, $resourceId))) {
            return null;
        }
        if ($resourceType === 'host' && !SkywriterPolicies::fleetMutable($ctx)) return null;
        $link = $this->findLink($resourceType === 'host' ? 'platform' : 'tenant', $ctx->tenant->id, $resourceType, $resourceId);
        if ($link !== null && $link->scope === 'platform' && $link->ciTenantId !== $ctx->tenant->id) {
            // Platform fleet links remain platform-scoped, but a CI belonging
            // to another tenant must not leak through an arbitrary tenant context.
            return null;
        }
        return $link !== null ? $this->linkView($ctx, $link) : null;
    }

    /** @return array<string, mixed> */
    public function listLinks(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'read', $this->objectFor('tenant', $ctx->tenant->id));
        $resourceType = trim((string) ($filters['resourceType'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        $links = $this->repo->cmdbLinksForTenant($ctx->tenant->id);
        if (SkywriterPolicies::fleetMutable($ctx)) {
            foreach ($this->repo->platformCmdbLinks() as $platformLink) {
                if ($platformLink->ciTenantId !== $ctx->tenant->id) continue;
                $links[] = $platformLink;
            }
        }
        foreach ($links as $link) {
            if ($resourceType !== '' && $link->resourceType !== $resourceType) continue;
            if ($status !== '' && $link->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$link->id, $link->resourceType, $link->resourceId, $link->ciId, $link->ciNumber, $link->ciName, $link->status, $link->errorCode])), $search)) continue;
            $rows[] = $this->linkView($ctx, $link);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['resourceType' => $resourceType, 'status' => $status, 'search' => $search], 'permissions' => ['canManage' => $this->cmdbManage($ctx), 'canViewPlatform' => SkywriterPolicies::fleetMutable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function linkResource(AuthContextDTO $ctx, string $resourceType, string $resourceId, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable();
        $resourceType = trim($resourceType);
        if (!in_array($resourceType, $this->configIds('cmdbResourceTypes', SkywriterCmdbLinkDTO::RESOURCE_TYPES), true)) {
            throw HttpException::validation(['resourceType' => 'Select a valid CMDB link resource type.']);
        }
        $this->rejectSecretFields($input);
        $scope = $resourceType === 'host' ? 'platform' : 'tenant';
        $this->assertCan($ctx, 'link', $this->objectFor($scope, $ctx->tenant->id, $resourceType, $resourceId));
        $errors = [];
        $ciId = $this->validateCiId((string) ($input['ciId'] ?? ''), $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $asset = $this->assetsRepo->find($ctx->tenant->id, $ciId);
        if ($asset === null) throw HttpException::validation(['ciId' => 'Choose an existing configuration item in this tenant.']);
        if ($asset->isDecommissioned()) throw HttpException::conflict('Reactivate the configuration item before linking it to Skywriter.', 'ci_decommissioned', ['ciId' => $asset->id]);
        if ($this->identityConflict($asset, $resourceType, $resourceId)) {
            throw HttpException::conflict('The configuration item is linked to another Skywriter resource in CMDB provenance.', 'cmdb_identity_conflict', ['ciId' => $asset->id]);
        }
        if ($this->ciBelongsToAnotherLink($scope, $ctx->tenant->id, $ctx->tenant->id, $ciId, $resourceType, $resourceId)) {
            throw HttpException::conflict('The configuration item is already linked to another Skywriter resource.', 'ci_already_linked', ['ciId' => $asset->id]);
        }
        if ($resourceType === 'virtual_machine') {
            $vm = $this->repo->findVm($ctx->tenant->id, $resourceId);
            if ($vm === null) throw HttpException::notFound('Skywriter virtual machine not found.');
            if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot be linked.', 'skywriter_vm_deleted');
            $vm->ciId = $ciId;
            $vm->updatedAt = Dates::now();
            $this->repo->saveVm($vm);
            $link = $this->syncVirtualMachine($ctx, $vm, 'cmdb.link', false, 'linked');
        } else {
            if (!SkywriterPolicies::fleetMutable($ctx)) throw HttpException::forbidden('Platform authority is required to link a Skywriter host.');
            $host = $this->repo->findHost($resourceId);
            if ($host === null) throw HttpException::notFound('Skywriter host not found.');
            $existingPlatformLink = $this->repo->findPlatformCmdbLinkForResource('host', $host->id);
            if ($existingPlatformLink !== null && $existingPlatformLink->ciTenantId !== '' && $existingPlatformLink->ciTenantId !== $ctx->tenant->id) {
                throw HttpException::conflict('The host is linked to a configuration item in another tenant scope. Unlink it from that tenant context first.', 'cmdb_link_scope_conflict', ['linkId' => $existingPlatformLink->id]);
            }
            $host->ciId = $ciId;
            $host->updatedAt = Dates::now();
            $this->repo->saveHost($host);
            $link = $this->syncHost($ctx, $host, 'cmdb.link', 'linked');
        }
        if ($link === null) throw HttpException::conflict('The CMDB link could not be created.', 'cmdb_link_failed');
        if (in_array($link->status, ['conflict', 'orphaned', 'decommission_blocked'], true)) {
            throw HttpException::conflict('The configuration item could not be linked (' . $link->errorCode . ').', $link->errorCode !== '' ? $link->errorCode : 'cmdb_link_conflict', ['linkId' => $link->id, 'status' => $link->status]);
        }
        return ['link' => $this->linkView($ctx, $link), 'resourceType' => $resourceType, 'resourceId' => $resourceId];
    }

    /** @return array<string, mixed> */
    public function reconcileResource(AuthContextDTO $ctx, string $resourceType, string $resourceId): array
    {
        $this->requireEnabled($ctx); $this->assertWritable();
        $resourceType = trim($resourceType);
        if (!in_array($resourceType, $this->configIds('cmdbResourceTypes', SkywriterCmdbLinkDTO::RESOURCE_TYPES), true)) {
            throw HttpException::validation(['resourceType' => 'Select a valid CMDB link resource type.']);
        }
        $scope = $resourceType === 'host' ? 'platform' : 'tenant';
        $this->assertCan($ctx, 'reconcile', $this->objectFor($scope, $ctx->tenant->id, $resourceType, $resourceId));
        if ($resourceType === 'virtual_machine') {
            $vm = $this->repo->findVm($ctx->tenant->id, $resourceId);
            if ($vm === null) throw HttpException::notFound('Skywriter virtual machine not found.');
            $link = $this->syncVirtualMachine($ctx, $vm, 'cmdb.reconcile', true);
        } else {
            if (!SkywriterPolicies::fleetMutable($ctx)) throw HttpException::forbidden('Platform authority is required to reconcile a Skywriter host.');
            $host = $this->repo->findHost($resourceId);
            if ($host === null) throw HttpException::notFound('Skywriter host not found.');
            $link = $this->syncHost($ctx, $host, 'cmdb.reconcile');
            if ($link === null) throw HttpException::conflict('Link a configuration item to the host before reconciling.', 'cmdb_link_missing');
        }
        if ($link === null) throw HttpException::conflict('No CMDB link is available to reconcile.', 'cmdb_link_missing');
        return ['link' => $this->linkView($ctx, $link), 'resourceType' => $resourceType, 'resourceId' => $resourceId];
    }

    /** @return array<string, mixed> */
    public function unlinkResource(AuthContextDTO $ctx, string $resourceType, string $resourceId): array
    {
        $this->requireEnabled($ctx); $this->assertWritable();
        $resourceType = trim($resourceType);
        $scope = $resourceType === 'host' ? 'platform' : 'tenant';
        $this->assertCan($ctx, 'unlink', $this->objectFor($scope, $ctx->tenant->id, $resourceType, $resourceId));
        $link = $this->findLink($scope, $ctx->tenant->id, $resourceType, $resourceId);
        if ($link === null) throw HttpException::notFound('Skywriter CMDB link not found.', 'skywriter_cmdb_link_not_found');
        $resourceName = '';
        if ($resourceType === 'virtual_machine') {
            if ($link->scope === 'tenant' && $link->tenantId !== $ctx->tenant->id) throw HttpException::notFound('Skywriter CMDB link not found.', 'skywriter_cmdb_link_not_found');
            $vm = $this->repo->findVm($ctx->tenant->id, $resourceId);
            if ($vm !== null) {
                $resourceName = $vm->name;
                if ($vm->ciId === $link->ciId) {
                    $vm->ciId = null; $vm->updatedAt = Dates::now(); $this->repo->saveVm($vm);
                }
            }
        } else {
            if (!SkywriterPolicies::fleetMutable($ctx)) throw HttpException::forbidden('Platform authority is required to unlink a Skywriter host.');
            $host = $this->repo->findHost($resourceId);
            if ($host !== null) {
                $resourceName = $host->name;
                if ($host->ciId === $link->ciId) {
                    $host->ciId = null; $host->updatedAt = Dates::now(); $this->repo->saveHost($host);
                }
            }
        }
        $asset = $link->ciId !== '' ? $this->assetsRepo->find($link->ciTenantId, $link->ciId) : null;
        if ($asset !== null && !$asset->isDecommissioned()) {
            try {
                $ctxInt = $this->integrationContext($ctx, $link->ciTenantId);
                $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
                unset($customFields['skywriter']);
                $this->assets->update($ctxInt, $asset->id, ['customFields' => $customFields]);
            } catch (\Throwable) {
            }
        }
        $this->deleteLink($link);
        $this->publish($ctx, 'cmdb.unlinked', $this->eventPayload($link, $resourceName, 'cmdb.unlink'), 'cmdb-unlinked-' . $link->id . '-' . Dates::now());
        return ['id' => $link->id, 'deleted' => true, 'resourceType' => $resourceType, 'resourceId' => $resourceId];
    }
}
