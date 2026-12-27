<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** One-way cross-site replication policy metadata. */
final class SkywriterReplicationPolicyDTO
{
    public const SCOPES = ['platform', 'site', 'tenant', 'project'];

    /** @param string[] $targetSiteIds @param string[] $resourceTypes */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $sourceSiteId = '',
        public array $targetSiteIds = [],
        public array $resourceTypes = ['virtual_machines', 'volumes'],
        public string $mode = 'async',
        public string $direction = 'one_way',
        public int $rpoSeconds = 900,
        public int $batchSize = 10,
        public int $maxConcurrent = 2,
        public bool $active = true,
        public string $status = 'pending',
        public string $lastSyncAt = '',
        public string $nextSyncAt = '',
        public int $lastLagSeconds = 0,
        public string $lastRunStatus = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $list = static function (mixed $raw): array {
            $out = [];
            foreach ((is_array($raw) ? $raw : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '' && !in_array(trim((string) $item), $out, true)) {
                    $out[] = trim((string) $item);
                }
            }
            return $out;
        };
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''), $scope, (string) ($data['scopeId'] ?? ''),
            (string) ($data['sourceSiteId'] ?? ''), $list($data['targetSiteIds'] ?? []),
            $list($data['resourceTypes'] ?? ['virtual_machines', 'volumes']),
            (string) ($data['mode'] ?? 'async'), (string) ($data['direction'] ?? 'one_way'),
            max(1, (int) ($data['rpoSeconds'] ?? 900)), max(1, (int) ($data['batchSize'] ?? 10)),
            max(1, (int) ($data['maxConcurrent'] ?? 2)), (bool) ($data['active'] ?? true),
            (string) ($data['status'] ?? 'pending'), (string) ($data['lastSyncAt'] ?? ''),
            (string) ($data['nextSyncAt'] ?? ''), max(0, (int) ($data['lastLagSeconds'] ?? 0)),
            (string) ($data['lastRunStatus'] ?? ''), (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''), (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'sourceSiteId' => $this->sourceSiteId,
            'targetSiteIds' => array_values($this->targetSiteIds), 'resourceTypes' => array_values($this->resourceTypes),
            'mode' => $this->mode, 'direction' => $this->direction, 'rpoSeconds' => $this->rpoSeconds,
            'batchSize' => $this->batchSize, 'maxConcurrent' => $this->maxConcurrent, 'active' => $this->active,
            'status' => $this->status, 'lastSyncAt' => $this->lastSyncAt, 'nextSyncAt' => $this->nextSyncAt,
            'lastLagSeconds' => $this->lastLagSeconds, 'lastRunStatus' => $this->lastRunStatus,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
