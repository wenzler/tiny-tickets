<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A tenant- and user-scoped in-app notification entry. */
final class UserNotificationDTO
{
    /** @param array<string, mixed> $params */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $userId,
        public string $appId,
        public string $type,
        public string $entityType,
        public string $entityId,
        public string $reference,
        public array $params,
        public string $actionHref,
        public ?string $actorId,
        public ?string $actorName,
        public string $createdAt,
        public ?string $readAt = null,
        public ?string $dedupeKey = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['userId'] ?? ''),
            (string) ($data['appId'] ?? 'tiny_tickets'),
            (string) ($data['type'] ?? ''),
            (string) ($data['entityType'] ?? ''),
            (string) ($data['entityId'] ?? ''),
            (string) ($data['reference'] ?? ''),
            is_array($data['params'] ?? null) ? $data['params'] : [],
            (string) ($data['actionHref'] ?? ''),
            $nullable('actorId'),
            $nullable('actorName'),
            (string) ($data['createdAt'] ?? ''),
            $nullable('readAt'),
            $nullable('dedupeKey'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'userId' => $this->userId,
            'appId' => $this->appId,
            'type' => $this->type,
            'entityType' => $this->entityType,
            'entityId' => $this->entityId,
            'reference' => $this->reference,
            'params' => $this->params,
            'actionHref' => $this->actionHref,
            'actorId' => $this->actorId,
            'actorName' => $this->actorName,
            'createdAt' => $this->createdAt,
            'readAt' => $this->readAt,
            'dedupeKey' => $this->dedupeKey,
        ];
    }
}
