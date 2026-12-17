<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A change freeze/blackout or preferred maintenance window. Freeze windows
 * overlapping a change block submission/approval/start; maintenance windows
 * are planning aids shown on the change calendar.
 */
final class ChangeCalendarWindowDTO
{
    /** @param string[] $assetIds */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $type,
        public string $start,
        public string $end,
        public string $description,
        public array $assetIds,
        public bool $active,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $assetIds = [];
        foreach (($data['assetIds'] ?? []) as $id) {
            if (is_string($id) && $id !== '' && !in_array($id, $assetIds, true)) {
                $assetIds[] = $id;
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['type'] ?? 'freeze'),
            (string) ($data['start'] ?? ''),
            (string) ($data['end'] ?? ''),
            (string) ($data['description'] ?? ''),
            $assetIds,
            (bool) ($data['active'] ?? true),
            (string) ($data['createdById'] ?? ''),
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
            'name' => $this->name,
            'type' => $this->type,
            'start' => $this->start,
            'end' => $this->end,
            'description' => $this->description,
            'assetIds' => array_values($this->assetIds),
            'active' => $this->active,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
