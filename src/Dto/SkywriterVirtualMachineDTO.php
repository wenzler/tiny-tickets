<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped VM shell desired/observed record. */
final class SkywriterVirtualMachineDTO
{
    public const STATES = ['pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'];
    public const OBSERVED_STATES = ['pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'];

    /**
     * @param string[] $bootOrder
     * @param array<int, array<string, mixed>> $disks
     * @param array<int, array<string, mixed>> $nics
     * @param string[] $attachedVolumeIds
     * @param array<string, mixed> $observed
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public ?string $vmSpecId = null,
        public ?string $vmPoolId = null,
        public ?string $templateId = null,
        public ?string $sourceVmId = null,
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
        public array $attachedVolumeIds = [],
        public string $state = 'pending',
        public string $observedState = 'pending',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public array $observed = [],
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $state = (string) ($data['state'] ?? 'pending');
        if (!in_array($state, self::STATES, true)) $state = 'pending';
        $observedState = (string) ($data['observedState'] ?? 'pending');
        if (!in_array($observedState, self::OBSERVED_STATES, true)) $observedState = 'pending';
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''), $nullable('vmSpecId'), $nullable('vmPoolId'),
            $nullable('templateId'), $nullable('sourceVmId'), (string) ($data['siteId'] ?? ''),
            $nullable('clusterId'), $nullable('hostId'),
            max(1, (int) ($data['cpuCores'] ?? 2)), max(1, (int) ($data['memoryGiB'] ?? 4)),
            ($data['numaEnabled'] ?? false) === true, (string) ($data['firmware'] ?? 'uefi'),
            ($data['tpmEnabled'] ?? false) === true,
            is_array($data['bootOrder'] ?? null) ? array_values(array_map('strval', $data['bootOrder'])) : ['disk', 'network'],
            is_array($data['disks'] ?? null) ? array_values(array_filter($data['disks'], 'is_array')) : [],
            is_array($data['nics'] ?? null) ? array_values(array_filter($data['nics'], 'is_array')) : [],
            is_array($data['attachedVolumeIds'] ?? null) ? array_values(array_map('strval', $data['attachedVolumeIds'])) : [],
            $state, $observedState, (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)), max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'), $nullable('lastError'),
            is_array($data['observed'] ?? null) ? $data['observed'] : [],
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name,
            'description' => $this->description, 'vmSpecId' => $this->vmSpecId, 'vmPoolId' => $this->vmPoolId,
            'templateId' => $this->templateId, 'sourceVmId' => $this->sourceVmId,
            'siteId' => $this->siteId, 'clusterId' => $this->clusterId, 'hostId' => $this->hostId,
            'cpuCores' => $this->cpuCores, 'memoryGiB' => $this->memoryGiB,
            'numaEnabled' => $this->numaEnabled, 'firmware' => $this->firmware,
            'tpmEnabled' => $this->tpmEnabled, 'bootOrder' => $this->bootOrder,
            'disks' => $this->disks, 'nics' => $this->nics,
            'attachedVolumeIds' => $this->attachedVolumeIds,
            'state' => $this->state, 'observedState' => $this->observedState,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration, 'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt, 'lastError' => $this->lastError,
            'observed' => $this->observed,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
