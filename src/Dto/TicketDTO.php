<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Aggregate root for an incident. One TicketDTO maps to one JSON document in
 * tickets.json, including its comments and timeline events, so that a single
 * repository save is atomic.
 */
final class TicketDTO
{
    /**
     * @param CommentDTO[]       $comments
     * @param TimelineEventDTO[] $events
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $number,
        public string $type,
        public string $title,
        public string $description,
        public string $status,
        public string $priority,
        public string $impact,
        public string $urgency,
        public bool $majorIncident,
        public string $category,
        public ?string $subcategory,
        public string $channel,
        /** The signed-in user who logged the incident (agent reporting on behalf, or the requester). */
        public ?string $reportedById,
        /** Linked configuration item ids (services, software or servers from the CMDB). @var string[] */
        public array $assetIds,
        public RequesterDTO $requester,
        public ?string $groupId,
        public ?string $assigneeId,
        public ?string $resolutionCode,
        public ?string $resolutionNotes,
        public SlaDTO $sla,
        public array $comments,
        public array $events,
        public int $version,
        public string $createdAt,
        public string $updatedAt,
        public ?string $resolvedAt,
        public ?string $closedAt,
        public bool $archived = false,
        public ?string $customerOrganisationId = null,
        public ?string $customerContactId = null,
        public ?string $siteId = null,
        public ?string $contractId = null,
        public ?string $projectId = null,
        public ?string $workItemId = null,
        public ?string $majorIncidentDeclaredAt = null,
        public ?string $majorIncidentDeclaredById = null,
        public ?string $incidentCommanderId = null,
        public ?string $commsLeadId = null,
        public ?string $scribeId = null,
        public string $stakeholderSummary = '',
        public ?string $nextUpdateDueAt = null,
        public ?string $majorStatus = null,
        public ?string $duplicateOfTicketId = null,
        public bool $legalHold = false,
        /** @var string[] Linked published KCS knowledge article ids. */
        public array $knowledgeArticleIds = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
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
        $assetIds = [];
        foreach (($data['assetIds'] ?? []) as $assetId) {
            if (is_string($assetId) && $assetId !== '' && !in_array($assetId, $assetIds, true)) {
                $assetIds[] = $assetId;
            }
        }
        $knowledgeArticleIds = [];
        foreach (($data['knowledgeArticleIds'] ?? []) as $articleId) {
            if (is_string($articleId) && $articleId !== '' && !in_array($articleId, $knowledgeArticleIds, true)) {
                $knowledgeArticleIds[] = $articleId;
            }
        }

        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['number'] ?? ''),
            (string) ($data['type'] ?? 'incident'),
            (string) ($data['title'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['status'] ?? 'new'),
            (string) ($data['priority'] ?? 'medium'),
            (string) ($data['impact'] ?? 'medium'),
            (string) ($data['urgency'] ?? 'medium'),
            (bool) ($data['majorIncident'] ?? false),
            (string) ($data['category'] ?? 'other'),
            isset($data['subcategory']) && $data['subcategory'] !== '' ? (string) $data['subcategory'] : null,
            (string) ($data['channel'] ?? 'portal'),
            isset($data['reportedById']) && $data['reportedById'] !== '' ? (string) $data['reportedById'] : null,
            $assetIds,
            is_array($data['requester'] ?? null) ? RequesterDTO::fromArray($data['requester']) : new RequesterDTO(),
            isset($data['groupId']) && $data['groupId'] !== '' ? (string) $data['groupId'] : null,
            isset($data['assigneeId']) && $data['assigneeId'] !== '' ? (string) $data['assigneeId'] : null,
            isset($data['resolutionCode']) && $data['resolutionCode'] !== '' ? (string) $data['resolutionCode'] : null,
            isset($data['resolutionNotes']) && $data['resolutionNotes'] !== '' ? (string) $data['resolutionNotes'] : null,
            is_array($data['sla'] ?? null) ? SlaDTO::fromArray($data['sla']) : new SlaDTO(),
            $comments,
            $events,
            (int) ($data['version'] ?? 1),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['resolvedAt']) && $data['resolvedAt'] !== '' ? (string) $data['resolvedAt'] : null,
            isset($data['closedAt']) && $data['closedAt'] !== '' ? (string) $data['closedAt'] : null,
            (bool) ($data['archived'] ?? false),
            isset($data['customerOrganisationId']) && $data['customerOrganisationId'] !== '' ? (string) $data['customerOrganisationId'] : null,
            isset($data['customerContactId']) && $data['customerContactId'] !== '' ? (string) $data['customerContactId'] : null,
            isset($data['siteId']) && $data['siteId'] !== '' ? (string) $data['siteId'] : null,
            isset($data['contractId']) && $data['contractId'] !== '' ? (string) $data['contractId'] : null,
            isset($data['projectId']) && $data['projectId'] !== '' ? (string) $data['projectId'] : null,
            isset($data['workItemId']) && $data['workItemId'] !== '' ? (string) $data['workItemId'] : null,
            isset($data['majorIncidentDeclaredAt']) && $data['majorIncidentDeclaredAt'] !== '' ? (string) $data['majorIncidentDeclaredAt'] : null,
            isset($data['majorIncidentDeclaredById']) && $data['majorIncidentDeclaredById'] !== '' ? (string) $data['majorIncidentDeclaredById'] : null,
            isset($data['incidentCommanderId']) && $data['incidentCommanderId'] !== '' ? (string) $data['incidentCommanderId'] : null,
            isset($data['commsLeadId']) && $data['commsLeadId'] !== '' ? (string) $data['commsLeadId'] : null,
            isset($data['scribeId']) && $data['scribeId'] !== '' ? (string) $data['scribeId'] : null,
            (string) ($data['stakeholderSummary'] ?? ''),
            isset($data['nextUpdateDueAt']) && $data['nextUpdateDueAt'] !== '' ? (string) $data['nextUpdateDueAt'] : null,
            isset($data['majorStatus']) && $data['majorStatus'] !== '' ? (string) $data['majorStatus'] : null,
            isset($data['duplicateOfTicketId']) && $data['duplicateOfTicketId'] !== '' ? (string) $data['duplicateOfTicketId'] : null,
            (bool) ($data['legalHold'] ?? false),
            $knowledgeArticleIds,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'number' => $this->number,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'priority' => $this->priority,
            'impact' => $this->impact,
            'urgency' => $this->urgency,
            'majorIncident' => $this->majorIncident,
            'category' => $this->category,
            'subcategory' => $this->subcategory,
            'channel' => $this->channel,
            'reportedById' => $this->reportedById,
            'assetIds' => array_values($this->assetIds),
            'requester' => $this->requester->toArray(),
            'groupId' => $this->groupId,
            'assigneeId' => $this->assigneeId,
            'resolutionCode' => $this->resolutionCode,
            'resolutionNotes' => $this->resolutionNotes,
            'sla' => $this->sla->toArray(),
            'comments' => array_map(static fn (CommentDTO $c): array => $c->toArray(), $this->comments),
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'version' => $this->version,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'resolvedAt' => $this->resolvedAt,
            'closedAt' => $this->closedAt,
            'archived' => $this->archived,
            'customerOrganisationId' => $this->customerOrganisationId,
            'customerContactId' => $this->customerContactId,
            'siteId' => $this->siteId,
            'contractId' => $this->contractId,
            'projectId' => $this->projectId,
            'workItemId' => $this->workItemId,
            'majorIncidentDeclaredAt' => $this->majorIncidentDeclaredAt,
            'majorIncidentDeclaredById' => $this->majorIncidentDeclaredById,
            'incidentCommanderId' => $this->incidentCommanderId,
            'commsLeadId' => $this->commsLeadId,
            'scribeId' => $this->scribeId,
            'stakeholderSummary' => $this->stakeholderSummary,
            'nextUpdateDueAt' => $this->nextUpdateDueAt,
            'majorStatus' => $this->majorStatus,
            'duplicateOfTicketId' => $this->duplicateOfTicketId,
            'legalHold' => $this->legalHold,
            'knowledgeArticleIds' => array_values($this->knowledgeArticleIds),
        ];
    }

    /** A deep copy via array hydration, useful for before/after comparison. */
    public function copy(): self
    {
        return self::fromArray($this->toArray());
    }

    public function isClosedOrCancelled(): bool
    {
        return in_array($this->status, ['closed', 'cancelled'], true);
    }

    public function isReopenable(): bool
    {
        return in_array($this->status, ['resolved', 'closed'], true);
    }
}
