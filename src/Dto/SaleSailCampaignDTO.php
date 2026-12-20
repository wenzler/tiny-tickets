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
        public string $callScript = '',
        public array $materials = [],
        public string $infoPackageSubject = '',
        public string $infoPackageBody = '',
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
            trim((string) ($data['callScript'] ?? '')),
            is_array($data['materials'] ?? null) ? $data['materials'] : [],
            trim((string) ($data['infoPackageSubject'] ?? '')),
            trim((string) ($data['infoPackageBody'] ?? '')),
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
            'callScript' => $this->callScript,
            'materials' => $this->materials,
            'infoPackageSubject' => $this->infoPackageSubject,
            'infoPackageBody' => $this->infoPackageBody,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
