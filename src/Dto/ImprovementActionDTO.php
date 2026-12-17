<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Continual improvement register entry linked to a PIR, problem, feedback or change. */
final class ImprovementActionDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $title,
        public string $description,
        public string $sourceType,
        public ?string $sourceId,
        public string $sourceLabel,
        public string $priority,
        public string $status,
        public ?string $ownerId,
        public ?string $dueDate,
        public string $benefit,
        public string $progressNotes,
        public ?string $completedAt,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['title'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['sourceType'] ?? 'other'),
            isset($data['sourceId']) && $data['sourceId'] !== '' ? (string) $data['sourceId'] : null,
            (string) ($data['sourceLabel'] ?? ''),
            (string) ($data['priority'] ?? 'medium'),
            (string) ($data['status'] ?? 'open'),
            isset($data['ownerId']) && $data['ownerId'] !== '' ? (string) $data['ownerId'] : null,
            isset($data['dueDate']) && $data['dueDate'] !== '' ? (string) $data['dueDate'] : null,
            (string) ($data['benefit'] ?? ''),
            (string) ($data['progressNotes'] ?? ''),
            isset($data['completedAt']) && $data['completedAt'] !== '' ? (string) $data['completedAt'] : null,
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
            'title' => $this->title,
            'description' => $this->description,
            'sourceType' => $this->sourceType,
            'sourceId' => $this->sourceId,
            'sourceLabel' => $this->sourceLabel,
            'priority' => $this->priority,
            'status' => $this->status,
            'ownerId' => $this->ownerId,
            'dueDate' => $this->dueDate,
            'benefit' => $this->benefit,
            'progressNotes' => $this->progressNotes,
            'completedAt' => $this->completedAt,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
