<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped VM placement/capacity pool desired record. */
final class SkywriterVmPoolDTO
{
    public const STATUSES = ['active', 'disabled'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public ?string $siteId = null,
        public int $maxVms = 0,
        public int $vcpuLimit = 0,
        public int $memoryGiBLimit = 0,
        public string $status = 'active',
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
        $status = (string) ($data['status'] ?? 'active');
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''), $nullable('siteId'),
            max(0, (int) ($data['maxVms'] ?? 0)), max(0, (int) ($data['vcpuLimit'] ?? 0)),
            max(0, (int) ($data['memoryGiBLimit'] ?? 0)),
            in_array($status, self::STATUSES, true) ? $status : 'active',
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
            isset($data['ownerId']) && is_string($data['ownerId']) && trim((string) $data['ownerId']) !== '' ? trim((string) $data['ownerId']) : null,
            isset($data['ownerTeamId']) && is_string($data['ownerTeamId']) && trim((string) $data['ownerTeamId']) !== '' ? trim((string) $data['ownerTeamId']) : null,
            is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name,
            'description' => $this->description, 'siteId' => $this->siteId,
            'maxVms' => $this->maxVms, 'vcpuLimit' => $this->vcpuLimit,
            'memoryGiBLimit' => $this->memoryGiBLimit, 'status' => $this->status,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
