<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * ITIL-style change request aggregate. One ChangeDTO maps to one JSON document
 * in changes.json, including its audit events and linked configuration items.
 *
 * Lifecycle: draft -> submitted -> approved/rejected; approved -> in_progress
 * -> completed/failed; draft/submitted/approved can be cancelled. Rejected
 * changes can be edited (back to draft) and resubmitted.
 */
final class ChangeDTO
{
    /**
     * @param string[] $assetIds affected configuration items
     * @param TimelineEventDTO[] $events audit timeline
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $reference,
        public string $title,
        public string $description,
        public string $reason,
        public string $type,
        public string $risk,
        public string $impact,
        public string $category,
        public string $plannedStart,
        public string $plannedEnd,
        public array $assetIds,
        public string $implementationPlan,
        public string $rollbackPlan,
        public string $testPlan,
        public string $status,
        public string $createdById,
        public ?string $submittedAt,
        public ?string $submittedById,
        public ?string $decidedAt,
        public ?string $decidedById,
        public ?string $decisionNote,
        public ?string $startedAt,
        public ?string $startedById,
        public ?string $actualEndAt,
        public ?string $outcome,
        public ?string $implementationNotes,
        public ?string $cancelledAt,
        public ?string $cancelledById,
        public ?string $cancelReason,
        public array $events,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
        public ?string $templateId = null,
        public ?string $templateName = null,
        public ?int $templateVersion = null,
        public bool $preApproved = false,
        public ?string $customerOrganisationId = null,
        public ?string $contractId = null,
        public ?SlaDTO $sla = null,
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
        $assetIds = [];
        foreach (($data['assetIds'] ?? []) as $assetId) {
            if (is_string($assetId) && $assetId !== '' && !in_array($assetId, $assetIds, true)) {
                $assetIds[] = $assetId;
            }
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            reference: (string) ($data['reference'] ?? ''),
            title: (string) ($data['title'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            reason: (string) ($data['reason'] ?? ''),
            type: (string) ($data['type'] ?? 'normal'),
            risk: (string) ($data['risk'] ?? 'medium'),
            impact: (string) ($data['impact'] ?? 'medium'),
            category: (string) ($data['category'] ?? 'other'),
            plannedStart: (string) ($data['plannedStart'] ?? ''),
            plannedEnd: (string) ($data['plannedEnd'] ?? ''),
            assetIds: $assetIds,
            implementationPlan: (string) ($data['implementationPlan'] ?? ''),
            rollbackPlan: (string) ($data['rollbackPlan'] ?? ''),
            testPlan: (string) ($data['testPlan'] ?? ''),
            status: (string) ($data['status'] ?? 'draft'),
            createdById: (string) ($data['createdById'] ?? ''),
            submittedAt: self::nullableString($data, 'submittedAt'),
            submittedById: self::nullableString($data, 'submittedById'),
            decidedAt: self::nullableString($data, 'decidedAt'),
            decidedById: self::nullableString($data, 'decidedById'),
            decisionNote: self::nullableString($data, 'decisionNote'),
            startedAt: self::nullableString($data, 'startedAt'),
            startedById: self::nullableString($data, 'startedById'),
            actualEndAt: self::nullableString($data, 'actualEndAt'),
            outcome: self::nullableString($data, 'outcome'),
            implementationNotes: self::nullableString($data, 'implementationNotes'),
            cancelledAt: self::nullableString($data, 'cancelledAt'),
            cancelledById: self::nullableString($data, 'cancelledById'),
            cancelReason: self::nullableString($data, 'cancelReason'),
            events: $events,
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
            archived: (bool) ($data['archived'] ?? false),
            templateId: self::nullableString($data, 'templateId'),
            templateName: self::nullableString($data, 'templateName'),
            templateVersion: isset($data['templateVersion']) && $data['templateVersion'] !== '' && $data['templateVersion'] !== null ? (int) $data['templateVersion'] : null,
            preApproved: (bool) ($data['preApproved'] ?? false),
            customerOrganisationId: self::nullableString($data, 'customerOrganisationId'),
            contractId: self::nullableString($data, 'contractId'),
            sla: is_array($data['sla'] ?? null) ? SlaDTO::fromArray($data['sla']) : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'reference' => $this->reference,
            'title' => $this->title,
            'description' => $this->description,
            'reason' => $this->reason,
            'type' => $this->type,
            'risk' => $this->risk,
            'impact' => $this->impact,
            'category' => $this->category,
            'plannedStart' => $this->plannedStart,
            'plannedEnd' => $this->plannedEnd,
            'assetIds' => array_values($this->assetIds),
            'implementationPlan' => $this->implementationPlan,
            'rollbackPlan' => $this->rollbackPlan,
            'testPlan' => $this->testPlan,
            'status' => $this->status,
            'createdById' => $this->createdById,
            'submittedAt' => $this->submittedAt,
            'submittedById' => $this->submittedById,
            'decidedAt' => $this->decidedAt,
            'decidedById' => $this->decidedById,
            'decisionNote' => $this->decisionNote,
            'startedAt' => $this->startedAt,
            'startedById' => $this->startedById,
            'actualEndAt' => $this->actualEndAt,
            'outcome' => $this->outcome,
            'implementationNotes' => $this->implementationNotes,
            'cancelledAt' => $this->cancelledAt,
            'cancelledById' => $this->cancelledById,
            'cancelReason' => $this->cancelReason,
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'archived' => $this->archived,
            'templateId' => $this->templateId,
            'templateName' => $this->templateName,
            'templateVersion' => $this->templateVersion,
            'preApproved' => $this->preApproved,
            'customerOrganisationId' => $this->customerOrganisationId,
            'contractId' => $this->contractId,
            'sla' => $this->sla?->toArray(),
        ];
    }

    public function isPendingApproval(): bool
    {
        return $this->status === 'submitted';
    }

    private static function nullableString(array $data, string $key): ?string
    {
        return isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
    }
}
