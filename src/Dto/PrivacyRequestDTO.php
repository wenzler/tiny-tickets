<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A tenant-scoped GDPR/privacy data-subject request with its lifecycle,
 * verification metadata, audit events, generated export artifact metadata and
 * erasure preview. Requester-facing responses use a filtered projection.
 */
final class PrivacyRequestDTO
{
    /**
     * @param string[] $incidentReferences
     * @param array<int, array<string, mixed>> $events
     * @param array<string, mixed> $erasurePreview
     * @param array<string, mixed>|null $export
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $reference,
        public string $type,
        public string $requesterName,
        public string $requesterEmail,
        public array $incidentReferences = [],
        public string $details = '',
        public string $preferredContact = 'email',
        public string $language = 'en',
        public string $status = 'submitted',
        public string $submittedAt = '',
        public string $receivedAt = '',
        public ?string $verifiedAt = null,
        public ?string $verificationMethod = null,
        public ?string $verifiedBy = null,
        public string $dueAt = '',
        public ?string $extendedAt = null,
        public ?string $extensionReason = null,
        public ?string $clockStoppedAt = null,
        public ?string $clockStopReason = null,
        public ?string $handlerId = null,
        public ?string $outcomeMessage = null,
        public ?string $completedAt = null,
        public ?string $rejectedAt = null,
        public ?string $withdrawnAt = null,
        public array $events = [],
        public array $erasurePreview = [],
        public ?string $erasurePreviewAt = null,
        public ?array $export = null,
        public ?string $restrictionAppliedAt = null,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $refs = [];
        foreach ((array) ($data['incidentReferences'] ?? []) as $ref) {
            if (is_string($ref)) {
                $ref = trim($ref);
                if ($ref !== '' && !in_array($ref, $refs, true)) {
                    $refs[] = $ref;
                }
            }
        }
        $events = [];
        foreach ((array) ($data['events'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = $event;
            }
        }
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['reference'] ?? ''),
            (string) ($data['type'] ?? 'other'),
            (string) ($data['requesterName'] ?? ''),
            strtolower((string) ($data['requesterEmail'] ?? '')),
            $refs,
            (string) ($data['details'] ?? ''),
            (string) ($data['preferredContact'] ?? 'email'),
            (string) ($data['language'] ?? 'en'),
            (string) ($data['status'] ?? 'submitted'),
            (string) ($data['submittedAt'] ?? ''),
            (string) ($data['receivedAt'] ?? ''),
            $nullable('verifiedAt'),
            $nullable('verificationMethod'),
            $nullable('verifiedBy'),
            (string) ($data['dueAt'] ?? ''),
            $nullable('extendedAt'),
            $nullable('extensionReason'),
            $nullable('clockStoppedAt'),
            $nullable('clockStopReason'),
            $nullable('handlerId'),
            $nullable('outcomeMessage'),
            $nullable('completedAt'),
            $nullable('rejectedAt'),
            $nullable('withdrawnAt'),
            $events,
            is_array($data['erasurePreview'] ?? null) ? $data['erasurePreview'] : [],
            $nullable('erasurePreviewAt'),
            is_array($data['export'] ?? null) ? $data['export'] : null,
            $nullable('restrictionAppliedAt'),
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
            'reference' => $this->reference,
            'type' => $this->type,
            'requesterName' => $this->requesterName,
            'requesterEmail' => $this->requesterEmail,
            'incidentReferences' => array_values($this->incidentReferences),
            'details' => $this->details,
            'preferredContact' => $this->preferredContact,
            'language' => $this->language,
            'status' => $this->status,
            'submittedAt' => $this->submittedAt,
            'receivedAt' => $this->receivedAt,
            'verifiedAt' => $this->verifiedAt,
            'verificationMethod' => $this->verificationMethod,
            'verifiedBy' => $this->verifiedBy,
            'dueAt' => $this->dueAt,
            'extendedAt' => $this->extendedAt,
            'extensionReason' => $this->extensionReason,
            'clockStoppedAt' => $this->clockStoppedAt,
            'clockStopReason' => $this->clockStopReason,
            'handlerId' => $this->handlerId,
            'outcomeMessage' => $this->outcomeMessage,
            'completedAt' => $this->completedAt,
            'rejectedAt' => $this->rejectedAt,
            'withdrawnAt' => $this->withdrawnAt,
            'events' => array_values($this->events),
            'erasurePreview' => $this->erasurePreview,
            'erasurePreviewAt' => $this->erasurePreviewAt,
            'export' => $this->export,
            'restrictionAppliedAt' => $this->restrictionAppliedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
