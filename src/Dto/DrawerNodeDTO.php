<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A node in a Doc Drawer tree: folder, Markdown page or versioned file. */
final class DrawerNodeDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $drawerId,
        public ?string $parentId,
        public string $type,
        public string $title,
        public int $position,
        public bool $restricted,
        public ?string $currentRevisionId,
        public ?string $currentFileId,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
        public ?string $publishedRevisionId = null,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $nullable = static fn (string $k): ?string => isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : null;
        return new self(
            (string) ($d['id'] ?? ''), (string) ($d['tenantId'] ?? ''), (string) ($d['drawerId'] ?? ''),
            $nullable('parentId'), (string) ($d['type'] ?? 'page'), (string) ($d['title'] ?? ''),
            (int) ($d['position'] ?? 0), (bool) ($d['restricted'] ?? false),
            $nullable('currentRevisionId'), $nullable('currentFileId'),
            (string) ($d['createdBy'] ?? ''), (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''), (bool) ($d['archived'] ?? false),
            isset($d['publishedRevisionId']) && $d['publishedRevisionId'] !== '' ? (string) $d['publishedRevisionId'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'drawerId' => $this->drawerId,
            'parentId' => $this->parentId, 'type' => $this->type, 'title' => $this->title,
            'position' => $this->position, 'restricted' => $this->restricted,
            'currentRevisionId' => $this->currentRevisionId, 'currentFileId' => $this->currentFileId,
            'createdBy' => $this->createdBy, 'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt, 'archived' => $this->archived,
            'publishedRevisionId' => $this->publishedRevisionId,
        ];
    }
}
