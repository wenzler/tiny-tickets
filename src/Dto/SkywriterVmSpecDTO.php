<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped reusable VM specification desired record. */
final class SkywriterVmSpecDTO
{
    /** @param string[] $bootOrder @param array<int, array<string, mixed>> $disks @param array<int, array<string, mixed>> $nics */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $siteId = '',
        public ?string $clusterId = null,
        public ?string $hostId = null,
        public int $cpuCores = 2,
        public int $memoryGiB = 4,
        public bool $numaEnabled = false,
        public string $firmware = 'uefi',
        public bool $tpmEnabled = false,
        public array $bootOrder = ['disk', 'network'],
        public array $disks = [],
        public array $nics = [],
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
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            $nullable('clusterId'),
            $nullable('hostId'),
            max(1, (int) ($data['cpuCores'] ?? 2)),
            max(1, (int) ($data['memoryGiB'] ?? 4)),
            ($data['numaEnabled'] ?? false) === true,
            (string) ($data['firmware'] ?? 'uefi'),
            ($data['tpmEnabled'] ?? false) === true,
            is_array($data['bootOrder'] ?? null) ? array_values(array_map('strval', $data['bootOrder'])) : ['disk', 'network'],
            is_array($data['disks'] ?? null) ? array_values(array_filter($data['disks'], 'is_array')) : [],
            is_array($data['nics'] ?? null) ? array_values(array_filter($data['nics'], 'is_array')) : [],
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
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name,
            'description' => $this->description, 'siteId' => $this->siteId,
            'clusterId' => $this->clusterId, 'hostId' => $this->hostId,
            'cpuCores' => $this->cpuCores, 'memoryGiB' => $this->memoryGiB,
            'numaEnabled' => $this->numaEnabled, 'firmware' => $this->firmware,
            'tpmEnabled' => $this->tpmEnabled, 'bootOrder' => $this->bootOrder,
            'disks' => $this->disks, 'nics' => $this->nics,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
