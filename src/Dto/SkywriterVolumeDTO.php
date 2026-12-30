<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped storage volume desired record referencing platform storage pools. */
final class SkywriterVolumeDTO
{
    public const STATUSES = ['pending', 'available', 'attached', 'maintenance', 'error', 'deleting', 'deleted'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $storagePoolId,
        public ?string $siteId = null,
        public int $sizeGiB = 1,
        public int $iops = 0,
        public bool $encrypted = false,
        public string $description = '',
        public string $status = 'pending',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public ?string $sourceVolumeId = null,
        public ?string $sourceSnapshotId = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $ownerId = null,
        public ?string $ownerTeamId = null,
        /** @var array<int,array<string,mixed>|string> */
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'pending');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['storagePoolId'] ?? ''),
            $nullable('siteId'),
            max(1, (int) ($data['sizeGiB'] ?? 1)),
            max(0, (int) ($data['iops'] ?? 0)),
            ($data['encrypted'] ?? false) === true,
            (string) ($data['description'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'pending',
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            $nullable('sourceVolumeId'),
            $nullable('sourceSnapshotId'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['ownerId']) && is_string($data['ownerId']) && trim((string) $data['ownerId']) !== '' ? trim((string) $data['ownerId']) : null,
            isset($data['ownerTeamId']) && is_string($data['ownerTeamId']) && trim((string) $data['ownerTeamId']) !== '' ? trim((string) $data['ownerTeamId']) : null,
            is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'storagePoolId' => $this->storagePoolId,
            'siteId' => $this->siteId,
            'sizeGiB' => $this->sizeGiB,
            'iops' => $this->iops,
            'encrypted' => $this->encrypted,
            'description' => $this->description,
            'status' => $this->status,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'sourceVolumeId' => $this->sourceVolumeId,
            'sourceSnapshotId' => $this->sourceSnapshotId,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
