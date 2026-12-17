<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A client/customer organisation served by a tenant. */
final class CustomerOrganisationDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $code,
        public string $status,
        public ?string $accountManagerId,
        public string $description,
        public ?string $directoryId,
        public ?string $directoryScope,
        public string $source,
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
            (string) ($data['code'] ?? ''),
            (string) ($data['status'] ?? 'active'),
            isset($data['accountManagerId']) && $data['accountManagerId'] !== '' ? (string) $data['accountManagerId'] : null,
            (string) ($data['description'] ?? ''),
            isset($data['directoryId']) && $data['directoryId'] !== '' ? (string) $data['directoryId'] : null,
            isset($data['directoryScope']) && $data['directoryScope'] !== '' ? (string) $data['directoryScope'] : null,
            in_array(($data['source'] ?? 'manual'), ['manual', 'ldap'], true) ? (string) $data['source'] : 'manual',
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
            'code' => $this->code,
            'status' => $this->status,
            'accountManagerId' => $this->accountManagerId,
            'description' => $this->description,
            'directoryId' => $this->directoryId,
            'directoryScope' => $this->directoryScope,
            'source' => $this->source,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
