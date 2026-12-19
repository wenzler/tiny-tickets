<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class WorkItemDTO
{
    /**
     * @param string[] $labels
     * @param CommentDTO[] $comments
     * @param TimelineEventDTO[] $events
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public int $number,
        public string $reference,
        public string $type,
        public string $title,
        public string $description,
        public string $status,
        public string $priority,
        public ?string $assigneeId,
        public string $reporterId,
        public ?string $epicId,
        public ?string $parentId,
        public ?string $sprintId,
        public ?int $storyPoints,
        public ?float $estimateHours,
        public ?float $remainingHours,
        public ?string $startDate,
        public ?string $dueDate,
        public array $labels,
        public string $acceptanceCriteria,
        public ?string $phase,
        public int $rank,
        public ?string $completedAt,
        public array $comments,
        public array $events,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
        /** @var string[] */
        public array $dependsOnIds = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $labels = [];
        foreach (($data['labels'] ?? []) as $label) {
            if (is_string($label)) {
                $label = trim($label);
                if ($label !== '' && !in_array($label, $labels, true)) {
                    $labels[] = $label;
                }
            }
        }
        $comments = [];
        foreach (($data['comments'] ?? []) as $comment) {
            if (is_array($comment)) {
                $comments[] = CommentDTO::fromArray($comment);
            }
        }
        $events = [];
        foreach (($data['events'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = TimelineEventDTO::fromArray($event);
            }
        }
        $dependsOnIds = [];
        $rawDeps = $data['dependsOnIds'] ?? [];
        if (is_string($rawDeps)) {
            $decoded = json_decode($rawDeps, true);
            $rawDeps = is_array($decoded) ? $decoded : explode(',', $rawDeps);
        }
        if (is_array($rawDeps)) {
            foreach ($rawDeps as $depId) {
                if (is_string($depId) || is_int($depId)) {
                    $depId = trim((string) $depId);
                    if ($depId !== '' && !in_array($depId, $dependsOnIds, true)) {
                        $dependsOnIds[] = $depId;
                    }
                }
            }
        }
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $points = array_key_exists('storyPoints', $data) && $data['storyPoints'] !== null && $data['storyPoints'] !== ''
            ? (int) $data['storyPoints'] : null;
        $hours = static fn (string $key): ?float => array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== ''
            ? (float) $data[$key] : null;

        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            (int) ($data['number'] ?? 0),
            (string) ($data['reference'] ?? ''),
            (string) ($data['type'] ?? 'task'),
            (string) ($data['title'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['status'] ?? 'backlog'),
            (string) ($data['priority'] ?? 'medium'),
            $nullable('assigneeId'),
            (string) ($data['reporterId'] ?? ''),
            $nullable('epicId'),
            $nullable('parentId'),
            $nullable('sprintId'),
            $points,
            $hours('estimateHours'),
            $hours('remainingHours'),
            $nullable('startDate'),
            $nullable('dueDate'),
            $labels,
            (string) ($data['acceptanceCriteria'] ?? ''),
            $nullable('phase'),
            (int) ($data['rank'] ?? 0),
            $nullable('completedAt'),
            $comments,
            $events,
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['archived'] ?? false),
            $dependsOnIds,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'projectId' => $this->projectId,
            'number' => $this->number,
            'reference' => $this->reference,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'priority' => $this->priority,
            'assigneeId' => $this->assigneeId,
            'reporterId' => $this->reporterId,
            'epicId' => $this->epicId,
            'parentId' => $this->parentId,
            'sprintId' => $this->sprintId,
            'storyPoints' => $this->storyPoints,
            'estimateHours' => $this->estimateHours,
            'remainingHours' => $this->remainingHours,
            'startDate' => $this->startDate,
            'dueDate' => $this->dueDate,
            'labels' => array_values($this->labels),
            'acceptanceCriteria' => $this->acceptanceCriteria,
            'phase' => $this->phase,
            'rank' => $this->rank,
            'completedAt' => $this->completedAt,
            'comments' => array_map(static fn (CommentDTO $c): array => $c->toArray(), $this->comments),
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'archived' => $this->archived,
            'dependsOnIds' => array_values($this->dependsOnIds),
        ];
    }
}
