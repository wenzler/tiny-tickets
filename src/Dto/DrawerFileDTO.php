<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** Immutable stored file version / inline image in Doc Drawer. */
final class DrawerFileDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $drawerId,
        public ?string $nodeId,
        public string $filename,
        public string $mime,
        public string $extension,
        public int $sizeBytes,
        public string $sha256,
        public string $uploadedById,
        public string $uploadedByName,
        public string $createdAt,
    ) {
    }

    public static function fromArray(array $d): self
    {
        return new self(
            (string) ($d['id'] ?? ''), (string) ($d['tenantId'] ?? ''), (string) ($d['drawerId'] ?? ''),
            isset($d['nodeId']) && $d['nodeId'] !== '' ? (string) $d['nodeId'] : null,
            (string) ($d['filename'] ?? ''), (string) ($d['mime'] ?? 'application/octet-stream'),
            (string) ($d['extension'] ?? ''), (int) ($d['sizeBytes'] ?? 0), (string) ($d['sha256'] ?? ''),
            (string) ($d['uploadedById'] ?? ''), (string) ($d['uploadedByName'] ?? ''),
            (string) ($d['createdAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'drawerId' => $this->drawerId,
            'nodeId' => $this->nodeId, 'filename' => $this->filename, 'mime' => $this->mime,
            'extension' => $this->extension, 'sizeBytes' => $this->sizeBytes, 'sha256' => $this->sha256,
            'uploadedById' => $this->uploadedById, 'uploadedByName' => $this->uploadedByName,
            'createdAt' => $this->createdAt,
        ];
    }
}
