<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Pre-contract company kept isolated inside Sale Sail until it is transferred. */
final class SaleSailCompanyDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $website = '',
        public string $industry = '',
        public string $phone = '',
        public string $city = '',
        public string $country = '',
        public string $status = 'prospect',
        public string $source = 'manual',
        public string $description = '',
        public ?string $convertedOrganisationId = null,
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
        $status = (string) ($data['status'] ?? 'prospect');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['website'] ?? ''),
            (string) ($data['industry'] ?? ''),
            (string) ($data['phone'] ?? ''),
            (string) ($data['city'] ?? ''),
            (string) ($data['country'] ?? ''),
            in_array($status, ['prospect', 'active', 'dormant'], true) ? $status : 'prospect',
            (string) ($data['source'] ?? 'manual'),
            (string) ($data['description'] ?? ''),
            $n('convertedOrganisationId'),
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
            'name' => $this->name,
            'website' => $this->website,
            'industry' => $this->industry,
            'phone' => $this->phone,
            'city' => $this->city,
            'country' => $this->country,
            'status' => $this->status,
            'source' => $this->source,
            'description' => $this->description,
            'convertedOrganisationId' => $this->convertedOrganisationId,
            'convertedAt' => $this->convertedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
