<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A tenant mail queue: one queue is associated 1:1 with one mailbox email
 * address. Agents match their locally configured mailbox credentials to these
 * queue addresses; extensions (aliases, routing) live in the agent.
 */
final class MailQueueDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $email,
        public bool $enabled,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            strtolower((string) ($data['email'] ?? '')),
            (bool) ($data['enabled'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'email' => $this->email,
            'enabled' => $this->enabled,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
