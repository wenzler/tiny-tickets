<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Declared recovery plan metadata (site failover/failback or tenant restore). */
final class SkywriterRecoveryPlanDTO
{
    public const SCOPES = ['platform', 'site', 'tenant', 'project'];
    public const TYPES = ['site_failover', 'site_failback', 'system_restore'];
    public const STATUSES = ['planned', 'verified', 'drilling', 'ready', 'failing_over', 'failed_over', 'failing_back', 'failed'];

    /** @param string[] $preconditions @param string[] $checks */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $planType = 'system_restore',
        public string $sourceSiteId = '',
        public string $targetSiteId = '',
        public string $backupPolicyId = '',
        public string $replicationPolicyId = '',
        public string $restorePointId = '',
        public int $objectiveRpoSeconds = 900,
        public int $objectiveRtoSeconds = 3600,
        public array $preconditions = [],
        public array $checks = [],
        public string $status = 'planned',
        public string $lastDrillRunId = '',
        public string $lastDrillAt = '',
        public string $lastDrillStatus = '',
        public string $lastRunId = '',
        public string $lastRunAt = '',
        public string $lastRunStatus = '',
        public string $currentRunId = '',
        public string $planId = '',
        public string $approvalId = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        $planType = (string) ($data['planType'] ?? 'system_restore');
        if (!in_array($planType, self::TYPES, true)) $planType = 'system_restore';
        $status = (string) ($data['status'] ?? 'planned');
        if (!in_array($status, self::STATUSES, true)) $status = 'planned';
        $strings = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') $out[] = trim((string) $item);
            }
            return $out;
        };
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''), $scope, (string) ($data['scopeId'] ?? ''), $planType,
            (string) ($data['sourceSiteId'] ?? ''), (string) ($data['targetSiteId'] ?? ''),
            (string) ($data['backupPolicyId'] ?? ''), (string) ($data['replicationPolicyId'] ?? ''),
            (string) ($data['restorePointId'] ?? ''), max(1, (int) ($data['objectiveRpoSeconds'] ?? 900)),
            max(1, (int) ($data['objectiveRtoSeconds'] ?? 3600)), $strings($data['preconditions'] ?? []),
            $strings($data['checks'] ?? []), $status, (string) ($data['lastDrillRunId'] ?? ''),
            (string) ($data['lastDrillAt'] ?? ''), (string) ($data['lastDrillStatus'] ?? ''),
            (string) ($data['lastRunId'] ?? ''), (string) ($data['lastRunAt'] ?? ''),
            (string) ($data['lastRunStatus'] ?? ''), (string) ($data['currentRunId'] ?? ''),
            (string) ($data['planId'] ?? ''), (string) ($data['approvalId'] ?? ''),
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'planType' => $this->planType,
            'sourceSiteId' => $this->sourceSiteId, 'targetSiteId' => $this->targetSiteId,
            'backupPolicyId' => $this->backupPolicyId, 'replicationPolicyId' => $this->replicationPolicyId,
            'restorePointId' => $this->restorePointId, 'objectiveRpoSeconds' => $this->objectiveRpoSeconds,
            'objectiveRtoSeconds' => $this->objectiveRtoSeconds, 'preconditions' => array_values($this->preconditions),
            'checks' => array_values($this->checks), 'status' => $this->status,
            'lastDrillRunId' => $this->lastDrillRunId, 'lastDrillAt' => $this->lastDrillAt,
            'lastDrillStatus' => $this->lastDrillStatus, 'lastRunId' => $this->lastRunId,
            'lastRunAt' => $this->lastRunAt, 'lastRunStatus' => $this->lastRunStatus,
            'currentRunId' => $this->currentRunId, 'planId' => $this->planId, 'approvalId' => $this->approvalId,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
