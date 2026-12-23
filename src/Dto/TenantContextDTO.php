<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Resolved tenant runtime context: identity, branding, domains and storage profile. */
final class TenantContextDTO
{
    /** @param array<string, mixed> $storageProfile */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public string $name,
        public array $domains,
        public string $brandColor,
        public ?string $logoUrl,
        public ?string $loginMessage,
        public string $status,
        public array $storageProfile,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tenantId' => $this->tenantId,
            'slug' => $this->slug,
            'name' => $this->name,
            'domains' => array_values($this->domains),
            'brandColor' => $this->brandColor,
            'logoUrl' => $this->logoUrl,
            'loginMessage' => $this->loginMessage,
            'status' => $this->status,
            'storageProfile' => $this->storageProfile,
        ];
    }
}
