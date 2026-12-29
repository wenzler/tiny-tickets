<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Pre-contract contact kept isolated inside Sale Sail until it is transferred. */
final class SaleSailContactDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $companyId,
        public string $name,
        public string $email = '',
        public string $phone = '',
        public string $jobTitle = '',
        public string $notes = '',
        public string $source = 'manual',
        public ?string $convertedContactId = null,
        public ?string $convertedAt = null,
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $ownerTeamId = null,
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $sharedWith = is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [];
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $n('companyId'),
            (string) ($data['name'] ?? ''),
            strtolower(trim((string) ($data['email'] ?? ''))),
            (string) ($data['phone'] ?? ''),
            (string) ($data['jobTitle'] ?? ''),
            (string) ($data['notes'] ?? ''),
            (string) ($data['source'] ?? 'manual'),
            $n('convertedContactId'),
            $n('convertedAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $n('ownerTeamId'),
            $sharedWith,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'companyId' => $this->companyId,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'jobTitle' => $this->jobTitle,
            'notes' => $this->notes,
            'source' => $this->source,
            'convertedContactId' => $this->convertedContactId,
            'convertedAt' => $this->convertedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
