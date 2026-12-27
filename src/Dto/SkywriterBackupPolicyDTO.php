<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Scoped infrastructure backup policy metadata (no secret values or backup payloads). */
final class SkywriterBackupPolicyDTO
{
    public const SCOPES = ['platform', 'site', 'tenant', 'project'];

    /** @param string[] $resourceTypes */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $siteId = '',
        public array $resourceTypes = ['virtual_machines', 'volumes'],
        public string $schedule = 'daily',
        public int $retentionDays = 14,
        public string $destinationProvider = 'local_mock',
        public string $destinationRef = '',
        public string $secretRefId = '',
        public string $encryptionKeyRef = '',
        public bool $immutable = true,
        public bool $offsite = false,
        public bool $active = true,
        public string $lastRunAt = '',
        public string $lastRunStatus = '',
        public string $lastRestorePointId = '',
        public string $nextRunAt = '',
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
            (string) ($data['description'] ?? ''), $scope, (string) ($data['scopeId'] ?? ''), (string) ($data['siteId'] ?? ''),
            $list($data['resourceTypes'] ?? ['virtual_machines', 'volumes']),
            (string) ($data['schedule'] ?? 'daily'), max(1, (int) ($data['retentionDays'] ?? 14)),
            (string) ($data['destinationProvider'] ?? 'local_mock'), (string) ($data['destinationRef'] ?? ''),
            (string) ($data['secretRefId'] ?? ''), (string) ($data['encryptionKeyRef'] ?? ''),
            (bool) ($data['immutable'] ?? true), (bool) ($data['offsite'] ?? false), (bool) ($data['active'] ?? true),
            (string) ($data['lastRunAt'] ?? ''), (string) ($data['lastRunStatus'] ?? ''),
            (string) ($data['lastRestorePointId'] ?? ''), (string) ($data['nextRunAt'] ?? ''),
            (string) ($data['createdBy'] ?? ''), (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'siteId' => $this->siteId,
            'resourceTypes' => array_values($this->resourceTypes), 'schedule' => $this->schedule,
            'retentionDays' => $this->retentionDays, 'destinationProvider' => $this->destinationProvider,
            'destinationRef' => $this->destinationRef, 'secretRefId' => $this->secretRefId,
            'encryptionKeyRef' => $this->encryptionKeyRef, 'immutable' => $this->immutable, 'offsite' => $this->offsite,
            'active' => $this->active, 'lastRunAt' => $this->lastRunAt, 'lastRunStatus' => $this->lastRunStatus,
            'lastRestorePointId' => $this->lastRestorePointId, 'nextRunAt' => $this->nextRunAt,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
