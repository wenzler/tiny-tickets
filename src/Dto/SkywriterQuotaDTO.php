<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped resource quota intent evaluated by provider admission hooks. */
final class SkywriterQuotaDTO
{
    public const STATUSES = ['active', 'disabled'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $resourceType,
        public int $limitValue = 0,
        public ?string $siteId = null,
        public string $description = '',
        public string $status = 'active',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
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
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['resourceType'] ?? ''),
            max(0, (int) ($data['limitValue'] ?? 0)),
            $nullable('siteId'),
            (string) ($data['description'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'active',
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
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
            'resourceType' => $this->resourceType,
            'limitValue' => $this->limitValue,
            'siteId' => $this->siteId,
            'description' => $this->description,
            'status' => $this->status,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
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
