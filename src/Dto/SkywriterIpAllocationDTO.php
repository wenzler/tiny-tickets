<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped IP allocation intent against a platform subnet. */
final class SkywriterIpAllocationDTO
{
    public const STATUSES = ['reserved', 'allocated', 'released'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $subnetId,
        public string $networkId = '',
        public string $address = '',
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public string $label = '',
        public string $status = 'reserved',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public ?string $releasedAt = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'reserved');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['subnetId'] ?? ''),
            (string) ($data['networkId'] ?? ''),
            (string) ($data['address'] ?? ''),
            $nullable('resourceType'),
            $nullable('resourceId'),
            (string) ($data['label'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'reserved',
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            $nullable('releasedAt'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'subnetId' => $this->subnetId,
            'networkId' => $this->networkId,
            'address' => $this->address,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'label' => $this->label,
            'status' => $this->status,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'releasedAt' => $this->releasedAt,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
