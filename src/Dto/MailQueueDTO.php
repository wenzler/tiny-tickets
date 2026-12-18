<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A tenant mail account: one account is associated 1:1 with one mailbox email
 * address (the From/sender identity and mailbox key used by delivery agents).
 * Legacy class/table name "MailQueue" is retained for compatibility; UI/docs
 * call this a mail account, while the outbox is the actual delivery queue.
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
        public bool $isDefault = false,
        public bool $outboundEnabled = true,
        public bool $inboundEnabled = false,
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
            (bool) ($data['isDefault'] ?? false),
            array_key_exists('outboundEnabled', $data) ? (bool) $data['outboundEnabled'] : true,
            (bool) ($data['inboundEnabled'] ?? false),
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
            'isDefault' => $this->isDefault,
            'outboundEnabled' => $this->outboundEnabled,
            'inboundEnabled' => $this->inboundEnabled,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
