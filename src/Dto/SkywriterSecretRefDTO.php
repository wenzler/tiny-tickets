<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Metadata-only reference to an external secret value. Tiny Tickets never
 * stores, accepts or returns secret values; resolution happens only in
 * external Skywriter/secret-provider services.
 */
final class SkywriterSecretRefDTO
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $provider = 'openbao',
        public string $purpose = 'site_join',
        public string $scope = 'tenant',
        public string $path = '',
        public string $key = '',
        public string $version = '',
        public string $description = '',
        public ?string $siteId = null,
        public ?string $hostId = null,
        public int $rotationPolicyDays = 0,
        public ?string $expiresAt = null,
        public ?string $lastResolvedAt = null,
        public ?string $lastRotatedAt = null,
        public bool $active = true,
        public array $metadata = [],
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['provider'] ?? 'openbao'), (string) ($data['purpose'] ?? 'site_join'),
            (string) ($data['scope'] ?? 'tenant'), (string) ($data['path'] ?? ''), (string) ($data['key'] ?? ''),
            (string) ($data['version'] ?? ''), (string) ($data['description'] ?? ''),
            $nullable('siteId'), $nullable('hostId'), max(0, (int) ($data['rotationPolicyDays'] ?? 0)),
            $nullable('expiresAt'), $nullable('lastResolvedAt'), $nullable('lastRotatedAt'),
            ($data['active'] ?? true) !== false,
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''), (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name,
            'provider' => $this->provider, 'purpose' => $this->purpose, 'scope' => $this->scope,
            'path' => $this->path, 'key' => $this->key, 'version' => $this->version,
            'description' => $this->description, 'siteId' => $this->siteId, 'hostId' => $this->hostId,
            'rotationPolicyDays' => $this->rotationPolicyDays, 'expiresAt' => $this->expiresAt,
            'lastResolvedAt' => $this->lastResolvedAt, 'lastRotatedAt' => $this->lastRotatedAt,
            'active' => $this->active, 'metadata' => $this->metadata,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
