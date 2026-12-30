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
        public array $antiAffinityTags = [],
        public string $migrationState = 'idle',
        public string $migrationMode = '',
        public ?string $migrationSourceHostId = null,
        public ?string $migrationTargetHostId = null,
        public int $migrationProgress = 0,
        public ?string $migrationStartedAt = null,
        public ?string $migrationCompletedAt = null,
        public string $observedHostId = '',
        public ?string $ciId = null,
        public ?string $guestImageId = null,
        /** @var array<string, mixed> */
        public array $cloudInit = [],
        public ?string $ownerId = null,
        public ?string $ownerTeamId = null,
        /** @var array<int,array<string,mixed>|string> */
        public array $sharedWith = [],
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
            is_array($data['antiAffinityTags'] ?? null) ? array_values(array_filter(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $data['antiAffinityTags']), static fn (string $v): bool => $v !== '')) : [],
            in_array((string) ($data['migrationState'] ?? 'idle'), ['idle', 'migrating', 'migrated', 'failed', 'cancelled'], true) ? (string) ($data['migrationState'] ?? 'idle') : 'idle',
            (string) ($data['migrationMode'] ?? ''),
            $nullable('migrationSourceHostId'),
            $nullable('migrationTargetHostId'),
            max(0, min(100, (int) ($data['migrationProgress'] ?? 0))),
            $nullable('migrationStartedAt'),
            $nullable('migrationCompletedAt'),
            (string) ($data['observedHostId'] ?? ''),
            $nullable('ciId'),
            $nullable('guestImageId'),
            is_array($data['cloudInit'] ?? null) ? $data['cloudInit'] : [],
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
            'antiAffinityTags' => array_values($this->antiAffinityTags),
            'migrationState' => $this->migrationState,
            'migrationMode' => $this->migrationMode,
            'migrationSourceHostId' => $this->migrationSourceHostId,
            'migrationTargetHostId' => $this->migrationTargetHostId,
            'migrationProgress' => $this->migrationProgress,
            'migrationStartedAt' => $this->migrationStartedAt,
            'migrationCompletedAt' => $this->migrationCompletedAt,
            'observedHostId' => $this->observedHostId,
            'ciId' => $this->ciId,
            'guestImageId' => $this->guestImageId,
            'cloudInit' => $this->cloudInit,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
