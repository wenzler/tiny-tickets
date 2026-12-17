<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A Doc Drawer space (drawer). */
final class DrawerDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $key,
        public string $name,
        public string $description,
        public string $visibility,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $visibility = (string) ($d['visibility'] ?? 'tenant');
        if (!in_array($visibility, ['tenant', 'restricted'], true)) {
            $visibility = 'tenant';
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            strtoupper(trim((string) ($d['key'] ?? ''))),
            (string) ($d['name'] ?? ''),
            (string) ($d['description'] ?? ''),
            $visibility,
            (string) ($d['createdBy'] ?? ''),
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            (bool) ($d['archived'] ?? false),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'key' => $this->key,
            'name' => $this->name, 'description' => $this->description,
            'visibility' => $this->visibility, 'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt, 'archived' => $this->archived,
        ];
    }
}
