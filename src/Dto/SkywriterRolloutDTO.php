<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Durable rolling-upgrade rollout metadata backed by bounded provider plans. */
final class SkywriterRolloutDTO
{
    public const STRATEGIES = ['rolling', 'canary', 'manual_batches'];
    public const STATUSES = ['planned', 'preflight_failed', 'awaiting_approval', 'paused', 'running', 'succeeded', 'failed', 'aborted', 'rolling_back', 'rolled_back'];
    public const ORDERINGS = ['name', 'least_used', 'most_used'];

    /** @param array<int, array<string, mixed>> $hosts @param array<int, array<string, mixed>> $batches @param array<int, array<string, mixed>> $preflight */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $sourceType = 'host_image',
        public string $sourceId = '',
        public string $targetImageId = '',
        public string $targetHostConfigId = '',
        public string $strategy = 'rolling',
        public string $status = 'planned',
        public string $scope = 'site',
        public string $siteId = '',
        public string $clusterId = '',
        public array $hostIds = [],
        public string $ordering = 'name',
        public int $batchSize = 1,
        public int $canaryCount = 1,
        public int $maxConcurrent = 1,
        public int $maxUnavailable = 1,
        public bool $drain = false,
        public string $drainPolicy = 'migrate_live',
        public string $drainMode = 'live',
        public int $maxDowntimeSeconds = 0,
        public array $maintenanceWindow = [],
        public int $failureThresholdCount = 0,
        public int $failureThresholdPercent = 0,
        public int $healthCheckGraceSeconds = 30,
        public bool $batchApproval = false,
        public bool $requireApproval = false,
        public bool $rollbackOnFailure = false,
        public string $minProviderApiVersion = '',
        public string $minHostAgentVersion = '',
        public string $requiredImageFormat = '',
        public array $hosts = [],
        public array $batches = [],
        public array $preflight = [],
        public string $planId = '',
        public int $currentBatch = 0,
        public int $totalBatches = 0,
        public int $successCount = 0,
        public int $failedCount = 0,
        public int $rolledBackCount = 0,
        public string $failureReason = '',
        public string $error = '',
        public string $simulate = '',
        public string $pausedReason = '',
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
        $strategy = (string) ($data['strategy'] ?? 'rolling');
        if (!in_array($strategy, self::STRATEGIES, true)) $strategy = 'rolling';
        $status = (string) ($data['status'] ?? 'planned');
        if (!in_array($status, self::STATUSES, true)) $status = 'planned';
        $ordering = (string) ($data['ordering'] ?? 'name');
        if (!in_array($ordering, self::ORDERINGS, true)) $ordering = 'name';
        $strings = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (!is_scalar($item)) continue;
                $value = trim((string) $item);
                if ($value !== '' && !in_array($value, $out, true)) $out[] = $value;
            }
            return $out;
        };
        $rows = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $row) {
                if (is_array($row)) $out[] = $row;
            }
            return array_values($out);
        };
        $window = [];
        if (is_array($data['maintenanceWindow'] ?? null)) {
            foreach (['mode', 'startAt', 'endAt', 'timezone', 'reason'] as $key) {
                if (isset($data['maintenanceWindow'][$key]) && is_scalar($data['maintenanceWindow'][$key]) && trim((string) $data['maintenanceWindow'][$key]) !== '') {
                    $window[$key] = trim((string) $data['maintenanceWindow'][$key]);
                }
            }
        }
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''), (string) ($data['description'] ?? ''),
            (string) ($data['sourceType'] ?? 'host_image'), (string) ($data['sourceId'] ?? ''),
            (string) ($data['targetImageId'] ?? ''), (string) ($data['targetHostConfigId'] ?? ''),
            $strategy, $status, (string) ($data['scope'] ?? 'site'), (string) ($data['siteId'] ?? ''), (string) ($data['clusterId'] ?? ''),
            $strings($data['hostIds'] ?? []), $ordering,
            max(1, (int) ($data['batchSize'] ?? 1)), max(1, (int) ($data['canaryCount'] ?? 1)),
            max(1, (int) ($data['maxConcurrent'] ?? 1)), max(1, (int) ($data['maxUnavailable'] ?? 1)),
            (bool) ($data['drain'] ?? false), (string) ($data['drainPolicy'] ?? 'migrate_live'), (string) ($data['drainMode'] ?? 'live'),
            max(0, (int) ($data['maxDowntimeSeconds'] ?? 0)), $window,
            max(0, (int) ($data['failureThresholdCount'] ?? 0)), max(0, min(100, (int) ($data['failureThresholdPercent'] ?? 0))),
            max(0, (int) ($data['healthCheckGraceSeconds'] ?? 30)), (bool) ($data['batchApproval'] ?? false),
            (bool) ($data['requireApproval'] ?? false), (bool) ($data['rollbackOnFailure'] ?? false),
            (string) ($data['minProviderApiVersion'] ?? ''), (string) ($data['minHostAgentVersion'] ?? ''), (string) ($data['requiredImageFormat'] ?? ''),
            $rows($data['hosts'] ?? []), $rows($data['batches'] ?? []), $rows($data['preflight'] ?? []),
            (string) ($data['planId'] ?? ''), max(0, (int) ($data['currentBatch'] ?? 0)), max(0, (int) ($data['totalBatches'] ?? 0)),
            max(0, (int) ($data['successCount'] ?? 0)), max(0, (int) ($data['failedCount'] ?? 0)), max(0, (int) ($data['rolledBackCount'] ?? 0)),
            (string) ($data['failureReason'] ?? ''), (string) ($data['error'] ?? ''), (string) ($data['simulate'] ?? ''),
            (string) ($data['pausedReason'] ?? ''), (string) ($data['requestedBy'] ?? ''), (string) ($data['requestedByName'] ?? ''),
            (string) ($data['startedAt'] ?? ''), (string) ($data['completedAt'] ?? ''), (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'sourceType' => $this->sourceType, 'sourceId' => $this->sourceId,
            'targetImageId' => $this->targetImageId, 'targetHostConfigId' => $this->targetHostConfigId,
            'strategy' => $this->strategy, 'status' => $this->status, 'scope' => $this->scope,
            'siteId' => $this->siteId, 'clusterId' => $this->clusterId, 'hostIds' => array_values($this->hostIds), 'ordering' => $this->ordering,
            'batchSize' => $this->batchSize, 'canaryCount' => $this->canaryCount, 'maxConcurrent' => $this->maxConcurrent, 'maxUnavailable' => $this->maxUnavailable,
            'drain' => $this->drain, 'drainPolicy' => $this->drainPolicy, 'drainMode' => $this->drainMode,
            'maxDowntimeSeconds' => $this->maxDowntimeSeconds, 'maintenanceWindow' => $this->maintenanceWindow,
            'failureThresholdCount' => $this->failureThresholdCount, 'failureThresholdPercent' => $this->failureThresholdPercent,
            'healthCheckGraceSeconds' => $this->healthCheckGraceSeconds, 'batchApproval' => $this->batchApproval,
            'requireApproval' => $this->requireApproval, 'rollbackOnFailure' => $this->rollbackOnFailure,
            'minProviderApiVersion' => $this->minProviderApiVersion, 'minHostAgentVersion' => $this->minHostAgentVersion,
            'requiredImageFormat' => $this->requiredImageFormat,
            'hosts' => array_values($this->hosts), 'batches' => array_values($this->batches), 'preflight' => array_values($this->preflight),
            'planId' => $this->planId, 'currentBatch' => $this->currentBatch, 'totalBatches' => $this->totalBatches,
            'successCount' => $this->successCount, 'failedCount' => $this->failedCount, 'rolledBackCount' => $this->rolledBackCount,
            'failureReason' => $this->failureReason, 'error' => $this->error, 'simulate' => $this->simulate, 'pausedReason' => $this->pausedReason,
            'requestedBy' => $this->requestedBy, 'requestedByName' => $this->requestedByName,
            'startedAt' => $this->startedAt, 'completedAt' => $this->completedAt, 'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
