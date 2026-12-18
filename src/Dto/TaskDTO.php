<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A reusable checklist/task attached to any supported parent record. */
final class TaskDTO
{
    public const STATUSES = ['todo', 'in_progress', 'blocked', 'done', 'cancelled'];

    /** @param array<int, array{id:string,label:string,done:bool}> $checklist @param TimelineEventDTO[] $events */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $parentType,
        public string $parentId,
        public string $title,
        public string $description,
        public int $order,
        public string $status,
        public ?string $assigneeId,
        public ?string $groupId,
        public ?string $dueAt,
        public ?string $completedAt,
        public ?string $completedById,
        public array $checklist,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
        public array $events = [],
        public bool $archived = false,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $checklist = [];
        foreach (($d['checklist'] ?? []) as $item) {
            if (is_array($item)) {
                $checklist[] = [
                    'id' => (string) ($item['id'] ?? ''),
                    'label' => (string) ($item['label'] ?? ''),
                    'done' => (bool) ($item['done'] ?? false),
                ];
            }
        }
        $events = [];
        foreach (($d['events'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = TimelineEventDTO::fromArray($event);
            }
        }
        $n = static fn (string $k): ?string => isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : null;
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['parentType'] ?? ''),
            (string) ($d['parentId'] ?? ''),
            (string) ($d['title'] ?? ''),
            (string) ($d['description'] ?? ''),
            (int) ($d['order'] ?? 0),
            in_array($d['status'] ?? 'todo', self::STATUSES, true) ? (string) $d['status'] : 'todo',
            $n('assigneeId'),
            $n('groupId'),
            $n('dueAt'),
            $n('completedAt'),
            $n('completedById'),
            $checklist,
            (string) ($d['createdById'] ?? ''),
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            $events,
            (bool) ($d['archived'] ?? false),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId,
            'parentType' => $this->parentType, 'parentId' => $this->parentId,
            'title' => $this->title, 'description' => $this->description,
            'order' => $this->order, 'status' => $this->status,
            'assigneeId' => $this->assigneeId, 'groupId' => $this->groupId,
            'dueAt' => $this->dueAt, 'completedAt' => $this->completedAt,
            'completedById' => $this->completedById, 'checklist' => array_values($this->checklist),
            'createdById' => $this->createdById, 'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'archived' => $this->archived,
        ];
    }
}
