<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Bounded operational record of one self-healing evaluation/action decision. */
final class SkywriterHealingActionDTO
{
    public const STATUSES = ['observed', 'shadowed', 'suppressed', 'proposed', 'awaiting_approval', 'executed', 'escalated', 'failed'];

    public function __construct(
        public string $id,
        public string $tenantId,
        public string $policyId,
        public string $policyName,
        public string $resourceType,
        public string $resourceId,
        public string $resourceName,
        public string $siteId,
        public string $trigger,
        public string $action,
        public string $status,
        public string $fingerprint,
        public string $reason = '',
        public int $attempts = 1,
        public string $planId = '',
        public string $operationId = '',
        public string $approvalId = '',
        public string $incidentId = '',
        public string $evaluationId = '',
        public int $observedGeneration = 0,
        public int $hostEpoch = 0,
        public string $cooldownUntil = '',
        public string $createdAt = '',
        public string $executedAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'observed');
        if (!in_array($status, self::STATUSES, true)) $status = 'observed';
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['policyId'] ?? ''),
            (string) ($data['policyName'] ?? ''),
            (string) ($data['resourceType'] ?? ''),
            (string) ($data['resourceId'] ?? ''),
            (string) ($data['resourceName'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['trigger'] ?? ''),
            (string) ($data['action'] ?? ''),
            $status,
            (string) ($data['fingerprint'] ?? ''),
            (string) ($data['reason'] ?? ''),
            max(1, (int) ($data['attempts'] ?? 1)),
            (string) ($data['planId'] ?? ''),
            (string) ($data['operationId'] ?? ''),
            (string) ($data['approvalId'] ?? ''),
            (string) ($data['incidentId'] ?? ''),
            (string) ($data['evaluationId'] ?? ''),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            max(0, (int) ($data['hostEpoch'] ?? 0)),
            (string) ($data['cooldownUntil'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['executedAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'policyId' => $this->policyId,
            'policyName' => $this->policyName,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'resourceName' => $this->resourceName,
            'siteId' => $this->siteId,
            'trigger' => $this->trigger,
            'action' => $this->action,
            'status' => $this->status,
            'fingerprint' => $this->fingerprint,
            'reason' => $this->reason,
            'attempts' => $this->attempts,
            'planId' => $this->planId,
            'operationId' => $this->operationId,
            'approvalId' => $this->approvalId,
            'incidentId' => $this->incidentId,
            'evaluationId' => $this->evaluationId,
            'observedGeneration' => $this->observedGeneration,
            'hostEpoch' => $this->hostEpoch,
            'cooldownUntil' => $this->cooldownUntil,
            'createdAt' => $this->createdAt,
            'executedAt' => $this->executedAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
