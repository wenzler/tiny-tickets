<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Durable background job/outbox record. Jobs may be tenant-scoped or global
 * (tenantId null) and are claimed by leased CLI workers.
 */
final class JobDTO
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_LEASED = 'leased';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_DEAD_LETTER = 'dead_letter';

    /** @param array<string, mixed> $payload @param array<string, mixed> $result */
    public function __construct(
        public string $id,
        public ?string $tenantId,
        public string $type,
        public array $payload,
        public string $status,
        public int $attempts,
        public int $maxAttempts,
        public string $availableAt,
        public ?string $leasedBy,
        public ?string $leasedUntil,
        public ?string $lastError,
        public ?string $idempotencyKey,
        public array $result,
        public string $createdAt,
        public string $updatedAt,
        public ?string $finishedAt = null,
    ) {
    }

    public static function fromArray(array $d): self
    {
        return new self(
            (string) ($d['id'] ?? ''),
            isset($d['tenantId']) && $d['tenantId'] !== '' ? (string) $d['tenantId'] : null,
            (string) ($d['type'] ?? ''),
            is_array($d['payload'] ?? null) ? $d['payload'] : [],
            (string) ($d['status'] ?? self::STATUS_QUEUED),
            max(0, (int) ($d['attempts'] ?? 0)),
            max(1, (int) ($d['maxAttempts'] ?? 5)),
            (string) ($d['availableAt'] ?? ''),
            isset($d['leasedBy']) && $d['leasedBy'] !== '' ? (string) $d['leasedBy'] : null,
            isset($d['leasedUntil']) && $d['leasedUntil'] !== '' ? (string) $d['leasedUntil'] : null,
            isset($d['lastError']) && $d['lastError'] !== '' ? (string) $d['lastError'] : null,
            isset($d['idempotencyKey']) && $d['idempotencyKey'] !== '' ? (string) $d['idempotencyKey'] : null,
            is_array($d['result'] ?? null) ? $d['result'] : [],
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            isset($d['finishedAt']) && $d['finishedAt'] !== '' ? (string) $d['finishedAt'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'type' => $this->type,
            'payload' => $this->payload,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'maxAttempts' => $this->maxAttempts,
            'availableAt' => $this->availableAt,
            'leasedBy' => $this->leasedBy,
            'leasedUntil' => $this->leasedUntil,
            'lastError' => $this->lastError,
            'idempotencyKey' => $this->idempotencyKey,
            'result' => $this->result,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'finishedAt' => $this->finishedAt,
        ];
    }
}
