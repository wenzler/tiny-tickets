<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class SprintDTO
{
    /** @param array<string, array{checked: bool, notes: string}> $reviewChecklist */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public string $name,
        public string $goal,
        public string $status,
        public string $startDate,
        public string $endDate,
        public ?int $capacityPoints,
        public array $reviewChecklist,
        public string $reviewNotes,
        public string $retrospective,
        public ?string $startedAt,
        public ?string $completedAt,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $checklist = [];
        if (is_array($data['reviewChecklist'] ?? null)) {
            foreach ($data['reviewChecklist'] as $id => $item) {
                if (is_string($id) && is_array($item)) {
                    $checklist[$id] = [
                        'checked' => (bool) ($item['checked'] ?? false),
                        'notes' => (string) ($item['notes'] ?? ''),
                    ];
                }
            }
        }
        $cap = array_key_exists('capacityPoints', $data) && $data['capacityPoints'] !== null && $data['capacityPoints'] !== ''
            ? max(0, (int) $data['capacityPoints']) : null;
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['goal'] ?? ''),
            (string) ($data['status'] ?? 'planned'),
            (string) ($data['startDate'] ?? ''),
            (string) ($data['endDate'] ?? ''),
            $cap,
            $checklist,
            (string) ($data['reviewNotes'] ?? ''),
            (string) ($data['retrospective'] ?? ''),
            $nullable('startedAt'),
            $nullable('completedAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['archived'] ?? false),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'projectId' => $this->projectId,
            'name' => $this->name,
            'goal' => $this->goal,
            'status' => $this->status,
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
            'capacityPoints' => $this->capacityPoints,
            'reviewChecklist' => $this->reviewChecklist,
            'reviewNotes' => $this->reviewNotes,
            'retrospective' => $this->retrospective,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'archived' => $this->archived,
        ];
    }
}
