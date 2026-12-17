<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Post-closure satisfaction feedback for one incident. */
final class FeedbackDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ticketId,
        public string $ticketNumber,
        public string $ticketTitle,
        public string $status,
        public ?int $score,
        public ?bool $resolved,
        public ?string $comment,
        public bool $consentContact,
        public string $expiresAt,
        public ?string $submittedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['ticketId'] ?? ''),
            (string) ($data['ticketNumber'] ?? ''),
            (string) ($data['ticketTitle'] ?? ''),
            (string) ($data['status'] ?? 'pending'),
            isset($data['score']) && $data['score'] !== null && $data['score'] !== '' ? (int) $data['score'] : null,
            array_key_exists('resolved', $data) && $data['resolved'] !== null ? (bool) $data['resolved'] : null,
            isset($data['comment']) && $data['comment'] !== '' ? (string) $data['comment'] : null,
            (bool) ($data['consentContact'] ?? false),
            (string) ($data['expiresAt'] ?? ''),
            isset($data['submittedAt']) && $data['submittedAt'] !== '' ? (string) $data['submittedAt'] : null,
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
            'ticketId' => $this->ticketId,
            'ticketNumber' => $this->ticketNumber,
            'ticketTitle' => $this->ticketTitle,
            'status' => $this->status,
            'score' => $this->score,
            'resolved' => $this->resolved,
            'comment' => $this->comment,
            'consentContact' => $this->consentContact,
            'expiresAt' => $this->expiresAt,
            'submittedAt' => $this->submittedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
