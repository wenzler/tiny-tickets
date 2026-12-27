<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Policy-bounded Skywriter self-healing/drift-reconciliation definition. */
final class SkywriterHealingPolicyDTO
{
    public const MODES = ['disabled', 'observe', 'shadow', 'approval_required', 'automatic'];
    public const SCOPES = ['platform', 'site', 'cluster', 'host', 'tenant', 'project'];
    public const TRIGGERS = ['vm_crashed', 'vm_missing', 'vm_drift', 'host_offline', 'host_not_ready', 'resource_unhealthy', 'generation_drift', 'heartbeat_stale'];
    public const ACTIONS = ['observe', 'notify', 'auto_restart', 'evacuate', 'recreate', 'request_approval'];
    public const ESCALATION_TARGETS = ['', 'role', 'group', 'user'];

    /** @param array<int, array{trigger:string, action:string}> $rules */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public bool $enabled = true,
        public bool $paused = false,
        public string $scope = 'tenant',
        public string $scopeId = '',
        public string $mode = 'observe',
        public array $targetResourceTypes = [],
        public array $rules = [],
        public bool $shadowMode = false,
        public bool $dryRun = false,
        public int $maxAttempts = 3,
        public int $cooldownSeconds = 300,
        public int $maxActionsPerWindow = 5,
        public int $windowSeconds = 3600,
        public int $maxResourcesPerAction = 5,
        public array $maintenanceWindow = [],
        public string $escalationTargetType = '',
        public string $escalationTargetId = '',
        public bool $createIncident = false,
        public string $pendingReason = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $rules = [];
        foreach ((is_array($data['rules'] ?? null) ? $data['rules'] : []) as $rule) {
            if (!is_array($rule)) continue;
            $trigger = trim((string) ($rule['trigger'] ?? ''));
            $action = trim((string) ($rule['action'] ?? ''));
            if ($trigger !== '' && $action !== '') $rules[] = ['trigger' => $trigger, 'action' => $action];
        }
        $resources = [];
        foreach ((is_array($data['targetResourceTypes'] ?? null) ? $data['targetResourceTypes'] : []) as $type) {
            $type = is_scalar($type) ? trim((string) $type) : '';
            if ($type !== '' && !in_array($type, $resources, true)) $resources[] = $type;
        }
        $window = [];
        if (is_array($data['maintenanceWindow'] ?? null)) {
            foreach (['mode', 'startAt', 'endAt', 'timezone', 'reason'] as $key) {
                if (isset($data['maintenanceWindow'][$key]) && is_scalar($data['maintenanceWindow'][$key]) && trim((string) $data['maintenanceWindow'][$key]) !== '') {
                    $window[$key] = trim((string) $data['maintenanceWindow'][$key]);
                }
            }
        }
        $mode = (string) ($data['mode'] ?? 'observe');
        if (!in_array($mode, self::MODES, true)) $mode = 'observe';
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        $targetType = (string) ($data['escalationTargetType'] ?? '');
        if (!in_array($targetType, self::ESCALATION_TARGETS, true)) $targetType = '';
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (bool) ($data['enabled'] ?? true),
            (bool) ($data['paused'] ?? false),
            $scope,
            (string) ($data['scopeId'] ?? ''),
            $mode,
            $resources,
            $rules,
            (bool) ($data['shadowMode'] ?? false),
            (bool) ($data['dryRun'] ?? false),
            max(1, (int) ($data['maxAttempts'] ?? 3)),
            max(0, (int) ($data['cooldownSeconds'] ?? 300)),
            max(1, (int) ($data['maxActionsPerWindow'] ?? 5)),
            max(60, (int) ($data['windowSeconds'] ?? 3600)),
            max(1, (int) ($data['maxResourcesPerAction'] ?? 5)),
            $window,
            $targetType,
            (string) ($data['escalationTargetId'] ?? ''),
            (bool) ($data['createIncident'] ?? false),
            (string) ($data['pendingReason'] ?? ''),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'description' => $this->description,
            'enabled' => $this->enabled,
            'paused' => $this->paused,
            'scope' => $this->scope,
            'scopeId' => $this->scopeId,
            'mode' => $this->mode,
            'targetResourceTypes' => array_values($this->targetResourceTypes),
            'rules' => array_values($this->rules),
            'shadowMode' => $this->shadowMode,
            'dryRun' => $this->dryRun,
            'maxAttempts' => $this->maxAttempts,
            'cooldownSeconds' => $this->cooldownSeconds,
            'maxActionsPerWindow' => $this->maxActionsPerWindow,
            'windowSeconds' => $this->windowSeconds,
            'maxResourcesPerAction' => $this->maxResourcesPerAction,
            'maintenanceWindow' => $this->maintenanceWindow,
            'escalationTargetType' => $this->escalationTargetType,
            'escalationTargetId' => $this->escalationTargetId,
            'createIncident' => $this->createIncident,
            'pendingReason' => $this->pendingReason,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
