<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Bounded daily delivery rollup for a project or sprint (points, hours, item
 * counts, capacity and blocked count) persisted in project_history.json.
 */
final class DeliverySnapshotDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public ?string $sprintId,
        public string $scope,
        public string $date,
        public float $remainingPoints,
        public float $completedPoints,
        public float $totalPoints,
        public float $remainingHours,
        public float $completedHours,
        public float $totalHours,
        public int $itemCount,
        public int $completedItemCount,
        public ?int $capacityPoints,
        public int $blockedItemCount,
        public string $recordedAt,
        public string $source = 'live',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $capacity = array_key_exists('capacityPoints', $data) && $data['capacityPoints'] !== null && $data['capacityPoints'] !== ''
            ? (int) $data['capacityPoints'] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            $nullable('sprintId'),
            (string) ($data['scope'] ?? ($nullable('sprintId') === null ? 'project' : 'sprint')),
            (string) ($data['date'] ?? ''),
            (float) ($data['remainingPoints'] ?? 0),
            (float) ($data['completedPoints'] ?? 0),
            (float) ($data['totalPoints'] ?? 0),
            (float) ($data['remainingHours'] ?? 0),
            (float) ($data['completedHours'] ?? 0),
            (float) ($data['totalHours'] ?? 0),
            (int) ($data['itemCount'] ?? 0),
            (int) ($data['completedItemCount'] ?? 0),
            $capacity,
            (int) ($data['blockedItemCount'] ?? 0),
            (string) ($data['recordedAt'] ?? ''),
            (string) ($data['source'] ?? 'live'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'projectId' => $this->projectId,
            'sprintId' => $this->sprintId,
            'scope' => $this->scope,
            'date' => $this->date,
            'remainingPoints' => round($this->remainingPoints, 2),
            'completedPoints' => round($this->completedPoints, 2),
            'totalPoints' => round($this->totalPoints, 2),
            'remainingHours' => round($this->remainingHours, 2),
            'completedHours' => round($this->completedHours, 2),
            'totalHours' => round($this->totalHours, 2),
            'itemCount' => $this->itemCount,
            'completedItemCount' => $this->completedItemCount,
            'capacityPoints' => $this->capacityPoints,
            'blockedItemCount' => $this->blockedItemCount,
            'recordedAt' => $this->recordedAt,
            'source' => $this->source,
        ];
    }
}
