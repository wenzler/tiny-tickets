<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A priced offer snapshot linked to a Sale Sail lead and/or opportunity. */
final class SaleSailOfferDTO
{
    public const STATUSES = ['draft', 'pending_approval', 'changes_requested', 'prepared', 'sent', 'accepted', 'declined', 'superseded'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $leadId,
        public ?string $opportunityId,
        public string $title,
        public float $amount,
        public string $currency,
        public string $status,
        public string $notes,
        public string $bodyText,
        public string $createdAt,
        public string $updatedAt,
        public ?string $submittedById = null,
        public ?string $submittedAt = null,
        public ?string $decidedById = null,
        public ?string $decidedAt = null,
        public string $decisionNote = '',
        public string $offerType = 'formal',
        public ?string $sentAt = null,
        public ?string $sentById = null,
        public ?string $sentMailMessageId = null,
        public ?string $sentMailThreadId = null,
        public ?string $ownerTeamId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $status = (string) ($data['status'] ?? 'draft');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $n('leadId'),
            $n('opportunityId'),
            (string) ($data['title'] ?? ''),
            isset($data['amount']) && is_numeric($data['amount']) ? (float) $data['amount'] : 0.0,
            strtoupper(trim((string) ($data['currency'] ?? 'EUR'))) ?: 'EUR',
            in_array($status, self::STATUSES, true) ? $status : 'draft',
            (string) ($data['notes'] ?? ''),
            (string) ($data['bodyText'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $n('submittedById'),
            $n('submittedAt'),
            $n('decidedById'),
            $n('decidedAt'),
            (string) ($data['decisionNote'] ?? ''),
            strtolower(trim((string) ($data['offerType'] ?? 'formal'))) ?: 'formal',
            $n('sentAt'),
            $n('sentById'),
            $n('sentMailMessageId'),
            $n('sentMailThreadId'),
            $n('ownerTeamId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'leadId' => $this->leadId,
            'opportunityId' => $this->opportunityId,
            'title' => $this->title,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'status' => $this->status,
            'notes' => $this->notes,
            'bodyText' => $this->bodyText,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'submittedById' => $this->submittedById,
            'submittedAt' => $this->submittedAt,
            'decidedById' => $this->decidedById,
            'decidedAt' => $this->decidedAt,
            'decisionNote' => $this->decisionNote,
            'offerType' => $this->offerType,
            'sentAt' => $this->sentAt,
            'sentById' => $this->sentById,
            'sentMailMessageId' => $this->sentMailMessageId,
            'sentMailThreadId' => $this->sentMailThreadId,
            'ownerTeamId' => $this->ownerTeamId,
        ];
    }
}
