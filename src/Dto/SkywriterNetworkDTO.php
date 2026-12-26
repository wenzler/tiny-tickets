<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped network desired record (OVN/OVS/VLAN abstraction). */
final class SkywriterNetworkDTO
{
    public const STATUSES = ['planned', 'active', 'maintenance', 'retired'];

    public function __construct(
        public string $id,
        public string $name,
        public string $siteId,
        public ?string $fabricProfileId = null,
        public string $description = '',
        public ?int $vlan = null,
        public int $mtu = 1500,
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
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            $nullable('fabricProfileId'),
            (string) ($data['description'] ?? ''),
            array_key_exists('vlan', $data) && $data['vlan'] !== null && $data['vlan'] !== '' ? max(0, min(4094, (int) $data['vlan'])) : null,
            max(576, min(9216, (int) ($data['mtu'] ?? 1500))),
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
            'siteId' => $this->siteId,
            'fabricProfileId' => $this->fabricProfileId,
            'description' => $this->description,
            'vlan' => $this->vlan,
            'mtu' => $this->mtu,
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
