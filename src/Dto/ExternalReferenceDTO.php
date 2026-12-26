<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Generic cross-installation reference from a local object to an opaque remote
 * object. Remote identifiers are never validated against local repositories.
 */
final class ExternalReferenceDTO
{
    /** @param array<string,mixed> $projection */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ownerType,
        public string $ownerId,
        public string $installId,
        public string $remoteTenant,
        public ?string $remoteTenantId,
        public string $objectType,
        public string $objectId,
        public ?string $url,
        public ?string $label,
        public array $projection,
        public ?string $peerId,
        public string $source,
        public ?string $linkedById,
        public ?string $linkedByName,
        public ?string $idempotencyKey,
        public string $createdAt,
        public string $updatedAt,
        public ?string $lastVerifiedAt,
        public ?string $lastRefreshAt,
        public ?string $lastRefreshError,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            ownerType: (string) ($data['ownerType'] ?? ''),
            ownerId: (string) ($data['ownerId'] ?? ''),
            installId: (string) ($data['installId'] ?? ''),
            remoteTenant: (string) ($data['remoteTenant'] ?? ''),
            remoteTenantId: isset($data['remoteTenantId']) && $data['remoteTenantId'] !== '' ? (string) $data['remoteTenantId'] : null,
            objectType: (string) ($data['objectType'] ?? ''),
            objectId: (string) ($data['objectId'] ?? ''),
            url: isset($data['url']) && $data['url'] !== '' ? (string) $data['url'] : null,
            label: isset($data['label']) && $data['label'] !== '' ? (string) $data['label'] : null,
            projection: is_array($data['projection'] ?? null) ? $data['projection'] : [],
            peerId: isset($data['peerId']) && $data['peerId'] !== '' ? (string) $data['peerId'] : null,
            source: (string) ($data['source'] ?? 'local'),
            linkedById: isset($data['linkedById']) && $data['linkedById'] !== '' ? (string) $data['linkedById'] : null,
            linkedByName: isset($data['linkedByName']) && $data['linkedByName'] !== '' ? (string) $data['linkedByName'] : null,
            idempotencyKey: isset($data['idempotencyKey']) && $data['idempotencyKey'] !== '' ? (string) $data['idempotencyKey'] : null,
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
            lastVerifiedAt: isset($data['lastVerifiedAt']) && $data['lastVerifiedAt'] !== '' ? (string) $data['lastVerifiedAt'] : null,
            lastRefreshAt: isset($data['lastRefreshAt']) && $data['lastRefreshAt'] !== '' ? (string) $data['lastRefreshAt'] : null,
            lastRefreshError: isset($data['lastRefreshError']) && $data['lastRefreshError'] !== '' ? (string) $data['lastRefreshError'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'ownerType' => $this->ownerType,
            'ownerId' => $this->ownerId,
            'installId' => $this->installId,
            'remoteTenant' => $this->remoteTenant,
            'remoteTenantId' => $this->remoteTenantId,
            'objectType' => $this->objectType,
            'objectId' => $this->objectId,
            'url' => $this->url,
            'label' => $this->label,
            'projection' => $this->projection,
            'peerId' => $this->peerId,
            'source' => $this->source,
            'linkedById' => $this->linkedById,
            'linkedByName' => $this->linkedByName,
            'idempotencyKey' => $this->idempotencyKey,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'lastVerifiedAt' => $this->lastVerifiedAt,
            'lastRefreshAt' => $this->lastRefreshAt,
            'lastRefreshError' => $this->lastRefreshError,
        ];
    }
}
