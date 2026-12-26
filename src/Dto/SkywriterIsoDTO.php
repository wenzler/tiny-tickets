<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped ISO/template media reference desired record (non-secret metadata only). */
final class SkywriterIsoDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $version = '',
        public string $sourceUrl = '',
        public string $checksum = '',
        public int $sizeGiB = 0,
        public string $description = '',
        public bool $active = true,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['version'] ?? ''), (string) ($data['sourceUrl'] ?? ''),
            (string) ($data['checksum'] ?? ''), max(0, (int) ($data['sizeGiB'] ?? 0)),
            (string) ($data['description'] ?? ''), ($data['active'] ?? true) !== false,
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name,
            'version' => $this->version, 'sourceUrl' => $this->sourceUrl, 'checksum' => $this->checksum,
            'sizeGiB' => $this->sizeGiB, 'description' => $this->description, 'active' => $this->active,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
