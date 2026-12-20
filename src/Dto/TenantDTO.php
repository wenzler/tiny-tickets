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
        ];
    }
}
