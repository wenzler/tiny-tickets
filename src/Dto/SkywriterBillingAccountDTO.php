<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped billing account metadata; never stores payment credentials. */
final class SkywriterBillingAccountDTO
{
    public const STATUSES = ['active', 'suspended', 'archived'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public ?string $customerOrganisationId = null,
        public ?string $contractId = null,
        public ?string $projectId = null,
        public string $costCenter = '',
        public string $billingContactRef = '',
        public string $currency = '',
        public string $statementCadence = 'monthly',
        public string $status = 'active',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'active');
        if (!in_array($status, self::STATUSES, true)) $status = 'active';
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            $nullable('customerOrganisationId'),
            $nullable('contractId'),
            $nullable('projectId'),
            (string) ($data['costCenter'] ?? ''),
            (string) ($data['billingContactRef'] ?? ''),
            strtoupper((string) ($data['currency'] ?? '')),
            (string) ($data['statementCadence'] ?? 'monthly'),
            $status,
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'customerOrganisationId' => $this->customerOrganisationId, 'contractId' => $this->contractId,
            'projectId' => $this->projectId, 'costCenter' => $this->costCenter,
            'billingContactRef' => $this->billingContactRef, 'currency' => $this->currency,
            'statementCadence' => $this->statementCadence, 'status' => $this->status,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
