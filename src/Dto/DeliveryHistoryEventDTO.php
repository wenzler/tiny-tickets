<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Append-only Scope Crepe delivery history event: structured work-item status,
 * scope, estimate and sprint lifecycle changes used for bounded chart queries.
 */
final class DeliveryHistoryEventDTO
{
    /** @param array<string, mixed> $metrics */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public ?string $sprintId,
        public ?string $workItemId,
        public string $type,
        public ?string $fromStatus,
        public ?string $toStatus,
        public ?string $fromSprintId,
        public ?string $toSprintId,
        public ?int $storyPoints,
        public ?float $estimateHours,
        public ?int $previousStoryPoints,
        public ?float $previousEstimateHours,
        public int $pointsDelta,
        public array $metrics,
        public ?string $actorId,
        public string $occurredAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $points = array_key_exists('storyPoints', $data) && $data['storyPoints'] !== null && $data['storyPoints'] !== ''
            ? (int) $data['storyPoints'] : null;
        $previousPoints = array_key_exists('previousStoryPoints', $data) && $data['previousStoryPoints'] !== null && $data['previousStoryPoints'] !== ''
            ? (int) $data['previousStoryPoints'] : null;
        $hours = static fn (string $key): ?float => array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== ''
            ? (float) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            $nullable('sprintId'),
            $nullable('workItemId'),
            (string) ($data['type'] ?? ''),
            $nullable('fromStatus'),
            $nullable('toStatus'),
            $nullable('fromSprintId'),
            $nullable('toSprintId'),
            $points,
            $hours('estimateHours'),
            $previousPoints,
            $hours('previousEstimateHours'),
            (int) ($data['pointsDelta'] ?? 0),
            is_array($data['metrics'] ?? null) ? $data['metrics'] : [],
            $nullable('actorId'),
            (string) ($data['occurredAt'] ?? ''),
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
            'workItemId' => $this->workItemId,
            'type' => $this->type,
            'fromStatus' => $this->fromStatus,
            'toStatus' => $this->toStatus,
            'fromSprintId' => $this->fromSprintId,
            'toSprintId' => $this->toSprintId,
            'storyPoints' => $this->storyPoints,
            'estimateHours' => $this->estimateHours,
            'previousStoryPoints' => $this->previousStoryPoints,
            'previousEstimateHours' => $this->previousEstimateHours,
            'pointsDelta' => $this->pointsDelta,
            'metrics' => $this->metrics,
            'actorId' => $this->actorId,
            'occurredAt' => $this->occurredAt,
        ];
    }
}
