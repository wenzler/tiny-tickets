<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped network fabric profile reference (OVN/OVS/VLAN intent). */
final class SkywriterFabricProfileDTO
{
    public const STATUSES = ['planned', 'active', 'maintenance', 'retired'];

    public function __construct(
        public string $id,
        public string $name,
        public string $provider = 'ovn',
        public string $description = '',
        public string $status = 'active',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'active');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['provider'] ?? 'ovn'),
            (string) ($data['description'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'active',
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
            'provider' => $this->provider,
            'description' => $this->description,
            'status' => $this->status,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
