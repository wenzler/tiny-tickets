<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Conversation thread for Sale Sail CRM mail, linked to CRM records. */
final class SaleSailMailThreadDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $subject,
        public ?string $leadId = null,
        public ?string $opportunityId = null,
        public ?string $companyId = null,
        public ?string $contactId = null,
        public ?string $ownerId = null,
        public ?string $lastMessageAt = null,
        public int $messageCount = 0,
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $ownerTeamId = null,
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $sharedWith = is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [];
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['subject'] ?? ''),
            $n('leadId'),
            $n('opportunityId'),
            $n('companyId'),
            $n('contactId'),
            $n('ownerId'),
            $n('lastMessageAt'),
            max(0, (int) ($data['messageCount'] ?? 0)),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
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
            'subject' => $this->subject,
            'leadId' => $this->leadId,
            'opportunityId' => $this->opportunityId,
            'companyId' => $this->companyId,
            'contactId' => $this->contactId,
            'ownerId' => $this->ownerId,
            'lastMessageAt' => $this->lastMessageAt,
            'messageCount' => $this->messageCount,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
