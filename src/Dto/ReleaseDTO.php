<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * ITIL release/deployment aggregate. A ReleaseDTO groups approved changes into
 * a planned UTC deployment window with a go/no-go checklist, then records the
 * deployment outcome, rollback notes, verification result and linked incidents.
 */
final class ReleaseDTO
{
    /**
     * @param string[] $changeIds linked change request ids
     * @param array<int, array{id:string,label:string,done:bool,notes:string}> $goNoGo checklist items
     * @param string[] $incidentIds linked post-release/incident ids
     * @param TimelineEventDTO[] $events audit timeline
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $reference,
        public string $name,
        public string $description,
        public string $version,
        public ?string $ownerId,
        public ?string $supportGroupId,
        public string $status,
        public string $plannedStart,
        public string $plannedEnd,
        public ?string $maintenanceWindowId,
        public array $changeIds,
        public array $goNoGo,
        public ?string $actualStart,
        public ?string $actualEnd,
        public ?string $outcome,
        public string $outcomeNotes,
        public ?string $rollbackReason,
        public ?string $verificationResult,
        public array $incidentIds,
        public string $createdById,
        public ?string $cancelledAt,
        public ?string $cancelledById,
        public ?string $cancelReason,
        public array $events,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $events = [];
        foreach (($data['events'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = TimelineEventDTO::fromArray($event);
            }
        }
        $goNoGo = [];
        foreach (($data['goNoGo'] ?? []) as $index => $item) {
            if (is_string($item)) {
                $label = trim($item);
                if ($label !== '') {
                    $goNoGo[] = ['id' => 'gng_' . ($index + 1), 'label' => $label, 'done' => false, 'notes' => ''];
                }
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['label'] ?? $item['title'] ?? $item['name'] ?? ''));
            if ($label === '') {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            $goNoGo[] = [
                'id' => $id !== '' ? $id : 'gng_' . ($index + 1),
                'label' => $label,
                'done' => (bool) ($item['done'] ?? false),
                'notes' => trim((string) ($item['notes'] ?? '')),
            ];
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            reference: (string) ($data['reference'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            version: (string) ($data['version'] ?? ''),
            ownerId: self::nullableString($data, 'ownerId'),
            supportGroupId: self::nullableString($data, 'supportGroupId'),
            status: (string) ($data['status'] ?? 'planned'),
            plannedStart: (string) ($data['plannedStart'] ?? ''),
            plannedEnd: (string) ($data['plannedEnd'] ?? ''),
            maintenanceWindowId: self::nullableString($data, 'maintenanceWindowId'),
            changeIds: self::stringList($data['changeIds'] ?? []),
            goNoGo: $goNoGo,
            actualStart: self::nullableString($data, 'actualStart'),
            actualEnd: self::nullableString($data, 'actualEnd'),
            outcome: self::nullableString($data, 'outcome'),
            outcomeNotes: (string) ($data['outcomeNotes'] ?? ''),
            rollbackReason: self::nullableString($data, 'rollbackReason'),
            verificationResult: self::nullableString($data, 'verificationResult'),
            incidentIds: self::stringList($data['incidentIds'] ?? []),
            createdById: (string) ($data['createdById'] ?? ''),
            cancelledAt: self::nullableString($data, 'cancelledAt'),
            cancelledById: self::nullableString($data, 'cancelledById'),
            cancelReason: self::nullableString($data, 'cancelReason'),
            events: $events,
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
            archived: (bool) ($data['archived'] ?? false),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'reference' => $this->reference,
            'name' => $this->name,
            'description' => $this->description,
            'version' => $this->version,
            'ownerId' => $this->ownerId,
            'supportGroupId' => $this->supportGroupId,
            'status' => $this->status,
            'plannedStart' => $this->plannedStart,
            'plannedEnd' => $this->plannedEnd,
            'maintenanceWindowId' => $this->maintenanceWindowId,
            'changeIds' => array_values($this->changeIds),
            'goNoGo' => array_values(array_map(static fn (array $item): array => [
                'id' => (string) $item['id'],
                'label' => (string) $item['label'],
                'done' => (bool) $item['done'],
                'notes' => (string) ($item['notes'] ?? ''),
            ], $this->goNoGo)),
            'actualStart' => $this->actualStart,
            'actualEnd' => $this->actualEnd,
            'outcome' => $this->outcome,
            'outcomeNotes' => $this->outcomeNotes,
            'rollbackReason' => $this->rollbackReason,
            'verificationResult' => $this->verificationResult,
            'incidentIds' => array_values($this->incidentIds),
            'createdById' => $this->createdById,
            'cancelledAt' => $this->cancelledAt,
            'cancelledById' => $this->cancelledById,
            'cancelReason' => $this->cancelReason,
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'archived' => $this->archived,
        ];
    }

    /** @return string[] */
    private static function stringList(mixed $value): array
    {
        $out = [];
        if (!is_array($value)) {
            return $out;
        }
        foreach ($value as $item) {
            if (is_string($item) && $item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    private static function nullableString(array $data, string $key): ?string
    {
        return isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
    }
}
