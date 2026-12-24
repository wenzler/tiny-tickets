<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A support group inside one tenant. `routingCursor` persists the round-robin
 * position between routing decisions.
 */
final class GroupDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $code,
        public string $description,
        public ?string $email,
        public string $routingStrategy,
        public int $routingCursor,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
        public ?string $externalId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['code'] ?? ''),
            (string) ($data['description'] ?? ''),
            isset($data['email']) && $data['email'] !== '' ? (string) $data['email'] : null,
            (string) ($data['routingStrategy'] ?? 'round_robin'),
            (int) ($data['routingCursor'] ?? 0),
            (bool) ($data['active'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['externalId']) && $data['externalId'] !== '' ? (string) $data['externalId'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'email' => $this->email,
            'routingStrategy' => $this->routingStrategy,
            'routingCursor' => $this->routingCursor,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'externalId' => $this->externalId,
        ];
    }
}
