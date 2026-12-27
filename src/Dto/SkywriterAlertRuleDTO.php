<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Scoped data-driven observability alert rule metadata. */
final class SkywriterAlertRuleDTO
{
    public const SCOPES = ['platform', 'site', 'tenant', 'project'];

    /** @param string[] $notificationRoles */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $siteId = '',
        public string $metric = 'host_not_ready',
        public string $comparator = 'gte',
        public float $threshold = 1.0,
        public int $durationSeconds = 0,
        public string $severity = 'warning',
        public bool $enabled = true,
        public bool $suppressDuringMaintenance = true,
        public bool $createIncident = false,
        public bool $createTask = false,
        public array $notificationRoles = [],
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
        $roles = [];
        foreach ((is_array($data['notificationRoles'] ?? null) ? $data['notificationRoles'] : []) as $role) {
            if (is_scalar($role) && trim((string) $role) !== '' && !in_array(trim((string) $role), $roles, true)) $roles[] = trim((string) $role);
        }
        return new self(
            (string) ($data['id'] ?? ''), (string) ($data['tenantId'] ?? ''), (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''), $scope, (string) ($data['scopeId'] ?? ''), (string) ($data['siteId'] ?? ''),
            (string) ($data['metric'] ?? 'host_not_ready'), (string) ($data['comparator'] ?? 'gte'),
            (float) ($data['threshold'] ?? 1), max(0, min(86400, (int) ($data['durationSeconds'] ?? 0))),
            (string) ($data['severity'] ?? 'warning'), (bool) ($data['enabled'] ?? true),
            (bool) ($data['suppressDuringMaintenance'] ?? true), (bool) ($data['createIncident'] ?? false),
            (bool) ($data['createTask'] ?? false), $roles, (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''), (string) ($data['createdAt'] ?? ''), (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'scope' => $this->scope, 'scopeId' => $this->scopeId, 'siteId' => $this->siteId, 'metric' => $this->metric,
            'comparator' => $this->comparator, 'threshold' => $this->threshold, 'durationSeconds' => $this->durationSeconds,
            'severity' => $this->severity, 'enabled' => $this->enabled,
            'suppressDuringMaintenance' => $this->suppressDuringMaintenance, 'createIncident' => $this->createIncident,
            'createTask' => $this->createTask, 'notificationRoles' => array_values($this->notificationRoles),
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
