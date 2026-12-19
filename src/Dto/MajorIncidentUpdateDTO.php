<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** Structured status update posted on a major incident command record. */
final class MajorIncidentUpdateDTO
{
    public const VISIBILITIES = ['public', 'stakeholder', 'internal'];
    public const CHANNELS = ['portal', 'email', 'phone', 'status_page', 'other'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ticketId,
        public string $title,
        public string $body,
        public string $visibility,
        public string $channel,
        public ?string $nextUpdateDueAt,
        public string $authorId,
        public string $authorName,
        public string $createdAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $next = $data['nextUpdateDueAt'] ?? null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['ticketId'] ?? ''),
            (string) ($data['title'] ?? ''),
            (string) ($data['body'] ?? ''),
            in_array(($data['visibility'] ?? 'public'), self::VISIBILITIES, true) ? (string) $data['visibility'] : 'public',
            in_array(($data['channel'] ?? 'portal'), self::CHANNELS, true) ? (string) $data['channel'] : 'portal',
            is_string($next) && $next !== '' ? $next : null,
            (string) ($data['authorId'] ?? ''),
            (string) ($data['authorName'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'ticketId' => $this->ticketId,
            'title' => $this->title,
            'body' => $this->body,
            'visibility' => $this->visibility,
            'channel' => $this->channel,
            'nextUpdateDueAt' => $this->nextUpdateDueAt,
            'authorId' => $this->authorId,
            'authorName' => $this->authorName,
            'createdAt' => $this->createdAt,
        ];
    }
}
