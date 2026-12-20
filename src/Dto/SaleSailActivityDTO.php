<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A call, email, info email, offer, follow-up, meeting, note or task logged against a lead or opportunity. */
final class SaleSailActivityDTO
{
    public const TYPES = ['call', 'email', 'info_email', 'info_package', 'offering', 'follow_up', 'recap', 'transfer', 'meeting', 'note', 'task'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $leadId,
        public ?string $opportunityId,
        public string $type,
        public string $subject,
        public string $body,
        public string $direction,
        public ?string $dueAt,
        public ?string $completedAt,
        public ?string $ownerId,
        public string $source,
        public ?string $externalId,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $type = (string) ($data['type'] ?? 'note');
        $direction = (string) ($data['direction'] ?? '');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $n('leadId'),
            $n('opportunityId'),
            in_array($type, self::TYPES, true) ? $type : 'note',
            (string) ($data['subject'] ?? ''),
            (string) ($data['body'] ?? ''),
            in_array($direction, ['inbound', 'outbound'], true) ? $direction : '',
            $n('dueAt'),
            $n('completedAt'),
            $n('ownerId'),
            (string) ($data['source'] ?? 'manual'),
            $n('externalId'),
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
            'leadId' => $this->leadId,
            'opportunityId' => $this->opportunityId,
            'type' => $this->type,
            'subject' => $this->subject,
            'body' => $this->body,
            'direction' => $this->direction,
            'dueAt' => $this->dueAt,
            'completedAt' => $this->completedAt,
            'ownerId' => $this->ownerId,
            'source' => $this->source,
            'externalId' => $this->externalId,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
