<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A public reply or an internal note on an incident. Internal notes are never
 * returned to requesters and are never included in email notifications. A
 * staff public reply is only emailed to the customer when `viaEmail` is true.
 */
final class CommentDTO
{
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_INTERNAL = 'internal';

    public function __construct(
        public string $id,
        public string $authorId,
        public string $authorName,
        public string $authorRole,
        public string $body,
        public string $visibility,
        public string $createdAt,
        public bool $viaEmail = false,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['authorId'] ?? ''),
            (string) ($data['authorName'] ?? ''),
            (string) ($data['authorRole'] ?? 'requester'),
            (string) ($data['body'] ?? ''),
            (string) ($data['visibility'] ?? self::VISIBILITY_PUBLIC),
            (string) ($data['createdAt'] ?? ''),
            (bool) ($data['viaEmail'] ?? false),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'authorId' => $this->authorId,
            'authorName' => $this->authorName,
            'authorRole' => $this->authorRole,
            'body' => $this->body,
            'visibility' => $this->visibility,
            'createdAt' => $this->createdAt,
            'viaEmail' => $this->viaEmail,
        ];
    }

    public function isInternal(): bool
    {
        return $this->visibility === self::VISIBILITY_INTERNAL;
    }
}
