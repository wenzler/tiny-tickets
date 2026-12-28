<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Explicit, non-secret correlation between a Skywriter resource and a Tiny
 * Tickets CMDB configuration item. Tenant VMs link to CIs in their owning
 * tenant; platform fleet hosts use platform-scoped links to a CI in an
 * explicitly selected tenant and are hidden from tenant projections.
 */
final class SkywriterCmdbLinkDTO
{
    public const SCOPES = ['platform', 'tenant'];
    public const RESOURCE_TYPES = ['virtual_machine', 'host'];
    public const SYNC_MODES = ['managed', 'linked'];
    public const STATUSES = ['linked', 'synced', 'conflict', 'decommission_blocked', 'decommissioned', 'orphaned'];

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $scope = 'tenant',
        public string $resourceType = 'virtual_machine',
        public string $resourceId = '',
        public string $externalIdentity = '',
        public string $ciTenantId = '',
        public string $ciId = '',
        public string $ciNumber = '',
        public string $ciName = '',
        public string $ciType = '',
        public string $ciLifecycleStatus = '',
        public string $syncMode = 'managed',
        public string $status = 'linked',
        public string $errorCode = '',
        public string $lastSyncedAt = '',
        public string $lastObservedAt = '',
        public array $metadata = [],
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public string $sourceSystem = 'skywriter',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        $resourceType = (string) ($data['resourceType'] ?? 'virtual_machine');
        if (!in_array($resourceType, self::RESOURCE_TYPES, true)) $resourceType = 'virtual_machine';
        $syncMode = (string) ($data['syncMode'] ?? 'managed');
        if (!in_array($syncMode, self::SYNC_MODES, true)) $syncMode = 'linked';
        $status = (string) ($data['status'] ?? 'linked');
        if (!in_array($status, self::STATUSES, true)) $status = 'conflict';
        $nullable = static fn (string $key): string => isset($data[$key]) && $data[$key] !== null ? trim((string) $data[$key]) : '';
        return new self(
            $nullable('id'), $nullable('tenantId'), $scope, $resourceType, $nullable('resourceId'),
            $nullable('externalIdentity'), $nullable('ciTenantId'), $nullable('ciId'), $nullable('ciNumber'),
            $nullable('ciName'), $nullable('ciType'), $nullable('ciLifecycleStatus'), $syncMode, $status,
            $nullable('errorCode'), $nullable('lastSyncedAt'), $nullable('lastObservedAt'),
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            $nullable('createdBy'), $nullable('updatedBy'), $nullable('createdAt'), $nullable('updatedAt'),
            ($nullable('sourceSystem') !== '' ? $nullable('sourceSystem') : 'skywriter'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'scope' => $this->scope,
            'resourceType' => $this->resourceType, 'resourceId' => $this->resourceId,
            'externalIdentity' => $this->externalIdentity, 'ciTenantId' => $this->ciTenantId,
            'ciId' => $this->ciId, 'ciNumber' => $this->ciNumber, 'ciName' => $this->ciName,
            'ciType' => $this->ciType, 'ciLifecycleStatus' => $this->ciLifecycleStatus,
            'syncMode' => $this->syncMode, 'status' => $this->status, 'errorCode' => $this->errorCode,
            'lastSyncedAt' => $this->lastSyncedAt, 'lastObservedAt' => $this->lastObservedAt,
            'metadata' => $this->metadata, 'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'sourceSystem' => $this->sourceSystem !== '' ? $this->sourceSystem : 'skywriter',
        ];
    }
}
