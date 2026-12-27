<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Bounded operational alert record with dedupe fingerprint and lifecycle state. */
final class SkywriterAlertDTO
{
    public const STATUSES = ['pending', 'open', 'acknowledged', 'resolved', 'suppressed'];

    /** @param array<string, mixed> $details */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ruleId,
        public string $ruleName = '',
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $siteId = '',
        public string $resourceType = '',
        public string $resourceId = '',
        public string $resourceName = '',
        public string $metric = '',
        public float $value = 0.0,
        public float $threshold = 0.0,
        public string $comparator = 'gte',
        public string $severity = 'warning',
        public string $status = 'open',
        public string $dedupeKey = '',
        public string $summary = '',
        public array $details = [],
        public string $firstSeen = '',
        public string $lastSeen = '',
        public string $openedAt = '',
        public string $acknowledgedAt = '',
        public string $acknowledgedBy = '',
        public string $resolvedAt = '',
        public string $resolutionReason = '',
        public string $suppressedAt = '',
        public string $suppressedBy = '',
        public string $suppressedUntil = '',
        public string $suppressionReason = '',
        public string $incidentId = '',
        public string $taskId = '',
        public string $planId = '',
        public string $ciId = '',
        public string $serviceId = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $status = (string) ($data['status'] ?? 'open');
        if (!in_array($status, self::STATUSES, true)) $status = 'open';
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, ['platform', 'site', 'tenant', 'project'], true)) $scope = 'tenant';
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['ruleId'] ?? ''),
            (string) ($data['ruleName'] ?? ''), $scope, (string) ($data['scopeId'] ?? ''), (string) ($data['siteId'] ?? ''),
            (string) ($data['resourceType'] ?? ''), (string) ($data['resourceId'] ?? ''), (string) ($data['resourceName'] ?? ''),
            (string) ($data['metric'] ?? ''), (float) ($data['value'] ?? 0), (float) ($data['threshold'] ?? 0),
            (string) ($data['comparator'] ?? 'gte'), (string) ($data['severity'] ?? 'warning'), $status,
            (string) ($data['dedupeKey'] ?? ''), (string) ($data['summary'] ?? ''),
            is_array($data['details'] ?? null) ? $data['details'] : [],
            (string) ($data['firstSeen'] ?? ''), (string) ($data['lastSeen'] ?? ''), (string) ($data['openedAt'] ?? ''),
            (string) ($data['acknowledgedAt'] ?? ''), (string) ($data['acknowledgedBy'] ?? ''),
            (string) ($data['resolvedAt'] ?? ''), (string) ($data['resolutionReason'] ?? ''),
            (string) ($data['suppressedAt'] ?? ''), (string) ($data['suppressedBy'] ?? ''),
            (string) ($data['suppressedUntil'] ?? ''), (string) ($data['suppressionReason'] ?? ''),
            (string) ($data['incidentId'] ?? ''), (string) ($data['taskId'] ?? ''), (string) ($data['planId'] ?? ''),
            (string) ($data['ciId'] ?? ''), (string) ($data['serviceId'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'ruleId' => $this->ruleId, 'ruleName' => $this->ruleName,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'siteId' => $this->siteId,
            'resourceType' => $this->resourceType, 'resourceId' => $this->resourceId, 'resourceName' => $this->resourceName,
            'metric' => $this->metric, 'value' => $this->value, 'threshold' => $this->threshold,
            'comparator' => $this->comparator, 'severity' => $this->severity, 'status' => $this->status,
            'dedupeKey' => $this->dedupeKey, 'summary' => $this->summary, 'details' => $this->details,
            'firstSeen' => $this->firstSeen, 'lastSeen' => $this->lastSeen, 'openedAt' => $this->openedAt,
            'acknowledgedAt' => $this->acknowledgedAt, 'acknowledgedBy' => $this->acknowledgedBy,
            'resolvedAt' => $this->resolvedAt, 'resolutionReason' => $this->resolutionReason,
            'suppressedAt' => $this->suppressedAt, 'suppressedBy' => $this->suppressedBy,
            'suppressedUntil' => $this->suppressedUntil, 'suppressionReason' => $this->suppressionReason,
            'incidentId' => $this->incidentId, 'taskId' => $this->taskId, 'planId' => $this->planId,
            'ciId' => $this->ciId, 'serviceId' => $this->serviceId,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
