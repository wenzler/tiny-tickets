<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped storage pool desired record belonging to a storage cluster. */
final class SkywriterStoragePoolDTO
{
    public const STATUSES = ['planned', 'active', 'maintenance', 'retired'];
    public const DEVICE_CLASSES = ['ssd', 'hdd', 'nvme'];

    public function __construct(
        public string $id,
        public string $name,
        public string $storageClusterId,
        public string $description = '',
        public string $deviceClass = 'ssd',
        public int $replication = 3,
        public int $capacityGiB = 0,
        public string $placementPolicy = '',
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
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'active');
        $deviceClass = (string) ($data['deviceClass'] ?? 'ssd');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['storageClusterId'] ?? ''),
            (string) ($data['description'] ?? ''),
            in_array($deviceClass, self::DEVICE_CLASSES, true) ? $deviceClass : 'ssd',
            max(1, min(6, (int) ($data['replication'] ?? 3))),
            max(0, (int) ($data['capacityGiB'] ?? 0)),
            (string) ($data['placementPolicy'] ?? ''),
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
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'storageClusterId' => $this->storageClusterId,
            'description' => $this->description,
            'deviceClass' => $this->deviceClass,
            'replication' => $this->replication,
            'capacityGiB' => $this->capacityGiB,
            'placementPolicy' => $this->placementPolicy,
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
        ];
    }
}
