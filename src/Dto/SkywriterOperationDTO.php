<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped Skywriter operation requested against declared infrastructure intent. */
final class SkywriterOperationDTO
{
    public const STATUSES = ['requested', 'approved', 'leased', 'queued', 'running', 'succeeded', 'failed', 'cancelled'];

    /** @param array<string, mixed> $input @param array<string, mixed> $result */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $type,
        public string $siteId = '',
        public string $resourceType = 'site',
        public string $resourceId = '',
        public string $status = 'queued',
        public int $desiredGeneration = 0,
        public int $observedGeneration = 0,
        public string $providerStatus = '',
        public string $idempotencyKey = '',
        public string $providerOperationId = '',
        public string $requestedBy = '',
        public string $requestedByName = '',
        public array $input = [],
        public array $result = [],
        public string $error = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $startedAt = null,
        public ?string $completedAt = null,
        public string $approvalId = '',
        public string $leaseId = '',
        public int $epoch = 0,
        public int $attempts = 0,
        public int $leaderEpoch = 0,
        public string $fencingToken = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'queued');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['type'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['resourceType'] ?? 'site'),
            (string) ($data['resourceId'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'queued',
            max(0, (int) ($data['desiredGeneration'] ?? 0)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            (string) ($data['providerStatus'] ?? ''),
            (string) ($data['idempotencyKey'] ?? ''),
            (string) ($data['providerOperationId'] ?? ''),
            (string) ($data['requestedBy'] ?? ''),
            (string) ($data['requestedByName'] ?? ''),
            is_array($data['input'] ?? null) ? $data['input'] : [],
            is_array($data['result'] ?? null) ? $data['result'] : [],
            (string) ($data['error'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $nullable('startedAt'),
            $nullable('completedAt'),
            (string) ($data['approvalId'] ?? ''),
            (string) ($data['leaseId'] ?? ''),
            max(0, (int) ($data['epoch'] ?? 0)),
            max(0, (int) ($data['attempts'] ?? 0)),
            max(0, (int) ($data['leaderEpoch'] ?? 0)),
            (string) ($data['fencingToken'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'type' => $this->type,
            'siteId' => $this->siteId,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'status' => $this->status,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'providerStatus' => $this->providerStatus,
            'idempotencyKey' => $this->idempotencyKey,
            'providerOperationId' => $this->providerOperationId,
            'requestedBy' => $this->requestedBy,
            'requestedByName' => $this->requestedByName,
            'input' => $this->input,
            'result' => $this->result,
            'error' => $this->error,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'approvalId' => $this->approvalId,
            'leaseId' => $this->leaseId,
            'epoch' => $this->epoch,
            'attempts' => $this->attempts,
            'leaderEpoch' => $this->leaderEpoch,
            'fencingToken' => $this->fencingToken,
        ];
    }
}
