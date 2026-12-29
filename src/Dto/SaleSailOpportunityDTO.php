<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A sale opportunity with its own stage-driven pipeline and checklist. */
final class SaleSailOpportunityDTO
{
    public const STAGES = ['prospecting', 'qualification', 'proposal', 'negotiation', 'won', 'lost'];
    public const CLOSED_STAGES = ['won', 'lost'];

    /** @param array<string, bool> $checklist */
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $leadId,
        public string $name,
        public string $companyName,
        public string $contactName,
        public string $email,
        public string $stage,
        public float $amount,
        public string $currency,
        public int $probability,
        public ?string $expectedCloseDate,
        public ?string $ownerId,
        public string $nextStep,
        public string $notes,
        public string $lostReason,
        public array $checklist,
        public ?string $closedAt = null,
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $convertedOrganisationId = null,
        public ?string $convertedContactId = null,
        public ?string $convertedContractId = null,
        public ?string $convertedAt = null,
        public string $winReason = '',
        public ?string $ownerTeamId = null,
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $sharedWith = is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [];
        $checklist = [];
        if (is_array($data['checklist'] ?? null)) {
            foreach ($data['checklist'] as $key => $value) {
                if (is_string($key) && $key !== '') {
                    $checklist[$key] = (bool) $value;
                }
            }
        }
        $stage = (string) ($data['stage'] ?? 'prospecting');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $n('leadId'),
            (string) ($data['name'] ?? ''),
            (string) ($data['companyName'] ?? ''),
            (string) ($data['contactName'] ?? ''),
            strtolower(trim((string) ($data['email'] ?? ''))),
            in_array($stage, self::STAGES, true) ? $stage : 'prospecting',
            isset($data['amount']) && is_numeric($data['amount']) ? (float) $data['amount'] : 0.0,
            strtoupper(trim((string) ($data['currency'] ?? 'EUR'))) ?: 'EUR',
            max(0, min(100, (int) ($data['probability'] ?? 10))),
            $n('expectedCloseDate'),
            $n('ownerId'),
            (string) ($data['nextStep'] ?? ''),
            (string) ($data['notes'] ?? ''),
            (string) ($data['lostReason'] ?? ''),
            $checklist,
            $n('closedAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $n('convertedOrganisationId'),
            $n('convertedContactId'),
            $n('convertedContractId'),
            $n('convertedAt'),
            (string) ($data['winReason'] ?? ''),
            $n('ownerTeamId'),
            $sharedWith,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'leadId' => $this->leadId,
            'name' => $this->name,
            'companyName' => $this->companyName,
            'contactName' => $this->contactName,
            'email' => $this->email,
            'stage' => $this->stage,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'probability' => $this->probability,
            'expectedCloseDate' => $this->expectedCloseDate,
            'ownerId' => $this->ownerId,
            'nextStep' => $this->nextStep,
            'notes' => $this->notes,
            'lostReason' => $this->lostReason,
            'checklist' => $this->checklist,
            'closedAt' => $this->closedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'convertedOrganisationId' => $this->convertedOrganisationId,
            'convertedContactId' => $this->convertedContactId,
            'convertedContractId' => $this->convertedContractId,
            'convertedAt' => $this->convertedAt,
            'winReason' => $this->winReason,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
