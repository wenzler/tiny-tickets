<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A customer contact; optionally linked to a tenant user and/or LDAP entry. */
final class CustomerContactDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $organisationId,
        public ?string $userId,
        public string $name,
        public string $email,
        public ?string $phone,
        public ?string $jobTitle,
        public ?string $location,
        public string $preferredContactMethod,
        public bool $vip,
        public bool $active,
        public string $source,
        public ?string $externalId,
        public string $notes,
        public string $createdAt,
        public string $updatedAt,
        public bool $processingRestricted = false,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['organisationId'] ?? ''),
            $n('userId'),
            (string) ($data['name'] ?? ''),
            strtolower((string) ($data['email'] ?? '')),
            $n('phone'),
            $n('jobTitle'),
            $n('location'),
            in_array(($data['preferredContactMethod'] ?? 'email'), ['email', 'phone', 'portal'], true) ? (string) $data['preferredContactMethod'] : 'email',
            (bool) ($data['vip'] ?? false),
            (bool) ($data['active'] ?? true),
            in_array(($data['source'] ?? 'manual'), ['manual', 'ldap'], true) ? (string) $data['source'] : 'manual',
            $n('externalId'),
            (string) ($data['notes'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['processingRestricted'] ?? false),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'organisationId' => $this->organisationId,
            'userId' => $this->userId,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'jobTitle' => $this->jobTitle,
            'location' => $this->location,
            'preferredContactMethod' => $this->preferredContactMethod,
            'vip' => $this->vip,
            'active' => $this->active,
            'source' => $this->source,
            'externalId' => $this->externalId,
            'notes' => $this->notes,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'processingRestricted' => $this->processingRestricted,
        ];
    }
}
