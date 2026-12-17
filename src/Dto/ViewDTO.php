<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A saved cross-entity view / search profile (shared or private). */
final class ViewDTO
{
    /** @param array<int, array<string, mixed>> $sections */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ownerId,
        public string $name,
        public string $description,
        public string $icon,
        public string $visibility,
        public bool $isDefault,
        public array $sections,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['ownerId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['icon'] ?? 'bi-collection'),
            in_array(($data['visibility'] ?? 'shared'), ['shared', 'private'], true) ? (string) $data['visibility'] : 'shared',
            (bool) ($data['isDefault'] ?? false),
            is_array($data['sections'] ?? null) ? array_values($data['sections']) : [],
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
            'ownerId' => $this->ownerId,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'visibility' => $this->visibility,
            'isDefault' => $this->isDefault,
            'sections' => array_values($this->sections),
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
