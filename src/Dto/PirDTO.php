<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Post-incident review (PIR) / lessons-learned record. */
final class PirDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $ticketId,
        public string $ticketNumber,
        public string $title,
        public string $status,
        public string $summary,
        public string $timelineNotes,
        public string $rootCause,
        public string $whatWentWell,
        public string $whatWentPoorly,
        public string $lessonsLearned,
        public ?string $facilitatorId,
        public ?string $publishedAt,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
        public ?string $releaseId = null,
        public ?string $changeId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            isset($data['ticketId']) && $data['ticketId'] !== '' ? (string) $data['ticketId'] : null,
            (string) ($data['ticketNumber'] ?? ''),
            (string) ($data['title'] ?? ''),
            (string) ($data['status'] ?? 'draft'),
            (string) ($data['summary'] ?? ''),
            (string) ($data['timelineNotes'] ?? ''),
            (string) ($data['rootCause'] ?? ''),
            (string) ($data['whatWentWell'] ?? ''),
            (string) ($data['whatWentPoorly'] ?? ''),
            (string) ($data['lessonsLearned'] ?? ''),
            isset($data['facilitatorId']) && $data['facilitatorId'] !== '' ? (string) $data['facilitatorId'] : null,
            isset($data['publishedAt']) && $data['publishedAt'] !== '' ? (string) $data['publishedAt'] : null,
            (string) ($data['createdById'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['releaseId']) && $data['releaseId'] !== '' ? (string) $data['releaseId'] : null,
            isset($data['changeId']) && $data['changeId'] !== '' ? (string) $data['changeId'] : null,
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
            'title' => $this->title,
            'status' => $this->status,
            'summary' => $this->summary,
            'timelineNotes' => $this->timelineNotes,
            'rootCause' => $this->rootCause,
            'whatWentWell' => $this->whatWentWell,
            'whatWentPoorly' => $this->whatWentPoorly,
            'lessonsLearned' => $this->lessonsLearned,
            'facilitatorId' => $this->facilitatorId,
            'publishedAt' => $this->publishedAt,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'releaseId' => $this->releaseId,
            'changeId' => $this->changeId,
        ];
    }
}
