<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped site-cell/host-agent enrollment token and certificate metadata.
 * Raw join tokens are returned once and only a SHA-256 hash is persisted.
 */
final class SkywriterSiteEnrollmentDTO
{
    public const TARGET_TYPES = ['site_cell', 'host_agent'];
    public const STATES = ['pending', 'issued', 'claimed', 'expired', 'revoked'];

    /** @param array<string, mixed> $certificateMetadata */
    public function __construct(
        public string $id,
        public string $siteId,
        public string $targetType = 'site_cell',
        public string $targetId = '',
        public string $tokenHash = '',
        public string $tokenPrefix = '',
        public int $maxUses = 1,
        public int $uses = 0,
        public string $expiresAt = '',
        public string $status = 'issued',
        public string $claimedAt = '',
        public string $usedAt = '',
        public string $revokedAt = '',
        public string $revokedBy = '',
        public string $revocationReason = '',
        public array $certificateMetadata = [],
        public string $secretRefId = '',
        public string $operationId = '',
        public string $lastError = '',
        public string $description = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $targetType = (string) ($data['targetType'] ?? 'site_cell');
        if (!in_array($targetType, self::TARGET_TYPES, true)) $targetType = 'site_cell';
        $status = (string) ($data['status'] ?? 'issued');
        if (!in_array($status, self::STATES, true)) $status = 'expired';
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['siteId'] ?? ''), $targetType, (string) ($data['targetId'] ?? ''),
            (string) ($data['tokenHash'] ?? ''), (string) ($data['tokenPrefix'] ?? ''),
            max(1, min(10, (int) ($data['maxUses'] ?? 1))), max(0, (int) ($data['uses'] ?? 0)),
            (string) ($data['expiresAt'] ?? ''), $status, (string) ($data['claimedAt'] ?? ''),
            (string) ($data['usedAt'] ?? ''), (string) ($data['revokedAt'] ?? ''), (string) ($data['revokedBy'] ?? ''),
            (string) ($data['revocationReason'] ?? ''), is_array($data['certificateMetadata'] ?? null) ? $data['certificateMetadata'] : [],
            (string) ($data['secretRefId'] ?? ''), (string) ($data['operationId'] ?? ''), (string) ($data['lastError'] ?? ''),
            (string) ($data['description'] ?? ''), (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'siteId' => $this->siteId, 'targetType' => $this->targetType, 'targetId' => $this->targetId,
            'tokenHash' => $this->tokenHash, 'tokenPrefix' => $this->tokenPrefix, 'maxUses' => $this->maxUses, 'uses' => $this->uses,
            'expiresAt' => $this->expiresAt, 'status' => $this->status, 'claimedAt' => $this->claimedAt, 'usedAt' => $this->usedAt,
            'revokedAt' => $this->revokedAt, 'revokedBy' => $this->revokedBy, 'revocationReason' => $this->revocationReason,
            'certificateMetadata' => $this->certificateMetadata, 'secretRefId' => $this->secretRefId, 'operationId' => $this->operationId,
            'lastError' => $this->lastError, 'description' => $this->description, 'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy, 'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
