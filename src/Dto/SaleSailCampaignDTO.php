<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A sales campaign: the product/portfolio context and call-script brief for a group of leads. */
final class SaleSailCampaignDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $product = '',
        public string $context = '',
        public string $keyMessages = '',
        public string $objectionHandling = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            trim((string) ($data['name'] ?? '')),
            trim((string) ($data['product'] ?? '')),
            trim((string) ($data['context'] ?? '')),
            trim((string) ($data['keyMessages'] ?? '')),
            trim((string) ($data['objectionHandling'] ?? '')),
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
            'name' => $this->name,
            'product' => $this->product,
            'context' => $this->context,
            'keyMessages' => $this->keyMessages,
            'objectionHandling' => $this->objectionHandling,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
