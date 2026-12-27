<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterHealingActionDTO;
use TinyTickets\Dto\SkywriterHealingPolicyDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
use TinyTickets\Dto\SkywriterVirtualMachineDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Policy-bounded Skywriter self-healing: validates/scopes healing policies,
 * evaluates deterministic drift/failure candidates, enforces shadow/cooldown/
 * blast-radius/window/kill-switch/kill-switch and approval gates, and records
 * bounded action history and safe audit/event projections. Typed provider
 * operations/plans remain the only execution surface; core runs no watchdog
 * or external controller.
 */
final class SkywriterHealingService
{
    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly bool $readOnly = false,
        private readonly ?UserNotificationService $notifications = null,
        private readonly ?\Closure $incidentCreator = null,
        private readonly ?\Closure $projectExists = null,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['healing'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function configIds(string $key, array $fallback = []): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && is_scalar($row['id'] ?? null) && trim((string) $row['id']) !== '') {
                $out[] = trim((string) $row['id']);
            } elseif (is_scalar($row) && trim((string) $row) !== '') {
                $out[] = trim((string) $row);
            }
        }
        return $out === [] ? $fallback : $out;
    }

    private function labelFor(string $listKey, string $id): string
    {
        foreach (($this->config()[$listKey] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row['label'] ?? $id);
            }
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter self-healing policies and actions cannot be changed.', 'read_only');
        }
    }

    private function assertCanPolicy(AuthContextDTO $ctx, string $operation, array $policy = [], string $fallbackId = 'healing_policies'): void
    {
        $object = [
            'id' => (string) ($policy['id'] ?? $fallbackId),
            'tenantId' => $ctx->tenant->id,
            'scope' => (string) ($policy['scope'] ?? 'tenant'),
        ];
        if (!$this->authorization->can($ctx, 'skywriter_healing_policy', $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter healing policies.');
        }
    }

    private function assertCanAction(AuthContextDTO $ctx, string $operation): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_healing_action', $operation, ['id' => 'healing_actions', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to view Skywriter healing actions.');
        }
    }

    /** @return array<string, mixed> */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
            // Audit/event projection failures must not undo healed state or action history.
        }
    }

    /** @return array<string, mixed> */
    private function activeKillSwitch(): array
    {
        $state = $this->repo->healingKillSwitch();
        return [
            'enabled' => ($state['enabled'] ?? false) === true,
            'reason' => trim((string) ($state['reason'] ?? '')),
            'updatedBy' => trim((string) ($state['updatedBy'] ?? '')),
            'updatedAt' => trim((string) ($state['updatedAt'] ?? '')),
        ];
    }

    /** @return array<string, mixed> */
    public function status(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanPolicy($ctx, 'read');
        $platformPolicies = $this->repo->platformHealingPolicies();
        $tenantPolicies = $this->repo->healingPoliciesForTenant($ctx->tenant->id);
        $actions = $this->repo->healingActionsForTenant($ctx->tenant->id);
        $providerFeature = false;
        try {
            $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SELF_HEALING);
            $providerFeature = true;
        } catch (\Throwable) {
        }
        return [
            'killSwitch' => $this->activeKillSwitch(),
            'counts' => [
                'platformPolicies' => count($platformPolicies),
                'tenantPolicies' => count($tenantPolicies),
                'actions' => count($actions),
            ],
            'providerFeatureSupported' => $providerFeature,
            'limits' => $this->limits(),
            'permissions' => $this->permissions($ctx),
        ];
    }

    /** @return array<string, bool> */
    private function permissions(AuthContextDTO $ctx): array
    {
        $canManage = $this->authorization->can($ctx, 'skywriter_healing_policy', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant']);
        $canPlatform = $this->authorization->can($ctx, 'skywriter_healing_policy', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => 'platform']);
        return [
            'canManage' => $canManage,
            'canManagePlatform' => $canPlatform,
            'canEvaluate' => $canManage,
            'canSetKillSwitch' => $canPlatform,
        ];
    }

    /** @return array<string, mixed> */
    public function setKillSwitch(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        $this->assertCanPolicy($ctx, 'kill_switch', ['id' => 'healing_kill_switch', 'scope' => 'platform']);
        $enabled = ($input['enabled'] ?? false) === true || ($input['enabled'] ?? '') === '1' || ($input['enabled'] ?? '') === 1 || ($input['enabled'] ?? '') === 'true';
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($enabled && mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter a short reason for enabling the self-healing kill switch.']);
        }
        if (mb_strlen($reason) > 200) {
            throw HttpException::validation(['reason' => 'Reason must be 200 characters or fewer.']);
        }
        $state = [
            'enabled' => $enabled,
            'reason' => $reason,
            'updatedBy' => $ctx->actorId() ?? $ctx->actorName(),
            'updatedAt' => Dates::now(),
        ];
        $this->repo->saveHealingKillSwitch($state);
        $this->publish($ctx, 'healing.kill_switch_changed', $state, 'healing-kill-switch-' . ($enabled ? 'on' : 'off') . '-' . $state['updatedAt']);
        return ['killSwitch' => $this->activeKillSwitch()] + $this->status($ctx);
    }

    /** @return array<string, mixed> */
    private function policyView(AuthContextDTO $ctx, SkywriterHealingPolicyDTO $policy, bool $platformRow = false): array
    {
        $raw = $policy->toArray();
        $raw['platformScoped'] = $platformRow || $policy->tenantId === '';
        $raw['modeLabel'] = $this->labelFor('selfHealingModes', $policy->mode);
        $raw['scopeLabel'] = $this->labelFor('healingScopes', $policy->scope);
        $raw['rules'] = array_map(fn (array $rule): array => [
            'trigger' => $rule['trigger'],
            'action' => $rule['action'],
            'triggerLabel' => $this->labelFor('healingTriggers', $rule['trigger']),
            'actionLabel' => $this->labelFor('healingActions', $rule['action']),
        ], $policy->rules);
        $raw['targetResourceTypes'] = $policy->targetResourceTypes;
        $raw['targetResourceTypeLabels'] = array_map(fn (string $type): string => $this->labelFor('healingResourceTypes', $type), $policy->targetResourceTypes);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_healing_policy', [
            'id' => $policy->id, 'tenantId' => $ctx->tenant->id, 'scope' => $platformRow || $policy->tenantId === '' ? 'platform' : $policy->scope,
        ]);
        return $raw;
    }

    /** @return array<string, mixed> */
    private function actionView(AuthContextDTO $ctx, SkywriterHealingActionDTO $action): array
    {
        $raw = $action->toArray();
        $display = $this->skywriter->resourceDisplay($ctx, $action->resourceType, $action->resourceId, $action->siteId);
        if ($raw['resourceName'] === '') {
            $raw['resourceName'] = $display['resourceName'];
        }
        $raw['resourceTypeLabel'] = $raw['resourceTypeLabel'] ?? $display['resourceTypeLabel'];
        if ($raw['siteId'] === '') {
            $raw['siteId'] = $display['siteId'];
        }
        $raw['siteName'] = $display['siteName'];
        $raw['triggerLabel'] = $this->labelFor('healingTriggers', $action->trigger);
        $raw['actionLabel'] = $this->labelFor('healingActions', $action->action);
        $raw['statusLabel'] = $this->labelFor('healingActionStatuses', $action->status);
        return $raw;
    }

    /** @return array<string, mixed> */
    public function listPolicies(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanPolicy($ctx, 'read');
        $scope = trim((string) ($filters['scope'] ?? ''));
        $mode = trim((string) ($filters['mode'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->platformHealingPolicies() as $policy) {
            if ($scope !== '' && $policy->scope !== $scope) continue;
            if ($mode !== '' && $policy->mode !== $mode) continue;
            $haystack = strtolower(implode(' ', [$policy->id, $policy->name, $policy->description, $policy->scope, $policy->scopeId, $policy->mode]));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->policyView($ctx, $policy, true);
        }
        foreach ($this->repo->healingPoliciesForTenant($ctx->tenant->id) as $policy) {
            if ($scope !== '' && $policy->scope !== $scope) continue;
            if ($mode !== '' && $policy->mode !== $mode) continue;
            $haystack = strtolower(implode(' ', [$policy->id, $policy->name, $policy->description, $policy->scope, $policy->scopeId, $policy->mode]));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->policyView($ctx, $policy, false);
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['scope' => $scope, 'mode' => $mode, 'search' => $search],
            'killSwitch' => $this->activeKillSwitch(),
            'permissions' => $this->permissions($ctx),
            'options' => [
                'scopes' => $this->config()['healingScopes'] ?? [],
                'modes' => $this->config()['selfHealingModes'] ?? [],
                'triggers' => $this->config()['healingTriggers'] ?? [],
                'actions' => $this->config()['healingActions'] ?? [],
                'resourceTypes' => $this->config()['healingResourceTypes'] ?? [],
            ],
        ];
    }

    private function findPolicyOrFail(AuthContextDTO $ctx, string $id): array
    {
        $id = trim($id);
        if ($id === '') throw HttpException::notFound('Skywriter healing policy not found.', 'skywriter_healing_policy_not_found');
        $tenant = $this->repo->findHealingPolicy($ctx->tenant->id, $id);
        if ($tenant !== null) return [$tenant, false];
        $platform = $this->repo->findPlatformHealingPolicy($id);
        if ($platform !== null) return [$platform, true];
        throw HttpException::notFound('Skywriter healing policy not found.', 'skywriter_healing_policy_not_found');
    }

    /** @return array<string, mixed> */
    public function showPolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        [$policy, $platformRow] = $this->findPolicyOrFail($ctx, $id);
        $this->assertCanPolicy($ctx, 'read', $policy->toArray());
        return $this->policyView($ctx, $policy, $platformRow);
    }

    /** @param array<string, mixed> $input @param array<string, string> $errors */
    private function validatePolicyInput(AuthContextDTO $ctx, array $input, array &$errors, ?SkywriterHealingPolicyDTO $existing = null, bool $platformScoped = false): array
    {
        $limits = $this->limits();
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Display name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $scope = trim((string) ($input['scope'] ?? ($platformScoped ? 'platform' : 'tenant')));
        $scopes = $this->configIds('healingScopes', SkywriterHealingPolicyDTO::SCOPES);
        if (!in_array($scope, $scopes, true)) {
            $errors['scope'] = 'Select a valid healing policy scope.';
        }
        $allowedScopes = $platformScoped ? ['platform', 'site', 'cluster', 'host'] : ['tenant', 'project'];
        if (isset($errors['scope']) === false && !in_array($scope, $allowedScopes, true)) {
            $errors['scope'] = $platformScoped ? 'Platform healing policies require scope platform, site, cluster or host.' : 'Tenant healing policies require scope tenant or project.';
        }
        $scopeId = trim((string) ($input['scopeId'] ?? ''));
        if (in_array($scope, ['site', 'cluster', 'host'], true)) {
            if ($scopeId === '') {
                $errors['scopeId'] = 'Enter the target ' . $scope . ' identifier.';
            } elseif ($scope === 'site' && $this->repo->findSite($scopeId) === null) {
                $errors['scopeId'] = 'Choose an existing Skywriter site.';
            } elseif ($scope === 'cluster' && $this->repo->findCluster($scopeId) === null) {
                $errors['scopeId'] = 'Choose an existing Skywriter cluster.';
            } elseif ($scope === 'host' && $this->repo->findHost($scopeId) === null) {
                $errors['scopeId'] = 'Choose an existing Skywriter host.';
            }
        } elseif ($scope === 'project') {
            if ($scopeId === '' || strlen($scopeId) > 120 || preg_match('/^[A-Za-z0-9_-]+$/', $scopeId) !== 1) {
                $errors['scopeId'] = 'Enter a valid project identifier.';
            } elseif ($this->projectExists !== null && !($this->projectExists)($ctx->tenant->id, $scopeId)) {
                $errors['scopeId'] = 'Choose an existing project in this tenant.';
            }
        } else {
            $scopeId = '';
        }
        $mode = trim((string) ($input['mode'] ?? 'observe'));
        if (!in_array($mode, $this->configIds('selfHealingModes', SkywriterHealingPolicyDTO::MODES), true)) {
            $errors['mode'] = 'Select a valid self-healing mode.';
        }
        $enabledRaw = $input['enabled'] ?? true;
        $enabled = !in_array($enabledRaw, [false, 0, '0', '', 'false', 'off'], true);
        $rawTypes = $input['targetResourceTypes'] ?? [];
        if (is_string($rawTypes)) $rawTypes = array_values(array_filter(array_map('trim', explode(',', $rawTypes)), static fn (string $v): bool => $v !== ''));
        $types = [];
        $allowedTypes = $this->configIds('healingResourceTypes', ['virtual_machine', 'host', 'site', 'storage_cluster', 'storage_pool', 'network', 'subnet', 'site_cell']);
        if (!is_array($rawTypes) || $rawTypes === []) {
            $errors['targetResourceTypes'] = 'Select at least one target resource type.';
        } else {
            foreach ($rawTypes as $type) {
                $type = is_scalar($type) ? trim((string) $type) : '';
                if (!in_array($type, $allowedTypes, true)) { $errors['targetResourceTypes'] = 'Select valid target resource types.'; break; }
                if (!in_array($type, $types, true)) $types[] = $type;
            }
        }
        $rawRules = $input['rules'] ?? [];
        if (is_string($rawRules)) {
            $decoded = json_decode($rawRules, true);
            $rawRules = is_array($decoded) ? $decoded : [];
        }
        $rules = [];
        $allowedTriggers = $this->configIds('healingTriggers', SkywriterHealingPolicyDTO::TRIGGERS);
        $allowedActions = $this->configIds('healingActions', SkywriterHealingPolicyDTO::ACTIONS);
        if (!is_array($rawRules) || $rawRules === []) {
            $errors['rules'] = 'Add at least one trigger/action rule.';
        } else {
            if (count($rawRules) > 30) $errors['rules'] = 'A healing policy supports at most 30 rules.';
            foreach (array_values($rawRules) as $index => $rule) {
                if (!is_array($rule)) { $errors['rules[' . $index . ']'] = 'Each rule must be an object.'; continue; }
                $trigger = trim((string) ($rule['trigger'] ?? ''));
                $action = trim((string) ($rule['action'] ?? ''));
                if (!in_array($trigger, $allowedTriggers, true)) $errors['rules[' . $index . '].trigger'] = 'Select a valid healing trigger.';
                if (!in_array($action, $allowedActions, true)) $errors['rules[' . $index . '].action'] = 'Select a valid healing action.';
                if (in_array($action, ['auto_restart', 'recreate'], true) && !in_array('virtual_machine', $types, true)) {
                    $errors['rules[' . $index . '].action'] = 'Auto-restart and recreate actions require virtual_machine in target resource types.';
                }
                if ($action === 'evacuate' && !array_intersect(['virtual_machine', 'host'], $types)) {
                    $errors['rules[' . $index . '].action'] = 'Evacuate requires virtual_machine or host in target resource types.';
                }
                if (!isset($errors['rules[' . $index . '].trigger'], $errors['rules[' . $index . '].action'])) {
                    $rules[] = ['trigger' => $trigger, 'action' => $action];
                }
            }
        }
        $window = [];
        $rawWindow = is_array($input['maintenanceWindow'] ?? null) ? $input['maintenanceWindow'] : [];
        if ($rawWindow !== []) {
            $modeIds = $this->configIds('maintenanceWindowModes', ['immediate', 'scheduled', 'recurring', 'blackout']);
            $windowMode = trim((string) ($rawWindow['mode'] ?? 'immediate'));
            if (!in_array($windowMode, $modeIds, true)) {
                $errors['maintenanceWindow.mode'] = 'Select a valid maintenance window mode.';
            }
            $window['mode'] = $windowMode;
            $timezone = trim((string) ($rawWindow['timezone'] ?? 'UTC')) ?: 'UTC';
            if (!in_array($timezone, timezone_identifiers_list(), true) && !in_array(strtoupper($timezone), ['UTC', 'GMT'], true)) {
                $errors['maintenanceWindow.timezone'] = 'Enter a valid timezone identifier.';
            } else {
                $window['timezone'] = $timezone;
            }
            foreach (['startAt', 'endAt'] as $key) {
                $value = trim((string) ($rawWindow[$key] ?? ''));
                if ($value === '') continue;
                if (strlen($value) > 60 || strtotime($value) === false) {
                    $errors['maintenanceWindow.' . $key] = 'Enter a valid ISO date/time.';
                } else {
                    $window[$key] = Dates::normalize($value);
                }
            }
            if (isset($rawWindow['durationSeconds']) && $rawWindow['durationSeconds'] !== '' && $rawWindow['durationSeconds'] !== null) {
                $duration = (int) $rawWindow['durationSeconds'];
                if ($duration < 1 || $duration > 2592000) $errors['maintenanceWindow.durationSeconds'] = 'Duration must be between 1 and 2592000 seconds.';
                elseif (isset($window['startAt']) && !isset($window['endAt'])) $window['endAt'] = Dates::addSeconds($window['startAt'], $duration);
            }
            if (in_array($windowMode, ['scheduled', 'recurring'], true) && (!isset($window['startAt']) || !isset($window['endAt']))) {
                $errors['maintenanceWindow'] = 'Scheduled and recurring maintenance windows need startAt and endAt.';
            }
            if (isset($window['startAt'], $window['endAt'])) {
                $span = Dates::diffMs($window['startAt'], $window['endAt']);
                if ($span <= 0) $errors['maintenanceWindow.endAt'] = 'Maintenance window end must be after start.';
                elseif ($span > 7 * 86400 * 1000) $errors['maintenanceWindow.endAt'] = 'Maintenance window may span at most 7 days.';
            }
        }
        $intField = static function (string $key, int $min, int $max, int $default) use ($input, &$errors): int {
            $raw = $input[$key] ?? $default;
            if (!is_numeric($raw) || (int) $raw != $raw || (int) $raw < $min || (int) $raw > $max) {
                $errors[$key] = ucfirst(str_replace('Seconds', ' seconds', $key)) . ' must be between ' . $min . ' and ' . $max . '.';
                return $default;
            }
            return (int) $raw;
        };
        $maxAttempts = $intField('maxAttempts', 1, 20, (int) ($limits['defaultMaxAttempts'] ?? 3));
        $cooldownSeconds = $intField('cooldownSeconds', 0, (int) ($limits['maxCooldownSeconds'] ?? 86400), (int) ($limits['defaultCooldownSeconds'] ?? 300));
        $maxActionsPerWindow = $intField('maxActionsPerWindow', 1, (int) ($limits['maxActionsPerWindowLimit'] ?? 100), (int) ($limits['defaultMaxActionsPerWindow'] ?? 5));
        $windowSeconds = $intField('windowSeconds', 60, (int) ($limits['maxWindowSeconds'] ?? 86400), (int) ($limits['defaultWindowSeconds'] ?? 3600));
        $maxResourcesPerAction = $intField('maxResourcesPerAction', 1, (int) ($limits['maxResourcesPerActionLimit'] ?? 50), (int) ($limits['defaultMaxResourcesPerAction'] ?? 5));
        $escalationType = trim((string) ($input['escalationTargetType'] ?? ''));
        if ($escalationType !== '' && !in_array($escalationType, $this->configIds('healingEscalationTargets', ['role', 'group', 'user']), true)) {
            $errors['escalationTargetType'] = 'Select a valid escalation target type.';
        }
        $escalationId = trim((string) ($input['escalationTargetId'] ?? ''));
        if ($escalationType !== '' && $escalationId === '') {
            $errors['escalationTargetId'] = 'Enter the escalation target identifier.';
        } elseif ($escalationId !== '' && (strlen($escalationId) > 120 || preg_match('/^[A-Za-z0-9._:@-]+$/', $escalationId) !== 1)) {
            $errors['escalationTargetId'] = 'Escalation target identifier must use 120 safe characters or fewer.';
        }
        if ($escalationType === '') $escalationId = '';
        // Duplicate name check within the owning policy set (excluding current policy).
        if (!isset($errors['name']) && $name !== '') {
            $rows = $platformScoped ? $this->repo->platformHealingPolicies() : $this->repo->healingPoliciesForTenant($ctx->tenant->id);
            foreach ($rows as $row) {
                if ($existing !== null && $row->id === $existing->id) continue;
                if (strcasecmp($row->name, $name) === 0) { $errors['name'] = 'A healing policy with this name already exists.'; break; }
            }
        }
        return [
            'name' => $name, 'description' => $description, 'enabled' => $enabled, 'scope' => $scope, 'scopeId' => $scopeId,
            'mode' => $mode, 'targetResourceTypes' => $types, 'rules' => $rules,
            'shadowMode' => ($input['shadowMode'] ?? false) === true || ($input['shadowMode'] ?? '') === '1',
            'dryRun' => ($input['dryRun'] ?? false) === true || ($input['dryRun'] ?? '') === '1',
            'maxAttempts' => $maxAttempts, 'cooldownSeconds' => $cooldownSeconds,
            'maxActionsPerWindow' => $maxActionsPerWindow, 'windowSeconds' => $windowSeconds,
            'maxResourcesPerAction' => $maxResourcesPerAction, 'maintenanceWindow' => $window,
            'escalationTargetType' => $escalationType, 'escalationTargetId' => $escalationId,
            'createIncident' => ($input['createIncident'] ?? false) === true || ($input['createIncident'] ?? '') === '1',
        ];
    }

    /** @return array<string, mixed> */
    public function createPolicy(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        $scope = trim((string) ($input['scope'] ?? 'tenant'));
        $platformScoped = in_array($scope, ['platform', 'site', 'cluster', 'host'], true);
        $this->assertCanPolicy($ctx, 'create', ['scope' => $scope]);
        $limits = $this->limits();
        if ($platformScoped) {
            if (count($this->repo->platformHealingPolicies()) >= max(1, (int) ($limits['maxPoliciesPlatform'] ?? 50))) {
                throw HttpException::conflict('The platform healing policy limit has been reached.', 'healing_policy_limit_exceeded');
            }
        } elseif (count($this->repo->healingPoliciesForTenant($ctx->tenant->id)) >= max(1, (int) ($limits['maxPoliciesPerTenant'] ?? 50))) {
            throw HttpException::conflict('This tenant has reached the healing policy limit.', 'healing_policy_limit_exceeded');
        }
        $errors = [];
        $data = $this->validatePolicyInput($ctx, $input, $errors, null, $platformScoped);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now();
        $policy = new SkywriterHealingPolicyDTO(
            id: Ids::new('swhp'), tenantId: $platformScoped ? '' : $ctx->tenant->id,
            name: $data['name'], description: $data['description'], enabled: $data['enabled'], paused: false,
            scope: $data['scope'], scopeId: $data['scopeId'], mode: $data['mode'],
            targetResourceTypes: $data['targetResourceTypes'], rules: $data['rules'],
            shadowMode: $data['shadowMode'], dryRun: $data['dryRun'],
            maxAttempts: $data['maxAttempts'], cooldownSeconds: $data['cooldownSeconds'],
            maxActionsPerWindow: $data['maxActionsPerWindow'], windowSeconds: $data['windowSeconds'],
            maxResourcesPerAction: $data['maxResourcesPerAction'], maintenanceWindow: $data['maintenanceWindow'],
            escalationTargetType: $data['escalationTargetType'], escalationTargetId: $data['escalationTargetId'],
            createIncident: $data['createIncident'],
            createdBy: $ctx->actorId() ?? $ctx->actorName(), updatedBy: $ctx->actorId() ?? $ctx->actorName(),
            createdAt: $now, updatedAt: $now,
        );
        if ($platformScoped) $this->repo->savePlatformHealingPolicy($policy);
        else $this->repo->saveHealingPolicy($policy);
        $this->publish($ctx, 'healing.policy_created', $this->policyEventPayload($policy), 'healing-policy-created-' . $policy->id);
        return $this->policyView($ctx, $policy, $platformScoped);
    }

    /** @return array<string, mixed> */
    public function updatePolicy(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        [$policy, $platformRow] = $this->findPolicyOrFail($ctx, $id);
        $current = $policy->toArray();
        $scope = trim((string) ($input['scope'] ?? $current['scope']));
        $platformScoped = $platformRow || in_array($scope, ['platform', 'site', 'cluster', 'host'], true);
        if ($platformRow && in_array($scope, ['tenant', 'project'], true)) {
            throw HttpException::validation(['scope' => 'Platform healing policies cannot move to tenant scope.']);
        }
        if (!$platformRow && $platformScoped) {
            throw HttpException::validation(['scope' => 'Tenant healing policies cannot move to platform scope.']);
        }
        $this->assertCanPolicy($ctx, 'update', ['id' => $policy->id, 'scope' => $scope]);
        $merged = $current;
        foreach (['name', 'description', 'enabled', 'scope', 'scopeId', 'mode', 'targetResourceTypes', 'rules', 'shadowMode', 'dryRun', 'maxAttempts', 'cooldownSeconds', 'maxActionsPerWindow', 'windowSeconds', 'maxResourcesPerAction', 'maintenanceWindow', 'escalationTargetType', 'escalationTargetId', 'createIncident'] as $key) {
            if (array_key_exists($key, $input)) $merged[$key] = $input[$key];
        }
        $errors = [];
        $data = $this->validatePolicyInput($ctx, $merged, $errors, $policy, $platformScoped);
        if ($errors !== []) throw HttpException::validation($errors);
        $policy->name = $data['name']; $policy->description = $data['description']; $policy->enabled = $data['enabled'];
        $policy->scope = $data['scope']; $policy->scopeId = $data['scopeId']; $policy->mode = $data['mode'];
        $policy->targetResourceTypes = $data['targetResourceTypes']; $policy->rules = $data['rules'];
        $policy->shadowMode = $data['shadowMode']; $policy->dryRun = $data['dryRun'];
        $policy->maxAttempts = $data['maxAttempts']; $policy->cooldownSeconds = $data['cooldownSeconds'];
        $policy->maxActionsPerWindow = $data['maxActionsPerWindow']; $policy->windowSeconds = $data['windowSeconds'];
        $policy->maxResourcesPerAction = $data['maxResourcesPerAction']; $policy->maintenanceWindow = $data['maintenanceWindow'];
        $policy->escalationTargetType = $data['escalationTargetType']; $policy->escalationTargetId = $data['escalationTargetId'];
        $policy->createIncident = $data['createIncident'];
        $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = Dates::now();
        if ($platformScoped) $this->repo->savePlatformHealingPolicy($policy);
        else $this->repo->saveHealingPolicy($policy);
        $this->publish($ctx, 'healing.policy_updated', $this->policyEventPayload($policy), 'healing-policy-updated-' . $policy->id . '-' . $policy->updatedAt);
        return $this->policyView($ctx, $policy, $platformScoped);
    }

    /** @return array<string, mixed> */
    public function deletePolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        [$policy, $platformRow] = $this->findPolicyOrFail($ctx, $id);
        $this->assertCanPolicy($ctx, 'delete', $policy->toArray());
        if ($platformRow) $this->repo->deletePlatformHealingPolicy($policy->id);
        else $this->repo->deleteHealingPolicy($ctx->tenant->id, $policy->id);
        $this->publish($ctx, 'healing.policy_deleted', $this->policyEventPayload($policy), 'healing-policy-deleted-' . $policy->id . '-' . Dates::now());
        return ['id' => $policy->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function pausePolicy(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->setPolicyPaused($ctx, $id, true, trim((string) ($input['reason'] ?? 'Paused by operator')) ?: 'Paused by operator');
    }

    /** @return array<string, mixed> */
    public function resumePolicy(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->setPolicyPaused($ctx, $id, false, '');
    }

    /** @return array<string, mixed> */
    private function setPolicyPaused(AuthContextDTO $ctx, string $id, bool $paused, string $reason): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        [$policy, $platformRow] = $this->findPolicyOrFail($ctx, $id);
        $this->assertCanPolicy($ctx, $paused ? 'pause' : 'resume', $policy->toArray());
        if ($policy->paused === $paused) {
            return $this->policyView($ctx, $policy, $platformRow) + ['idempotentReplay' => true];
        }
        if (mb_strlen($reason) > 200) throw HttpException::validation(['reason' => 'Reason must be 200 characters or fewer.']);
        $policy->paused = $paused;
        $policy->pendingReason = $paused ? $reason : '';
        $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = Dates::now();
        if ($platformRow) $this->repo->savePlatformHealingPolicy($policy);
        else $this->repo->saveHealingPolicy($policy);
        $this->publish($ctx, $paused ? 'healing.policy_paused' : 'healing.policy_resumed', $this->policyEventPayload($policy) + ['reason' => $reason], 'healing-policy-' . ($paused ? 'paused' : 'resumed') . '-' . $policy->id . '-' . $policy->updatedAt);
        return $this->policyView($ctx, $policy, $platformRow);
    }

    /** @return array<string, mixed> */
    private function policyEventPayload(SkywriterHealingPolicyDTO $policy): array
    {
        return [
            'policyId' => $policy->id, 'policyName' => $policy->name, 'scope' => $policy->scope,
            'scopeId' => $policy->scopeId, 'mode' => $policy->mode, 'enabled' => $policy->enabled,
            'paused' => $policy->paused, 'triggerCount' => count($policy->rules),
            'targetResourceTypes' => $policy->targetResourceTypes,
            'platformScoped' => $policy->tenantId === '',
        ];
    }

    /** @return array<string, mixed> */
    public function listActions(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanAction($ctx, 'read');
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $policyId = trim((string) ($filters['policyId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $resourceType = trim((string) ($filters['resourceType'] ?? ''));
        $resourceId = trim((string) ($filters['resourceId'] ?? ''));
        $trigger = trim((string) ($filters['trigger'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $all = [];
        foreach ($this->repo->healingActionsForTenant($ctx->tenant->id) as $action) {
            if ($policyId !== '' && $action->policyId !== $policyId) continue;
            if ($status !== '' && $action->status !== $status) continue;
            if ($resourceType !== '' && $action->resourceType !== $resourceType) continue;
            if ($resourceId !== '' && $action->resourceId !== $resourceId) continue;
            if ($trigger !== '' && $action->trigger !== $trigger) continue;
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [$action->id, $action->policyId, $action->policyName, $action->resourceType, $action->resourceId, $action->resourceName, $action->trigger, $action->action, $action->status, $action->reason]));
                if (!str_contains($haystack, $search)) continue;
            }
            $all[] = $action;
        }
        $total = count($all);
        $slice = array_slice($all, $offset, $limit);
        return [
            'items' => array_map(fn (SkywriterHealingActionDTO $action): array => $this->actionView($ctx, $action), $slice),
            'total' => $total,
            'hasMore' => ($offset + count($slice)) < $total,
            'filters' => ['policyId' => $policyId, 'status' => $status, 'resourceType' => $resourceType, 'resourceId' => $resourceId, 'trigger' => $trigger, 'search' => $search, 'limit' => $limit, 'offset' => $offset],
            'killSwitch' => $this->activeKillSwitch(),
            'permissions' => $this->permissions($ctx),
        ];
    }

    /** @return array<string, mixed> */
    public function showAction(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanAction($ctx, 'read');
        $action = $this->repo->findHealingAction($ctx->tenant->id, trim($id));
        if ($action === null) throw HttpException::notFound('Skywriter healing action not found.', 'skywriter_healing_action_not_found');
        return $this->actionView($ctx, $action);
    }

    /** @return array<string, mixed> */
    public function evaluate(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->skywriter->assertControlPlaneAvailable($ctx);
        $this->assertCanPolicy($ctx, 'evaluate');
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SELF_HEALING);
        return $this->evaluateInternal($ctx, $input, false);
    }

    /** @return array<string, mixed> */
    public function handleSignal(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $siteId = ''): array
    {
        $this->requireEnabled($ctx);
        if ($this->readOnly) return ['skipped' => 'read_only'];
        try {
            $this->skywriter->assertControlPlaneAvailable($ctx);
            $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_SELF_HEALING);
        } catch (\Throwable) {
            return ['skipped' => 'unavailable'];
        }
        return $this->evaluateInternal($ctx, ['resourceType' => $resourceType, 'resourceId' => $resourceId, 'siteId' => $siteId], true);
    }

    /** @return array<int, array<string, mixed>> */
    private function collectCandidates(AuthContextDTO $ctx, array $input): array
    {
        $filterSite = trim((string) ($input['siteId'] ?? ''));
        $filterType = trim((string) ($input['resourceType'] ?? ''));
        $filterId = trim((string) ($input['resourceId'] ?? ''));
        $filterProject = trim((string) ($input['projectId'] ?? ''));
        $candidates = [];
        $add = function (array $row) use (&$candidates, $filterSite, $filterType, $filterId): void {
            if ($filterSite !== '' && (string) ($row['siteId'] ?? '') !== $filterSite) return;
            if ($filterType !== '' && (string) $row['resourceType'] !== $filterType) return;
            if ($filterId !== '' && (string) $row['resourceId'] !== $filterId) return;
            $candidates[] = $row;
        };

        foreach ($this->repo->vmsForTenant($ctx->tenant->id) as $vm) {
            if (in_array($vm->state, ['deleted', 'deleting'], true)) continue;
            $base = [
                'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'resourceName' => $vm->name,
                'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => (string) ($vm->hostId ?? ''),
                'projectId' => $filterProject, 'observedGeneration' => $vm->observedGeneration, 'hostEpoch' => 0,
            ];
            if ($vm->state === 'running' && in_array($vm->observedState, ['error', 'stopped'], true)) {
                $add($base + ['trigger' => 'vm_crashed', 'details' => ['desiredState' => $vm->state, 'observedState' => $vm->observedState, 'lastError' => (string) ($vm->lastError ?? '')]]);
            }
            if ($vm->observedState === 'deleted') {
                $add($base + ['trigger' => 'vm_missing', 'details' => ['desiredState' => $vm->state, 'observedState' => $vm->observedState]]);
            }
            if ($vm->observedGeneration < $vm->desiredGeneration) {
                $add($base + ['trigger' => 'vm_drift', 'details' => ['desiredGeneration' => $vm->desiredGeneration, 'observedGeneration' => $vm->observedGeneration]]);
            }
        }

        foreach ($this->repo->hosts() as $host) {
            if ($host->state === 'retired') continue;
            $base = [
                'resourceType' => 'host', 'resourceId' => $host->id, 'resourceName' => $host->name,
                'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
                'projectId' => $filterProject, 'observedGeneration' => $host->observedGeneration, 'hostEpoch' => $host->hostEpoch,
            ];
            if (!in_array($host->state, ['maintenance', 'retired'], true) && in_array($host->observedState, ['failed', 'unknown', 'stopped'], true)) {
                $add($base + ['trigger' => 'host_offline', 'details' => ['desiredState' => $host->state, 'observedState' => $host->observedState, 'providerStatus' => $host->providerStatus]]);
            } elseif (!in_array($host->state, ['maintenance', 'retired'], true) && (in_array(strtolower($host->providerStatus), ['failed', 'offline', 'error'], true) || trim((string) ($host->lastError ?? '')) !== '')) {
                $add($base + ['trigger' => 'host_not_ready', 'details' => ['desiredState' => $host->state, 'observedState' => $host->observedState, 'providerStatus' => $host->providerStatus]]);
            }
            if ($host->observedGeneration < $host->desiredGeneration) {
                $add($base + ['trigger' => 'generation_drift', 'details' => ['desiredGeneration' => $host->desiredGeneration, 'observedGeneration' => $host->observedGeneration]]);
            }
        }

        foreach ($this->repo->storageClusters() as $row) {
            $bad = in_array(strtolower($row->providerStatus), ['failed', 'error', 'offline'], true);
            $base = ['resourceType' => 'storage_cluster', 'resourceId' => $row->id, 'resourceName' => $row->name, 'siteId' => $row->siteId, 'clusterId' => '', 'hostId' => '', 'projectId' => $filterProject, 'observedGeneration' => $row->observedGeneration, 'hostEpoch' => 0];
            if ($bad) $add($base + ['trigger' => 'resource_unhealthy', 'details' => ['providerStatus' => $row->providerStatus]]);
            if ($row->observedGeneration < $row->desiredGeneration) $add($base + ['trigger' => 'generation_drift', 'details' => ['desiredGeneration' => $row->desiredGeneration, 'observedGeneration' => $row->observedGeneration]]);
        }
        foreach ($this->repo->storagePools() as $row) {
            $cluster = $this->repo->findStorageCluster($row->storageClusterId);
            $siteId = $cluster?->siteId ?? '';
            $bad = in_array(strtolower($row->providerStatus), ['failed', 'error', 'offline'], true);
            $base = ['resourceType' => 'storage_pool', 'resourceId' => $row->id, 'resourceName' => $row->name, 'siteId' => $siteId, 'clusterId' => '', 'hostId' => '', 'projectId' => $filterProject, 'observedGeneration' => $row->observedGeneration, 'hostEpoch' => 0];
            if ($bad) $add($base + ['trigger' => 'resource_unhealthy', 'details' => ['providerStatus' => $row->providerStatus]]);
            if ($row->observedGeneration < $row->desiredGeneration) $add($base + ['trigger' => 'generation_drift', 'details' => ['desiredGeneration' => $row->desiredGeneration, 'observedGeneration' => $row->observedGeneration]]);
        }
        foreach ($this->repo->networks() as $row) {
            $bad = in_array(strtolower($row->providerStatus), ['failed', 'error', 'offline'], true);
            $base = ['resourceType' => 'network', 'resourceId' => $row->id, 'resourceName' => $row->name, 'siteId' => $row->siteId, 'clusterId' => '', 'hostId' => '', 'projectId' => $filterProject, 'observedGeneration' => $row->observedGeneration, 'hostEpoch' => 0];
            if ($bad) $add($base + ['trigger' => 'resource_unhealthy', 'details' => ['providerStatus' => $row->providerStatus]]);
            if ($row->observedGeneration < $row->desiredGeneration) $add($base + ['trigger' => 'generation_drift', 'details' => ['desiredGeneration' => $row->desiredGeneration, 'observedGeneration' => $row->observedGeneration]]);
        }
        foreach ($this->repo->subnets() as $row) {
            $network = $this->repo->findNetwork($row->networkId);
            $bad = in_array(strtolower($row->providerStatus), ['failed', 'error', 'offline'], true);
            $base = ['resourceType' => 'subnet', 'resourceId' => $row->id, 'resourceName' => $row->name, 'siteId' => $network?->siteId ?? '', 'clusterId' => '', 'hostId' => '', 'projectId' => $filterProject, 'observedGeneration' => $row->observedGeneration, 'hostEpoch' => 0];
            if ($bad) $add($base + ['trigger' => 'resource_unhealthy', 'details' => ['providerStatus' => $row->providerStatus]]);
            if ($row->observedGeneration < $row->desiredGeneration) $add($base + ['trigger' => 'generation_drift', 'details' => ['desiredGeneration' => $row->desiredGeneration, 'observedGeneration' => $row->observedGeneration]]);
        }
        foreach ($this->repo->siteCells() as $cell) {
            $stale = false;
            if ($cell->lastHeartbeatAt !== null && $cell->lastHeartbeatAt !== '') {
                $age = (int) floor((time() - (int) strtotime($cell->lastHeartbeatAt)));
                $stale = $age > max(1, $cell->maxOfflineSeconds);
            }
            if (in_array($cell->status, ['offline', 'degraded'], true) || $stale) {
                $add([
                    'resourceType' => 'site_cell', 'resourceId' => $cell->id, 'resourceName' => $cell->name,
                    'siteId' => $cell->siteId, 'clusterId' => '', 'hostId' => '', 'projectId' => $filterProject,
                    'observedGeneration' => 0, 'hostEpoch' => 0, 'trigger' => 'heartbeat_stale',
                    'details' => ['status' => $cell->status, 'lastHeartbeatAt' => $cell->lastHeartbeatAt ?? ''],
                ]);
            }
        }
        usort($candidates, static fn (array $a, array $b): int => strcmp($a['resourceType'] . ':' . $a['resourceId'] . ':' . $a['trigger'], $b['resourceType'] . ':' . $b['resourceId'] . ':' . $b['trigger']));
        return $candidates;
    }

    /** @return array{policy:SkywriterHealingPolicyDTO, platform:bool}|null */
    private function resolvePolicy(AuthContextDTO $ctx, array $candidate): ?array
    {
        $resourceType = (string) $candidate['resourceType'];
        $siteId = (string) ($candidate['siteId'] ?? '');
        $clusterId = (string) ($candidate['clusterId'] ?? '');
        $hostId = (string) ($candidate['hostId'] ?? '');
        $projectId = (string) ($candidate['projectId'] ?? '');
        $tenantMatch = null;
        $tenantSpecificity = 0;
        foreach ($this->repo->healingPoliciesForTenant($ctx->tenant->id) as $policy) {
            if (!in_array($resourceType, $policy->targetResourceTypes, true)) continue;
            $matches = false;
            $specificity = 0;
            if ($policy->scope === 'tenant') {
                $matches = true; $specificity = 1;
            } elseif ($policy->scope === 'project' && $projectId !== '' && $policy->scopeId === $projectId) {
                $matches = true; $specificity = 2;
            }
            if (!$matches) continue;
            if ($tenantMatch === null || $specificity > $tenantSpecificity || ($specificity === $tenantSpecificity && $policy->updatedAt > $tenantMatch->updatedAt)) {
                $tenantMatch = $policy; $tenantSpecificity = $specificity;
            }
        }
        if ($tenantMatch !== null) return ['policy' => $tenantMatch, 'platform' => false];
        $platformMatch = null;
        $platformSpecificity = 0;
        foreach ($this->repo->platformHealingPolicies() as $policy) {
            if (!in_array($resourceType, $policy->targetResourceTypes, true)) continue;
            $specificity = 0;
            if ($policy->scope === 'platform') $specificity = 1;
            elseif ($policy->scope === 'site' && $siteId !== '' && $policy->scopeId === $siteId) $specificity = 2;
            elseif ($policy->scope === 'cluster' && $clusterId !== '' && $policy->scopeId === $clusterId) $specificity = 3;
            elseif ($policy->scope === 'host' && $hostId !== '' && $policy->scopeId === $hostId) $specificity = 4;
            if ($specificity === 0) continue;
            if ($platformMatch === null || $specificity > $platformSpecificity || ($specificity === $platformSpecificity && $policy->updatedAt > $platformMatch->updatedAt)) {
                $platformMatch = $policy; $platformSpecificity = $specificity;
            }
        }
        return $platformMatch !== null ? ['policy' => $platformMatch, 'platform' => true] : null;
    }

    private function maintenanceWindowBlocks(array $window): bool
    {
        if ($window === []) return false;
        $mode = (string) ($window['mode'] ?? 'immediate');
        if ($mode === 'blackout') return true;
        if (in_array($mode, ['scheduled', 'recurring'], true)) {
            $start = isset($window['startAt']) ? strtotime((string) $window['startAt']) : false;
            $end = isset($window['endAt']) ? strtotime((string) $window['endAt']) : false;
            if ($start !== false && $end !== false && time() >= $start && time() <= $end) return true;
        }
        return false;
    }

    private function hostInMaintenance(array $candidate): bool
    {
        $hostId = trim((string) ($candidate['hostId'] ?? ''));
        if ($hostId === '') return false;
        $host = $this->repo->findHost($hostId);
        if ($host === null) return false;
        return $host->state === 'maintenance' || $host->drainState !== 'none';
    }

    /** @return array<string, mixed> */
    private function evaluateInternal(AuthContextDTO $ctx, array $input, bool $automatic): array
    {
        $now = Dates::now();
        $evaluationId = Ids::new('swheal');
        $killSwitch = $this->activeKillSwitch();
        $candidates = $this->collectCandidates($ctx, $input);
        $actions = [];
        $batchCounts = [];
        $summary = ['evaluated' => 0, 'observed' => 0, 'shadowed' => 0, 'suppressed' => 0, 'proposed' => 0, 'awaitingApproval' => 0, 'executed' => 0, 'escalated' => 0, 'failed' => 0];
        $maxStored = max(1, min(5000, (int) ($this->limits()['maxActionsStored'] ?? 500)));

        foreach ($candidates as $candidate) {
            $matched = $this->resolvePolicy($ctx, $candidate);
            if ($matched === null) continue;
            $policy = $matched['policy'];
            if (!$policy->enabled || $policy->mode === 'disabled') continue;
            foreach ($policy->rules as $rule) {
                if ($rule['trigger'] !== (string) $candidate['trigger']) continue;
                $summary['evaluated']++;
                $actionName = $rule['action'];
                $fingerprint = hash('sha256', implode('|', [
                    $ctx->tenant->id, $policy->id, (string) $candidate['resourceType'], (string) $candidate['resourceId'],
                    (string) $candidate['trigger'], $actionName, (string) ($candidate['observedGeneration'] ?? 0), (string) ($candidate['hostEpoch'] ?? 0),
                ]));
                $history = array_values(array_filter(
                    $this->repo->healingActionsForTenant($ctx->tenant->id),
                    static fn (SkywriterHealingActionDTO $row): bool => $row->fingerprint === $fingerprint
                ));
                $nonSuppressed = array_values(array_filter($history, static fn (SkywriterHealingActionDTO $row): bool => $row->status !== 'suppressed'));
                $latest = $nonSuppressed[0] ?? null;
                $priorAttempts = count($nonSuppressed);
                $attempts = $priorAttempts + 1;
                $reason = '';
                $status = 'proposed';
                $suppress = '';
                if ($killSwitch['enabled']) {
                    $suppress = 'kill_switch';
                } elseif ($policy->paused) {
                    $suppress = 'policy_paused';
                } elseif ($this->maintenanceWindowBlocks($policy->maintenanceWindow) || $this->hostInMaintenance($candidate)) {
                    $suppress = 'maintenance_window';
                } elseif ($policy->mode === 'observe') {
                    $status = 'observed'; $reason = 'observe_only';
                } elseif ($actionName === 'observe') {
                    $status = 'observed'; $reason = 'observe_action';
                }
                if ($suppress === '' && $status !== 'observed' && $latest !== null) {
                    $age = time() - (int) strtotime($latest->createdAt);
                    if (in_array($latest->status, ['proposed', 'awaiting_approval'], true)) {
                        $suppress = 'duplicate_action';
                    } elseif (in_array($latest->status, ['executed', 'shadowed', 'escalated'], true) && $policy->cooldownSeconds > 0 && $age < $policy->cooldownSeconds) {
                        $suppress = 'cooldown_active';
                    } elseif ($priorAttempts >= $policy->maxAttempts) {
                        $suppress = 'max_attempts_reached';
                    } elseif ($policy->cooldownSeconds > 0 && $age < $policy->cooldownSeconds) {
                        $suppress = 'cooldown_active';
                    }
                }
                if ($suppress === '' && $status !== 'observed') {
                    $roundWindowStart = time() - max(60, $policy->windowSeconds);
                    $windowCount = 0;
                    foreach ($this->repo->healingActionsForTenant($ctx->tenant->id) as $row) {
                        if ($row->policyId !== $policy->id || $row->status === 'suppressed') continue;
                        if ((int) strtotime($row->createdAt) >= $roundWindowStart) $windowCount++;
                    }
                    if ($windowCount >= $policy->maxActionsPerWindow) $suppress = 'window_limit_reached';
                }
                if ($suppress === '' && $status !== 'observed') {
                    $batchCounts[$policy->id] = ($batchCounts[$policy->id] ?? 0) + 1;
                    if ($batchCounts[$policy->id] > $policy->maxResourcesPerAction) $suppress = 'blast_radius_exceeded';
                }
                if ($suppress !== '') {
                    $status = 'suppressed'; $reason = $suppress;
                } elseif (($policy->shadowMode || $policy->dryRun || $policy->mode === 'shadow') && $status !== 'observed') {
                    $status = 'shadowed'; $reason = $policy->dryRun ? 'dry_run' : 'shadow_mode';
                }
                $planId = ''; $operationId = ''; $approvalId = ''; $incidentId = ''; $executedAt = '';
                if ($status === 'proposed') {
                    $needsApproval = $policy->mode === 'approval_required' || $actionName === 'request_approval';
                    if ($actionName === 'notify') {
                        $status = 'escalated'; $reason = 'notify';
                        $incidentId = $this->escalate($ctx, $policy, $candidate, $evaluationId);
                        $executedAt = Dates::now();
                    } elseif ($needsApproval) {
                        $approval = $this->skywriter->requestHealingApproval($ctx, (string) $candidate['resourceType'], (string) $candidate['resourceId'], $actionName);
                        $operationId = (string) ($approval['operationId'] ?? '');
                        $approvalId = (string) ($approval['approvalId'] ?? '');
                        if (($approval['status'] ?? '') === 'awaiting_approval') {
                            $status = 'awaiting_approval'; $reason = 'approval_required';
                        } elseif (($approval['status'] ?? '') === 'approved') {
                            $status = 'executed'; $reason = 'approved'; $executedAt = Dates::now();
                        } else {
                            $status = 'suppressed'; $reason = 'approval_unsupported';
                        }
                    } else {
                        $result = $this->executeAction($ctx, $policy, $candidate, $actionName, $evaluationId);
                        $status = (string) ($result['status'] ?? 'executed');
                        $reason = (string) ($result['reason'] ?? '');
                        $planId = (string) ($result['planId'] ?? '');
                        $operationId = (string) ($result['operationId'] ?? '');
                        $approvalId = (string) ($result['approvalId'] ?? '');
                        $executedAt = Dates::now();
                    }
                }
                $action = new SkywriterHealingActionDTO(
                    id: Ids::new('swhealact'), tenantId: $ctx->tenant->id,
                    policyId: $policy->id, policyName: $policy->name,
                    resourceType: (string) $candidate['resourceType'], resourceId: (string) $candidate['resourceId'],
                    resourceName: (string) ($candidate['resourceName'] ?? ''), siteId: (string) ($candidate['siteId'] ?? ''),
                    trigger: (string) $candidate['trigger'], action: $actionName, status: $status,
                    fingerprint: $fingerprint, reason: $reason,
                    attempts: in_array($status, ['suppressed', 'shadowed', 'observed'], true) ? max(1, $priorAttempts) : $attempts,
                    planId: $planId, operationId: $operationId, approvalId: $approvalId, incidentId: $incidentId,
                    evaluationId: $evaluationId,
                    observedGeneration: max(0, (int) ($candidate['observedGeneration'] ?? 0)),
                    hostEpoch: max(0, (int) ($candidate['hostEpoch'] ?? 0)),
                    cooldownUntil: $policy->cooldownSeconds > 0 ? Dates::addSeconds($now, $policy->cooldownSeconds) : '',
                    createdAt: $now, executedAt: $executedAt, updatedAt: Dates::now(),
                );
                $this->repo->saveHealingAction($action, $maxStored);
                $view = $this->actionView($ctx, $action);
                $actions[] = $view;
                $summaryKey = match ($status) {
                    'observed' => 'observed', 'shadowed' => 'shadowed', 'suppressed' => 'suppressed',
                    'proposed' => 'proposed', 'awaiting_approval' => 'awaitingApproval',
                    'executed' => 'executed', 'escalated' => 'escalated', default => 'failed',
                };
                $summary[$summaryKey]++;
                $eventType = match ($status) {
                    'suppressed' => 'healing.suppressed',
                    'executed' => 'healing.action_executed',
                    'escalated' => 'healing.escalated',
                    'failed' => 'healing.escalated',
                    default => 'healing.action_proposed',
                };
                $this->publish($ctx, $eventType, $this->actionEventPayload($action), 'healing-action-' . $action->id);
            }
        }
        $evaluationPayload = [
            'evaluationId' => $evaluationId, 'automatic' => $automatic,
            'candidateCount' => count($candidates), 'actionCount' => count($actions),
            'summary' => $summary, 'killSwitch' => $killSwitch['enabled'],
            'siteId' => trim((string) ($input['siteId'] ?? '')),
        ];
        $this->publish($ctx, 'healing.evaluated', $evaluationPayload, 'healing-evaluated-' . $evaluationId);
        return [
            'evaluationId' => $evaluationId,
            'evaluatedAt' => $now,
            'candidateCount' => count($candidates),
            'actions' => $actions,
            'summary' => $summary,
            'killSwitch' => $killSwitch,
        ];
    }

    /** @param array<string, mixed> $candidate @return array<string, mixed> */
    private function executeAction(AuthContextDTO $ctx, SkywriterHealingPolicyDTO $policy, array $candidate, string $actionName, string $evaluationId): array
    {
        $resourceType = (string) $candidate['resourceType'];
        $resourceId = (string) $candidate['resourceId'];
        try {
            if ($resourceType === 'virtual_machine') {
                if ($actionName === 'auto_restart') {
                    $result = $this->skywriter->healingRestartVm($ctx, $resourceId, ['healingPolicyId' => $policy->id, 'healingEvaluationId' => $evaluationId]);
                } elseif ($actionName === 'recreate') {
                    $result = $this->skywriter->healingRecreateVm($ctx, $resourceId, ['healingPolicyId' => $policy->id, 'healingEvaluationId' => $evaluationId]);
                } elseif ($actionName === 'evacuate') {
                    $result = $this->skywriter->healingEvacuateVm($ctx, $resourceId, ['reason' => 'incident', 'healingPolicyId' => $policy->id, 'healingEvaluationId' => $evaluationId]);
                } else {
                    return ['status' => 'suppressed', 'reason' => 'unsupported_action'];
                }
                $operation = is_array($result['operation'] ?? null) ? $result['operation'] : [];
                return [
                    'status' => (string) ($operation['status'] ?? 'executed') === 'failed' ? 'failed' : 'executed',
                    'reason' => (string) ($operation['status'] ?? '') === 'failed' ? 'operation_failed' : 'action_executed',
                    'operationId' => (string) ($operation['id'] ?? ''),
                ];
            }
            if ($resourceType === 'host' && $actionName === 'evacuate') {
                $result = $this->skywriter->healingEvacuateHost($ctx, $resourceId, ['reason' => 'incident', 'healingPolicyId' => $policy->id, 'healingEvaluationId' => $evaluationId]);
                $plan = is_array($result['plan'] ?? null) ? $result['plan'] : [];
                return [
                    'status' => in_array((string) ($plan['status'] ?? ''), ['failed', 'cancelled'], true) ? 'failed' : 'executed',
                    'reason' => in_array((string) ($plan['status'] ?? ''), ['failed', 'cancelled'], true) ? 'plan_failed' : 'action_executed',
                    'planId' => (string) ($plan['id'] ?? ''),
                ];
            }
        } catch (HttpException $e) {
            if ($e->errorCode === 'approval_required') {
                return [
                    'status' => 'awaiting_approval', 'reason' => 'approval_required',
                    'operationId' => (string) ($e->details['operationId'] ?? ''),
                    'approvalId' => (string) ($e->details['approvalId'] ?? ''),
                ];
            }
            return ['status' => 'failed', 'reason' => $e->errorCode !== '' ? $e->errorCode : 'action_failed'];
        } catch (\Throwable) {
            return ['status' => 'failed', 'reason' => 'action_failed'];
        }
        return ['status' => 'suppressed', 'reason' => 'unsupported_action'];
    }

    /** @param array<string, mixed> $candidate */
    private function escalate(AuthContextDTO $ctx, SkywriterHealingPolicyDTO $policy, array $candidate, string $evaluationId): string
    {
        $incidentId = '';
        if ($policy->createIncident && $this->incidentCreator !== null) {
            try {
                $created = ($this->incidentCreator)($ctx, [
                    'title' => 'Skywriter healing escalation: ' . $policy->name,
                    'description' => 'Skywriter self-healing policy "' . $policy->name . '" matched ' . $candidate['trigger']
                        . ' on ' . $candidate['resourceType'] . ' ' . ($candidate['resourceName'] ?? $candidate['resourceId'])
                        . ' and requires operator attention.',
                    'category' => 'infrastructure',
                    'impact' => 'high',
                    'urgency' => 'high',
                    'channel' => 'monitoring',
                    'requesterName' => 'Skywriter self-healing',
                    'requesterEmail' => 'skywriter-healing@northwind.example',
                ]);
                $incidentId = (string) ($created['id'] ?? '');
            } catch (\Throwable) {
                $incidentId = '';
            }
        }
        if ($policy->escalationTargetType === 'user' && $policy->escalationTargetId !== '' && $this->notifications !== null) {
            try {
                $this->notifications->notifyUser($ctx->tenant->id, $policy->escalationTargetId, [
                    'type' => 'skywriter_healing_escalation',
                    'appId' => 'skywriter',
                    'entityType' => (string) $candidate['resourceType'],
                    'entityId' => (string) $candidate['resourceId'],
                    'reference' => $policy->name,
                    'title' => 'Skywriter healing escalation',
                    'body' => $policy->name . ' triggered ' . $candidate['trigger'] . ' on ' . ($candidate['resourceName'] ?? $candidate['resourceId']) . '.',
                ]);
            } catch (\Throwable) {
            }
        }
        return $incidentId;
    }

    /** @return array<string, mixed> */
    private function actionEventPayload(SkywriterHealingActionDTO $action): array
    {
        return [
            'actionId' => $action->id, 'policyId' => $action->policyId, 'policyName' => $action->policyName,
            'resourceType' => $action->resourceType, 'resourceId' => $action->resourceId,
            'resourceName' => $action->resourceName, 'siteId' => $action->siteId,
            'trigger' => $action->trigger, 'action' => $action->action, 'status' => $action->status,
            'reason' => $action->reason, 'attempts' => $action->attempts,
            'planId' => $action->planId, 'operationId' => $action->operationId,
            'approvalId' => $action->approvalId, 'incidentId' => $action->incidentId,
            'evaluationId' => $action->evaluationId, 'observedGeneration' => $action->observedGeneration,
            'hostEpoch' => $action->hostEpoch,
        ];
    }
}
