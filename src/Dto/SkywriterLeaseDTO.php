<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped operation lease/epoch fence record; only the token hash is stored. */
final class SkywriterLeaseDTO
{
    public const STATUSES = ['active', 'expired', 'released'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $operationId,
        public string $siteId = '',
        public int $epoch = 1,
        public string $holder = '',
        public string $tokenHash = '',
        public int $desiredGeneration = 0,
        public string $snapshotHash = '',
        public string $status = 'active',
        public string $expiresAt = '',
        public ?string $releasedAt = null,
        public string $createdBy = '',
        public string $createdByName = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public int $leaderEpoch = 0,
        public string $fencingToken = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'active');
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['operationId'] ?? ''),
            (string) ($data['siteId'] ?? ''), max(1, (int) ($data['epoch'] ?? 1)),
            (string) ($data['holder'] ?? ''), (string) ($data['tokenHash'] ?? ''),
            max(0, (int) ($data['desiredGeneration'] ?? 0)), (string) ($data['snapshotHash'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'active',
            (string) ($data['expiresAt'] ?? ''), $nullable('releasedAt'),
            (string) ($data['createdBy'] ?? ''), (string) ($data['createdByName'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
            max(0, (int) ($data['leaderEpoch'] ?? 0)), (string) ($data['fencingToken'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'operationId' => $this->operationId,
            'siteId' => $this->siteId, 'epoch' => $this->epoch, 'holder' => $this->holder,
            'tokenHash' => $this->tokenHash, 'desiredGeneration' => $this->desiredGeneration,
            'snapshotHash' => $this->snapshotHash, 'status' => $this->status, 'expiresAt' => $this->expiresAt,
            'releasedAt' => $this->releasedAt, 'createdBy' => $this->createdBy,
            'createdByName' => $this->createdByName, 'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'leaderEpoch' => $this->leaderEpoch, 'fencingToken' => $this->fencingToken,
        ];
    }
}
