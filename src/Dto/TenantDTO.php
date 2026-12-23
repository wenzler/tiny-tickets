<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class TenantDTO
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public ?string $supportEmail,
        public string $timezone,
        public string $brandColor,
        public string $createdAt,
        public string $updatedAt,
        public bool $strictFourEyes = false,
        /** @var string[] public host/domain bindings for tenant resolution */
        public array $domains = [],
        public ?string $logoUrl = null,
        public ?string $loginMessage = null,
        /** @var array<string, mixed> encrypted tenant storage profile (control plane only) */
        public array $storage = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['slug'] ?? ''),
            isset($data['supportEmail']) && $data['supportEmail'] !== '' ? (string) $data['supportEmail'] : null,
            (string) ($data['timezone'] ?? 'UTC'),
            (string) ($data['brandColor'] ?? '#4f8cff'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['strictFourEyes'] ?? false),
            array_values(array_map('strval', is_array($data['domains'] ?? null) ? $data['domains'] : [])),
            isset($data['logoUrl']) && $data['logoUrl'] !== '' ? (string) $data['logoUrl'] : null,
            isset($data['loginMessage']) && $data['loginMessage'] !== '' ? (string) $data['loginMessage'] : null,
            is_array($data['storage'] ?? null) ? $data['storage'] : [],
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'supportEmail' => $this->supportEmail,
            'timezone' => $this->timezone,
            'brandColor' => $this->brandColor,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'strictFourEyes' => $this->strictFourEyes,
            'domains' => array_values($this->domains),
            'logoUrl' => $this->logoUrl,
            'loginMessage' => $this->loginMessage,
            'storage' => $this->storage,
        ];
    }
}
