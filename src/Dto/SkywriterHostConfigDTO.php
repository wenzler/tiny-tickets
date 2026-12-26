<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped KVM host configuration/build profile record. */
final class SkywriterHostConfigDTO
{
    public const BOOT_MODES = ['pxe', 'uefi', 'disk'];

    public function __construct(
        public string $id,
        public string $name,
        public ?string $siteId = null,
        public ?string $clusterId = null,
        public ?string $hostId = null,
        public ?string $imageId = null,
        public string $bootMode = 'pxe',
        public int $cpuCores = 0,
        public int $memoryGiB = 0,
        public bool $numaEnabled = false,
        public string $networkProfile = '',
        public string $storageProfile = '',
        public string $description = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $bootMode = strtolower(trim((string) ($data['bootMode'] ?? 'pxe')));
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            $nullable('siteId'),
            $nullable('clusterId'),
            $nullable('hostId'),
            $nullable('imageId'),
            in_array($bootMode, self::BOOT_MODES, true) ? $bootMode : 'pxe',
            max(0, (int) ($data['cpuCores'] ?? 0)),
            max(0, (int) ($data['memoryGiB'] ?? 0)),
            ($data['numaEnabled'] ?? false) === true,
            (string) ($data['networkProfile'] ?? ''),
            (string) ($data['storageProfile'] ?? ''),
            (string) ($data['description'] ?? ''),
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
            'siteId' => $this->siteId,
            'clusterId' => $this->clusterId,
            'hostId' => $this->hostId,
            'imageId' => $this->imageId,
            'bootMode' => $this->bootMode,
            'cpuCores' => $this->cpuCores,
            'memoryGiB' => $this->memoryGiB,
            'numaEnabled' => $this->numaEnabled,
            'networkProfile' => $this->networkProfile,
            'storageProfile' => $this->storageProfile,
            'description' => $this->description,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
