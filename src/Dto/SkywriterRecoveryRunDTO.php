<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Bounded operational backup/replication/restore/drill/failover run metadata. */
final class SkywriterRecoveryRunDTO
{
    public const STATUSES = ['pending', 'awaiting_approval', 'running', 'succeeded', 'failed', 'partial', 'blocked'];
    public const KINDS = ['backup', 'replication', 'verify', 'drill', 'failover', 'failback', 'restore'];

    /** @param string[] $checks @param array<string, mixed> $details */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $recoveryPlanId = '',
        public string $restorePointId = '',
        public string $kind = 'drill',
        public string $status = 'pending',
        public int $objectiveRpoSeconds = 0,
        public int $objectiveRtoSeconds = 0,
        public int $observedRpoSeconds = -1,
        public int $observedRtoSeconds = -1,
        public array $checks = [],
        public array $details = [],
        public string $summary = '',
        public string $planId = '',
        public string $operationId = '',
        public string $approvalId = '',
        public string $error = '',
        public string $requestedBy = '',
        public string $requestedByName = '',
        public string $startedAt = '',
        public string $completedAt = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'pending');
        if (!in_array($status, self::STATUSES, true)) $status = 'failed';
        $kind = (string) ($data['kind'] ?? 'drill');
        if (!in_array($kind, self::KINDS, true)) $kind = 'drill';
        $strings = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') $out[] = trim((string) $item);
            }
            return $out;
        };
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''),
            (string) ($data['recoveryPlanId'] ?? ''), (string) ($data['restorePointId'] ?? ''),
            $kind, $status, max(0, (int) ($data['objectiveRpoSeconds'] ?? 0)),
            max(0, (int) ($data['objectiveRtoSeconds'] ?? 0)), (int) ($data['observedRpoSeconds'] ?? -1),
            (int) ($data['observedRtoSeconds'] ?? -1), $strings($data['checks'] ?? []),
            is_array($data['details'] ?? null) ? $data['details'] : [], (string) ($data['summary'] ?? ''),
            (string) ($data['planId'] ?? ''), (string) ($data['operationId'] ?? ''),
            (string) ($data['approvalId'] ?? ''), (string) ($data['error'] ?? ''),
            (string) ($data['requestedBy'] ?? ''), (string) ($data['requestedByName'] ?? ''),
            (string) ($data['startedAt'] ?? ''), (string) ($data['completedAt'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'recoveryPlanId' => $this->recoveryPlanId,
            'restorePointId' => $this->restorePointId, 'kind' => $this->kind, 'status' => $this->status,
            'objectiveRpoSeconds' => $this->objectiveRpoSeconds, 'objectiveRtoSeconds' => $this->objectiveRtoSeconds,
            'observedRpoSeconds' => $this->observedRpoSeconds, 'observedRtoSeconds' => $this->observedRtoSeconds,
            'checks' => array_values($this->checks), 'details' => $this->details, 'summary' => $this->summary,
            'planId' => $this->planId, 'operationId' => $this->operationId, 'approvalId' => $this->approvalId,
            'error' => $this->error, 'requestedBy' => $this->requestedBy, 'requestedByName' => $this->requestedByName,
            'startedAt' => $this->startedAt, 'completedAt' => $this->completedAt,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
