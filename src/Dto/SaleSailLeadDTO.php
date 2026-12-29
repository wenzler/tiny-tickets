<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Sales lead: an unqualified prospect owned by the Sale Sail app. */
final class SaleSailLeadDTO
{
    public const STATUSES = ['new', 'working', 'qualified', 'converted', 'disqualified'];
    public const RATINGS = ['hot', 'warm', 'cold'];

    /**
     * @param array<string, bool> $checklist
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $companyId,
        public ?string $contactId,
        public string $companyName,
        public string $contactName,
        public string $email,
        public string $phone,
        public string $jobTitle,
        public string $source,
        public string $status,
        public string $rating,
        public ?string $ownerId,
        public float $estimatedValue,
        public string $currency,
        public string $notes,
        public string $nextStep,
        public array $checklist,
        public ?string $convertedOrganisationId = null,
        public ?string $convertedContactId = null,
        public ?string $convertedContractId = null,
        public ?string $convertedOpportunityId = null,
        public ?string $convertedAt = null,
        public ?string $lastContactAt = null,
        public string $createdAt = '',
        public string $updatedAt = '',
        public string $interest = '',
        public ?string $callbackAt = null,
        public string $callReason = '',
        public string $timeline = '',
        public string $budget = '',
        public ?string $nextActionAt = null,
        public string $nextActionType = '',
        public int $callAttempts = 0,
        public string $bestCallTime = '',
        public bool $doNotCall = false,
        public string $currentSolution = '',
        public string $stakeholders = '',
        public ?string $campaignId = null,
        public string $companyNotes = '',
        public string $contactNotes = '',
        public string $callScriptOverride = '',
        public string $employees = '',
        public string $annualTurnover = '',
        public string $profitTrend = '',
        public string $keyPeople = '',
        public string $referrerName = '',
        public string $referrerEmail = '',
        public string $referrerPhone = '',
        public ?string $referredFromLeadId = null,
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
        $status = (string) ($data['status'] ?? 'new');
        $rating = (string) ($data['rating'] ?? 'warm');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $n('companyId'),
            $n('contactId'),
            (string) ($data['companyName'] ?? ''),
            (string) ($data['contactName'] ?? ''),
            strtolower(trim((string) ($data['email'] ?? ''))),
            (string) ($data['phone'] ?? ''),
            (string) ($data['jobTitle'] ?? ''),
            (string) ($data['source'] ?? 'manual'),
            in_array($status, self::STATUSES, true) ? $status : 'new',
            in_array($rating, self::RATINGS, true) ? $rating : 'warm',
            $n('ownerId'),
            isset($data['estimatedValue']) && is_numeric($data['estimatedValue']) ? (float) $data['estimatedValue'] : 0.0,
            strtoupper(trim((string) ($data['currency'] ?? 'EUR'))) ?: 'EUR',
            (string) ($data['notes'] ?? ''),
            (string) ($data['nextStep'] ?? ''),
            $checklist,
            $n('convertedOrganisationId'),
            $n('convertedContactId'),
            $n('convertedContractId'),
            $n('convertedOpportunityId'),
            $n('convertedAt'),
            $n('lastContactAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (string) ($data['interest'] ?? ''),
            $n('callbackAt'),
            (string) ($data['callReason'] ?? ''),
            (string) ($data['timeline'] ?? ''),
            (string) ($data['budget'] ?? ''),
            $n('nextActionAt'),
            (string) ($data['nextActionType'] ?? ''),
            max(0, (int) ($data['callAttempts'] ?? 0)),
            (string) ($data['bestCallTime'] ?? ''),
            !empty($data['doNotCall']),
            (string) ($data['currentSolution'] ?? ''),
            (string) ($data['stakeholders'] ?? ''),
            $n('campaignId'),
            (string) ($data['companyNotes'] ?? ''),
            (string) ($data['contactNotes'] ?? ''),
            (string) ($data['callScriptOverride'] ?? ''),
            (string) ($data['employees'] ?? ''),
            (string) ($data['annualTurnover'] ?? ''),
            (string) ($data['profitTrend'] ?? ''),
            (string) ($data['keyPeople'] ?? ''),
            (string) ($data['referrerName'] ?? ''),
            (string) ($data['referrerEmail'] ?? ''),
            (string) ($data['referrerPhone'] ?? ''),
            $n('referredFromLeadId'),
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
            'companyId' => $this->companyId,
            'contactId' => $this->contactId,
            'companyName' => $this->companyName,
            'contactName' => $this->contactName,
            'email' => $this->email,
            'phone' => $this->phone,
            'jobTitle' => $this->jobTitle,
            'source' => $this->source,
            'status' => $this->status,
            'rating' => $this->rating,
            'ownerId' => $this->ownerId,
            'estimatedValue' => $this->estimatedValue,
            'currency' => $this->currency,
            'notes' => $this->notes,
            'nextStep' => $this->nextStep,
            'checklist' => $this->checklist,
            'convertedOrganisationId' => $this->convertedOrganisationId,
            'convertedContactId' => $this->convertedContactId,
            'convertedContractId' => $this->convertedContractId,
            'convertedOpportunityId' => $this->convertedOpportunityId,
            'convertedAt' => $this->convertedAt,
            'lastContactAt' => $this->lastContactAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'interest' => $this->interest,
            'callbackAt' => $this->callbackAt,
            'callReason' => $this->callReason,
            'timeline' => $this->timeline,
            'budget' => $this->budget,
            'nextActionAt' => $this->nextActionAt,
            'nextActionType' => $this->nextActionType,
            'callAttempts' => $this->callAttempts,
            'bestCallTime' => $this->bestCallTime,
            'doNotCall' => $this->doNotCall,
            'currentSolution' => $this->currentSolution,
            'stakeholders' => $this->stakeholders,
            'campaignId' => $this->campaignId,
            'companyNotes' => $this->companyNotes,
            'contactNotes' => $this->contactNotes,
            'callScriptOverride' => $this->callScriptOverride,
            'employees' => $this->employees,
            'annualTurnover' => $this->annualTurnover,
            'profitTrend' => $this->profitTrend,
            'keyPeople' => $this->keyPeople,
            'referrerName' => $this->referrerName,
            'referrerEmail' => $this->referrerEmail,
            'referrerPhone' => $this->referrerPhone,
            'referredFromLeadId' => $this->referredFromLeadId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
