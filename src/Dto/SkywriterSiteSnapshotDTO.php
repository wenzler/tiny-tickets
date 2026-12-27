<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped signed desired snapshot metadata for a Skywriter site.
 * Stores canonical manifest metadata, digest, signature metadata and key
 * references only; private keys and secret material are never persisted.
 */
final class SkywriterSiteSnapshotDTO
{
    public const STATUSES = ['active', 'superseded', 'revoked'];

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, int> $resourceCounts
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $siteId,
        public int $generation,
        public string $digest,
        public array $manifest = [],
        public array $resourceCounts = [],
        public string $signingKeyRef = '',
        public string $signingKeyId = '',
        public string $signingAlgorithm = 'mock-sha256',
        public string $signature = '',
        public string $issuedAt = '',
        public string $validUntil = '',
        public string $status = 'active',
        public array $metadata = [],
        public string $createdBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'active');
        $counts = [];
        foreach ((is_array($data['resourceCounts'] ?? null) ? $data['resourceCounts'] : []) as $key => $value) {
            if (is_string($key) && is_numeric($value)) {
                $counts[$key] = max(0, (int) $value);
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            max(1, (int) ($data['generation'] ?? 1)),
            (string) ($data['digest'] ?? ''),
            is_array($data['manifest'] ?? null) ? $data['manifest'] : [],
            $counts,
            (string) ($data['signingKeyRef'] ?? ''),
            (string) ($data['signingKeyId'] ?? ''),
            (string) ($data['signingAlgorithm'] ?? 'mock-sha256'),
            (string) ($data['signature'] ?? ''),
            (string) ($data['issuedAt'] ?? ''),
            (string) ($data['validUntil'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'active',
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'siteId' => $this->siteId,
            'generation' => $this->generation,
            'digest' => $this->digest,
            'manifest' => $this->manifest,
            'resourceCounts' => $this->resourceCounts,
            'signingKeyRef' => $this->signingKeyRef,
            'signingKeyId' => $this->signingKeyId,
            'signingAlgorithm' => $this->signingAlgorithm,
            'signature' => $this->signature,
            'issuedAt' => $this->issuedAt,
            'validUntil' => $this->validUntil,
            'status' => $this->status,
            'metadata' => $this->metadata,
            'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
