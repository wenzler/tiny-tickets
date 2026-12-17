<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A customer site/location belonging to an organisation. */
final class CustomerSiteDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $organisationId,
        public string $name,
        public ?string $country,
        public ?string $location,
        public ?string $address,
        public ?string $timezone,
        public ?string $serviceHours,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['organisationId'] ?? ''),
            (string) ($data['name'] ?? ''),
            $n('country'),
            $n('location'),
            $n('address'),
            $n('timezone'),
            $n('serviceHours'),
            (bool) ($data['active'] ?? true),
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
            'organisationId' => $this->organisationId,
            'name' => $this->name,
            'country' => $this->country,
            'location' => $this->location,
            'address' => $this->address,
            'timezone' => $this->timezone,
            'serviceHours' => $this->serviceHours,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
