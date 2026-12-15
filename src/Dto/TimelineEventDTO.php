<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * An immutable audit event in an incident's timeline. `visibility` controls
 * whether a requester can see the event: public events are shown to everyone
 * with access, internal events only to agents and administrators.
 */
final class TimelineEventDTO
{
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_INTERNAL = 'internal';

    public function __construct(
        public string $id,
        public string $type,
        public string $at,
        public ?string $actorId,
        public ?string $actorName,
        public string $visibility,
        public string $message,
        public array $meta = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['type'] ?? 'event'),
            (string) ($data['at'] ?? ''),
            isset($data['actorId']) ? (string) $data['actorId'] : null,
            isset($data['actorName']) ? (string) $data['actorName'] : null,
            (string) ($data['visibility'] ?? self::VISIBILITY_INTERNAL),
            (string) ($data['message'] ?? ''),
            is_array($data['meta'] ?? null) ? $data['meta'] : [],
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'at' => $this->at,
            'actorId' => $this->actorId,
            'actorName' => $this->actorName,
            'visibility' => $this->visibility,
            'message' => $this->message,
            'meta' => $this->meta,
        ];
    }
}
