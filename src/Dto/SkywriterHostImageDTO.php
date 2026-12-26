<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Platform-scoped boot/host image inventory record (ISO, qcow2, raw or PXE entry). */
final class SkywriterHostImageDTO
{
    public const FORMATS = ['iso', 'qcow2', 'raw', 'pxe'];

    public function __construct(
        public string $id,
        public string $name,
        public string $version = '',
        public string $format = 'iso',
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
        $format = strtolower(trim((string) ($data['format'] ?? 'iso')));
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['version'] ?? ''),
            in_array($format, self::FORMATS, true) ? $format : 'iso',
            (string) ($data['sourceUrl'] ?? ''),
            (string) ($data['checksum'] ?? ''),
            max(0, (int) ($data['sizeGiB'] ?? 0)),
            (string) ($data['description'] ?? ''),
            ($data['active'] ?? true) !== false,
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
            'version' => $this->version,
            'format' => $this->format,
            'sourceUrl' => $this->sourceUrl,
            'checksum' => $this->checksum,
            'sizeGiB' => $this->sizeGiB,
            'description' => $this->description,
            'active' => $this->active,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
