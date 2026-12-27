<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterAlertDTO;
use TinyTickets\Dto\SkywriterAlertRuleDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Bounded observability, alert lifecycle and capacity-health projection.
 * Core evaluates data-driven rules over existing desired/observed records,
 * heartbeats, recovery/plan/rollout metadata and stores only bounded alert
 * projections; it never stores raw high-frequency metrics or runs PromQL.
 */
final class SkywriterObservabilityService
{
    public const JOB_TYPE = 'skywriter_health_scan';

    private ?JobService $jobs = null;

    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly bool $readOnly = false,
        private readonly ?UserNotificationService $notifications = null,
        private readonly ?\Closure $projectExists = null,
        private readonly ?\Closure $tenantById = null,
        private readonly ?\Closure $roleUserIds = null,
        private readonly ?\Closure $incidentCreator = null,
        private readonly ?\Closure $taskCreator = null,
        private readonly ?\Closure $assetRepositoryProvider = null,
    ) {
    }

    public function setJobService(JobService $jobs): void
    {
        $this->jobs = $jobs;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function configIds(string $key, array $fallback = []): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : (is_string($row) ? $row : '');
            if ($id !== '' && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out === [] ? $fallback : $out;
    }

    /** @return array<string, string> */
    private function labelMap(string $key): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && ($row['id'] ?? '') !== '') $out[(string) $row['id']] = (string) ($row['label'] ?? $row['id']);
        }
        return $out;
    }

    private function labelFor(string $key, string $id): string
    {
        $map = $this->labelMap($key);
        return $map[$id] ?? ucfirst(str_replace('_', ' ', $id));
    }

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['observability'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) throw HttpException::forbidden('This deployment is read-only. Skywriter alert and health records cannot be changed.', 'read_only');
    }

    private function assertControlPlane(AuthContextDTO $ctx): void
    {
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    /** @param array<string, mixed> $object */
    private function assertCan(AuthContextDTO $ctx, string $objectType, string $operation, array $object): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' this Skywriter observability resource.');
        }
    }

    /** @param array<string, mixed> $object @return array<string, mixed> */
    private function access(AuthContextDTO $ctx, string $objectType, array $object): array
    {
        return $this->authorization->accessMap($ctx, $objectType, $object);
    }

    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function ruleObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'alert-rules'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['siteId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function alertObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'alerts'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['siteId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'scopes' => $this->config()['alertScopes'] ?? [],
            'comparators' => $this->config()['alertComparators'] ?? [],
            'metrics' => $this->config()['alertMetrics'] ?? [],
            'severities' => $this->config()['alertSeverities'] ?? [],
            'statuses' => $this->config()['alertStatuses'] ?? [],
            'limits' => $this->limits(),
        ];
    }

    /** @return array<string, bool> */
    private function rulePermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'alert-rules', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'scopeId' => '', 'siteId' => ''];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_alert_rule', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_alert_rule', 'manage', $base),
            'canEvaluate' => $this->authorization->can($ctx, 'skywriter_health', 'evaluate', ['id' => 'health', 'tenantId' => $ctx->tenant->id]),
            'canScan' => $this->authorization->can($ctx, 'skywriter_health', 'scan', ['id' => 'health', 'tenantId' => $ctx->tenant->id]),
        ];
    }

    /** @return array<string, bool> */
    private function alertPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'alerts', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'scopeId' => '', 'siteId' => ''];
        return [
            'canAcknowledge' => $this->authorization->can($ctx, 'skywriter_alert', 'acknowledge', $base),
            'canResolve' => $this->authorization->can($ctx, 'skywriter_alert', 'resolve', $base),
            'canSuppress' => $this->authorization->can($ctx, 'skywriter_alert', 'suppress', $base),
        ];
    }

    /** @return array{scope:string,scopeId:string,siteId:string} */
    private function resolveScope(AuthContextDTO $ctx, string $scope, string $scopeId, string $siteId, array &$errors): array
    {
        $allowed = $this->configIds('alertScopes', SkywriterAlertRuleDTO::SCOPES);
        if (!in_array($scope, $allowed, true)) {
            $errors['scope'] = 'Select a valid alert rule scope.';
            return ['scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId];
        }
        $scopeId = trim($scopeId); $siteId = trim($siteId);
        if ($scope === 'platform') {
            if ($scopeId !== '' && $this->repo->findSite($scopeId) === null) $errors['scopeId'] = 'Select an existing Skywriter site or leave blank.';
            if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
            return ['scope' => 'platform', 'scopeId' => '', 'siteId' => $siteId];
        }
        if ($scope === 'site') {
            $site = $scopeId !== '' ? $scopeId : $siteId;
            if ($site === '' || $this->repo->findSite($site) === null) {
                $errors[$scopeId === '' && $siteId !== '' ? 'siteId' : 'scopeId'] = 'Choose an existing Skywriter site.';
                return ['scope' => 'site', 'scopeId' => $site, 'siteId' => $site];
            }
            if ($siteId !== '' && $siteId !== $site) $errors['siteId'] = 'The site must match the site scope.';
            return ['scope' => 'site', 'scopeId' => $site, 'siteId' => $site];
        }
        if ($scope === 'tenant') {
            if ($scopeId !== '' && $scopeId !== $ctx->tenant->id) $errors['scopeId'] = 'Tenant-scoped rules apply to the active tenant only.';
            if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
            return ['scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId];
        }
        if ($scopeId === '') $errors['scopeId'] = 'Enter the project identifier for a project-scoped rule.';
        elseif ($this->projectExists !== null && !($this->projectExists)($ctx->tenant->id, $scopeId)) $errors['scopeId'] = 'Choose an existing project in the active tenant.';
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
        return ['scope' => 'project', 'scopeId' => $scopeId, 'siteId' => $siteId];
    }

    private function bool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) return $value;
        if (is_int($value)) return $value !== 0;
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) return true;
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) return false;
        }
        return $default;
    }

    /** @return string[] */
    private function normalizeList(mixed $raw): array
    {
        if (is_string($raw)) $raw = array_map('trim', explode(',', $raw));
        $out = [];
        foreach ((is_array($raw) ? $raw : []) as $item) {
            if (!is_scalar($item)) continue;
            $value = trim((string) $item);
            if ($value !== '' && !in_array($value, $out, true)) $out[] = $value;
        }
        return $out;
    }

    // ---------------------------------------------------------------- alert rules

    /** @return array<string, mixed> */
    private function ruleView(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule): array
    {
        $raw = $rule->toArray();
        $raw['scopeLabel'] = $this->labelFor('alertScopes', $rule->scope);
        $raw['metricLabel'] = $this->labelFor('alertMetrics', $rule->metric);
        $raw['comparatorLabel'] = $this->labelFor('alertComparators', $rule->comparator);
        $raw['severityLabel'] = $this->labelFor('alertSeverities', $rule->severity);
        $raw['siteName'] = $rule->siteId !== '' ? ($this->repo->findSite($rule->siteId)?->name ?? $rule->siteId) : '';
        $raw['access'] = $this->access($ctx, 'skywriter_alert_rule', $this->ruleObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    public function listAlertRules(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $scope = trim((string) ($filters['scope'] ?? ''));
        $metric = trim((string) ($filters['metric'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformAlertRules(), $this->repo->alertRulesForTenant($ctx->tenant->id)) as $rule) {
            if ($scope !== '' && $rule->scope !== $scope) continue;
            if ($metric !== '' && $rule->metric !== $metric) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$rule->id, $rule->name, $rule->metric, $rule->severity, $rule->scope])), $search)) continue;
            $rows[] = $this->ruleView($ctx, $rule);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['scope' => $scope, 'metric' => $metric, 'search' => $search], 'permissions' => $this->rulePermissions($ctx), 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showAlertRule(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->ruleView($ctx, $this->findAlertRuleOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createAlertRule(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $scopeRequest = trim((string) ($input['scope'] ?? 'tenant'));
        $this->assertCan($ctx, 'skywriter_alert_rule', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => $scopeRequest, 'scopeId' => trim((string) ($input['scopeId'] ?? '')), 'siteId' => trim((string) ($input['siteId'] ?? ''))]);
        $errors = [];
        $rule = $this->validateAlertRuleInput($ctx, $input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $platform = in_array($rule->scope, ['platform', 'site'], true);
        $limitKey = $platform ? 'maxPlatformRules' : 'maxRulesPerTenant';
        $count = $platform ? count($this->repo->platformAlertRules()) : count($this->repo->alertRulesForTenant($ctx->tenant->id));
        if ($count >= max(1, (int) ($this->limits()[$limitKey] ?? 50))) throw HttpException::conflict('The Skywriter alert rule limit has been reached.', 'alert_rule_limit_exceeded');
        $now = Dates::now();
        $rule->id = Ids::new('swar');
        $rule->createdBy = $ctx->actorId() ?? $ctx->actorName(); $rule->updatedBy = $rule->createdBy;
        $rule->createdAt = $now; $rule->updatedAt = $now;
        $this->saveAlertRuleByScope($rule);
        $this->publish($ctx, 'alert_rule.created', $this->ruleEventPayload($rule), 'alert-rule-created-' . $rule->id);
        return $this->ruleView($ctx, $rule);
    }

    /** @return array<string, mixed> */
    public function updateAlertRule(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $existing = $this->findAlertRuleOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_alert_rule', 'update', $this->ruleObject($existing->toArray()));
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $rule = $this->validateAlertRuleInput($ctx, $merged, $errors, $existing);
        if ($errors !== []) throw HttpException::validation($errors);
        if ($existing->scope !== $rule->scope) throw HttpException::validation(['scope' => 'Create a new alert rule to change its scope.']);
        $rule->id = $existing->id; $rule->tenantId = $existing->tenantId;
        $rule->createdBy = $existing->createdBy; $rule->createdAt = $existing->createdAt;
        $rule->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $rule->updatedAt = Dates::now();
        $this->saveAlertRuleByScope($rule);
        $this->publish($ctx, 'alert_rule.updated', $this->ruleEventPayload($rule), 'alert-rule-updated-' . $rule->id . '-' . $rule->updatedAt);
        return $this->ruleView($ctx, $rule);
    }

    /** @return array<string, mixed> */
    public function deleteAlertRule(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $rule = $this->findAlertRuleOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_alert_rule', 'delete', $this->ruleObject($rule->toArray()));
        if (in_array($rule->scope, ['platform', 'site'], true)) $this->repo->deletePlatformAlertRule($rule->id);
        else $this->repo->deleteAlertRule($ctx->tenant->id, $rule->id);
        $this->publish($ctx, 'alert_rule.deleted', $this->ruleEventPayload($rule), 'alert-rule-deleted-' . $rule->id . '-' . Dates::now());
        return ['id' => $rule->id, 'deleted' => true];
    }

    /** @param array<string, string> $errors */
    private function validateAlertRuleInput(AuthContextDTO $ctx, array $input, array &$errors, ?SkywriterAlertRuleDTO $existing = null): SkywriterAlertRuleDTO
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $resolved = $this->resolveScope($ctx, trim((string) ($input['scope'] ?? 'tenant')), (string) ($input['scopeId'] ?? ''), (string) ($input['siteId'] ?? ''), $errors);
        $metric = trim((string) ($input['metric'] ?? 'host_not_ready'));
        if (!in_array($metric, $this->configIds('alertMetrics'), true)) $errors['metric'] = 'Select a valid alert metric.';
        $comparator = trim((string) ($input['comparator'] ?? 'gte'));
        if (!in_array($comparator, $this->configIds('alertComparators'), true)) $errors['comparator'] = 'Select a valid alert comparator.';
        $thresholdRaw = $input['threshold'] ?? 1;
        if (!is_numeric($thresholdRaw) || !is_finite((float) $thresholdRaw) || (float) $thresholdRaw < -1000000000 || (float) $thresholdRaw > 1000000000) $errors['threshold'] = 'Threshold must be a finite number.';
        $maxDuration = max(0, min(86400, (int) ($this->limits()['maxDurationSeconds'] ?? 86400)));
        $durationRaw = $input['durationSeconds'] ?? 0;
        if (!is_numeric($durationRaw) || (int) $durationRaw != $durationRaw || (int) $durationRaw < 0 || (int) $durationRaw > $maxDuration) $errors['durationSeconds'] = 'Duration must be between 0 and ' . $maxDuration . ' seconds.';
        $severity = trim((string) ($input['severity'] ?? 'warning'));
        if (!in_array($severity, $this->configIds('alertSeverities'), true)) $errors['severity'] = 'Select a valid alert severity.';
        $roles = $this->normalizeList($input['notificationRoles'] ?? []);
        $maxRoles = max(1, min(20, (int) ($this->limits()['maxNotificationRoles'] ?? 10)));
        if (count($roles) > $maxRoles) $errors['notificationRoles'] = 'Select at most ' . $maxRoles . ' notification roles.';
        foreach ($roles as $role) {
            if (preg_match('/^[A-Za-z0-9:_.-]{1,100}$/', $role) !== 1) { $errors['notificationRoles'] = 'Notification roles must be valid role identifiers.'; break; }
        }
        $now = Dates::now();
        return new SkywriterAlertRuleDTO(
            id: $existing?->id ?? '', tenantId: in_array($resolved['scope'], ['platform', 'site'], true) ? '' : $ctx->tenant->id,
            name: $name, description: $description, scope: $resolved['scope'], scopeId: $resolved['scopeId'],
            siteId: $resolved['siteId'], metric: $metric, comparator: $comparator,
            threshold: (float) $thresholdRaw, durationSeconds: max(0, (int) $durationRaw), severity: $severity,
            enabled: $this->bool($input['enabled'] ?? true, true),
            suppressDuringMaintenance: $this->bool($input['suppressDuringMaintenance'] ?? true, true),
            createIncident: $this->bool($input['createIncident'] ?? false, false),
            createTask: $this->bool($input['createTask'] ?? false, false), notificationRoles: $roles,
            createdBy: $existing?->createdBy ?? '', updatedBy: $existing?->updatedBy ?? '',
            createdAt: $existing?->createdAt ?? $now, updatedAt: $now,
        );
    }

    private function saveAlertRuleByScope(SkywriterAlertRuleDTO $rule): void
    {
        if (in_array($rule->scope, ['platform', 'site'], true)) $this->repo->savePlatformAlertRule($rule);
        else $this->repo->saveAlertRule($rule);
    }

    private function findAlertRule(AuthContextDTO $ctx, string $id): ?SkywriterAlertRuleDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformAlertRule($id) ?? $this->repo->findAlertRule($ctx->tenant->id, $id);
    }

    private function findAlertRuleOrFail(AuthContextDTO $ctx, string $id): SkywriterAlertRuleDTO
    {
        $rule = $this->findAlertRule($ctx, $id);
        if ($rule === null) throw HttpException::notFound('Skywriter alert rule not found.', 'skywriter_alert_rule_not_found');
        return $rule;
    }

    /** @return array<string, mixed> */
    private function ruleEventPayload(SkywriterAlertRuleDTO $rule): array
    {
        return ['ruleId' => $rule->id, 'ruleName' => $rule->name, 'scope' => $rule->scope, 'scopeId' => $rule->scopeId, 'siteId' => $rule->siteId, 'metric' => $rule->metric, 'comparator' => $rule->comparator, 'threshold' => $rule->threshold, 'durationSeconds' => $rule->durationSeconds, 'severity' => $rule->severity, 'enabled' => $rule->enabled];
    }

    // ---------------------------------------------------------------- alerts

    /** @return array<string, mixed> */
    private function alertView(AuthContextDTO $ctx, SkywriterAlertDTO $alert): array
    {
        $raw = $alert->toArray();
        $display = $this->skywriter->resourceDisplay($ctx, $alert->resourceType, $alert->resourceId, $alert->siteId);
        if ($raw['resourceName'] === '') {
            $raw['resourceName'] = $display['resourceName'];
        }
        $raw['resourceTypeLabel'] = $display['resourceTypeLabel'];
        $raw['statusLabel'] = $this->labelFor('alertStatuses', $alert->status);
        $raw['severityLabel'] = $this->labelFor('alertSeverities', $alert->severity);
        $raw['metricLabel'] = $this->labelFor('alertMetrics', $alert->metric);
        $raw['comparatorLabel'] = $this->labelFor('alertComparators', $alert->comparator);
        $raw['scopeLabel'] = $this->labelFor('alertScopes', $alert->scope);
        $raw['siteName'] = $alert->siteId !== '' ? ($this->repo->findSite($alert->siteId)?->name ?? $alert->siteId) : $display['siteName'];
        $raw['suppressionActive'] = $alert->status === 'suppressed' && ($alert->suppressedUntil === '' || strtotime($alert->suppressedUntil) > time());
        $raw['access'] = $this->access($ctx, 'skywriter_alert', $this->alertObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    public function listAlerts(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $status = trim((string) ($filters['status'] ?? ''));
        $severity = trim((string) ($filters['severity'] ?? ''));
        $metric = trim((string) ($filters['metric'] ?? ''));
        $ruleId = trim((string) ($filters['ruleId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformAlerts(), $this->repo->alertsForTenant($ctx->tenant->id)) as $alert) {
            if ($status !== '' && $alert->status !== $status) continue;
            if ($severity !== '' && $alert->severity !== $severity) continue;
            if ($metric !== '' && $alert->metric !== $metric) continue;
            if ($ruleId !== '' && $alert->ruleId !== $ruleId) continue;
            if ($siteId !== '' && $alert->siteId !== $siteId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$alert->id, $alert->ruleName, $alert->metric, $alert->resourceType, $alert->resourceId, $alert->resourceName, $alert->summary, $alert->status])), $search)) continue;
            $rows[] = $this->alertView($ctx, $alert);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['status' => $status, 'severity' => $severity, 'metric' => $metric, 'ruleId' => $ruleId, 'siteId' => $siteId, 'search' => $search], 'permissions' => $this->alertPermissions($ctx), 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showAlert(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->alertView($ctx, $this->findAlertOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function acknowledgeAlert(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $alert = $this->findAlertOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_alert', 'acknowledge', $this->alertObject($alert->toArray()));
        if ($alert->status === 'resolved') throw HttpException::conflict('Resolved alerts cannot be acknowledged.', 'invalid_alert_status');
        if ($alert->status === 'acknowledged') return $this->alertView($ctx, $alert) + ['idempotentReplay' => true];
        $now = Dates::now();
        $alert->status = 'acknowledged'; $alert->acknowledgedAt = $now; $alert->acknowledgedBy = $ctx->actorId() ?? $ctx->actorName(); $alert->updatedAt = $now;
        $this->saveAlertByScope($alert);
        $this->publish($ctx, 'alert.acknowledged', $this->alertEventPayload($alert), 'alert-acknowledged-' . $alert->id);
        return $this->alertView($ctx, $alert);
    }

    /** @return array<string, mixed> */
    public function resolveAlert(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $alert = $this->findAlertOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_alert', 'resolve', $this->alertObject($alert->toArray()));
        if ($alert->status === 'resolved') return $this->alertView($ctx, $alert) + ['idempotentReplay' => true];
        $now = Dates::now();
        $alert->status = 'resolved'; $alert->resolvedAt = $now; $alert->updatedAt = $now;
        $alert->resolutionReason = trim((string) ($input['reason'] ?? 'resolved_by_operator')) ?: 'resolved_by_operator';
        $alert->suppressedUntil = ''; $alert->suppressionReason = '';
        $this->saveAlertByScope($alert);
        $this->publish($ctx, 'alert.resolved', $this->alertEventPayload($alert) + ['resolutionReason' => $alert->resolutionReason], 'alert-resolved-' . $alert->id . '-' . $now);
        return $this->alertView($ctx, $alert);
    }

    /** @return array<string, mixed> */
    public function suppressAlert(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $alert = $this->findAlertOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_alert', 'suppress', $this->alertObject($alert->toArray()));
        if ($alert->status === 'resolved') throw HttpException::conflict('Resolved alerts cannot be suppressed.', 'invalid_alert_status');
        $now = Dates::now();
        $until = trim((string) ($input['until'] ?? ''));
        $duration = (int) ($input['durationSeconds'] ?? 0);
        $max = max(60, min(604800, (int) ($this->limits()['maxSuppressSeconds'] ?? 604800)));
        $default = max(60, min($max, (int) ($this->limits()['defaultSuppressSeconds'] ?? 3600)));
        if ($until !== '') {
            $ts = strtotime($until);
            if ($ts === false || $ts <= time()) throw HttpException::validation(['until' => 'Enter a future ISO date/time for the suppression.']);
            $until = Dates::normalize($until);
        } else {
            if ($duration <= 0) $duration = $default;
            if ($duration < 60 || $duration > $max) throw HttpException::validation(['durationSeconds' => 'Suppression duration must be between 60 and ' . $max . ' seconds.']);
            $until = Dates::addSeconds($now, $duration);
        }
        $alert->status = 'suppressed'; $alert->suppressedAt = $now; $alert->suppressedBy = $ctx->actorId() ?? $ctx->actorName();
        $alert->suppressedUntil = $until; $alert->suppressionReason = trim((string) ($input['reason'] ?? 'operator_suppressed')) ?: 'operator_suppressed';
        $alert->updatedAt = $now;
        $this->saveAlertByScope($alert);
        $this->publish($ctx, 'alert.suppressed', $this->alertEventPayload($alert) + ['suppressedUntil' => $until, 'suppressionReason' => $alert->suppressionReason], 'alert-suppressed-' . $alert->id . '-' . $now);
        return $this->alertView($ctx, $alert);
    }

    private function findAlert(AuthContextDTO $ctx, string $id): ?SkywriterAlertDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformAlert($id) ?? $this->repo->findAlert($ctx->tenant->id, $id);
    }

    private function findAlertOrFail(AuthContextDTO $ctx, string $id): SkywriterAlertDTO
    {
        $alert = $this->findAlert($ctx, $id);
        if ($alert === null) throw HttpException::notFound('Skywriter alert not found.', 'skywriter_alert_not_found');
        return $alert;
    }

    private function saveAlertByScope(SkywriterAlertDTO $alert): void
    {
        if (in_array($alert->scope, ['platform', 'site'], true)) $this->repo->savePlatformAlert($alert, max(1, (int) ($this->limits()['maxPlatformAlerts'] ?? 500)));
        else $this->repo->saveAlert($alert, max(1, (int) ($this->limits()['maxAlertsPerTenant'] ?? 1000)));
    }

    private function findAlertByDedupe(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule, string $dedupeKey): ?SkywriterAlertDTO
    {
        $rows = in_array($rule->scope, ['platform', 'site'], true) ? $this->repo->platformAlerts() : $this->repo->alertsForTenant($ctx->tenant->id);
        foreach ($rows as $row) {
            if ($row->dedupeKey === $dedupeKey) return $row;
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function alertEventPayload(SkywriterAlertDTO $alert): array
    {
        return ['alertId' => $alert->id, 'ruleId' => $alert->ruleId, 'ruleName' => $alert->ruleName, 'scope' => $alert->scope, 'scopeId' => $alert->scopeId, 'siteId' => $alert->siteId, 'resourceType' => $alert->resourceType, 'resourceId' => $alert->resourceId, 'resourceName' => $alert->resourceName, 'metric' => $alert->metric, 'value' => $alert->value, 'threshold' => $alert->threshold, 'comparator' => $alert->comparator, 'severity' => $alert->severity, 'status' => $alert->status, 'summary' => $alert->summary, 'incidentId' => $alert->incidentId, 'taskId' => $alert->taskId, 'planId' => $alert->planId, 'ciId' => $alert->ciId, 'serviceId' => $alert->serviceId];
    }

    // ---------------------------------------------------------------- evaluation

    /** @return array<string, mixed> */
    public function evaluate(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlane($ctx);
        $this->assertCan($ctx, 'skywriter_health', 'evaluate', ['id' => 'health', 'tenantId' => $ctx->tenant->id]);
        return $this->evaluateInternal($ctx, $input, false);
    }

    /** @return array<string, mixed> */
    public function evaluateFromCallback(AuthContextDTO $ctx, string $resourceType = '', string $resourceId = '', string $siteId = ''): array
    {
        try {
            return $this->evaluateInternal($ctx, ['source' => 'callback', 'resourceType' => $resourceType, 'resourceId' => $resourceId, 'siteId' => $siteId], true);
        } catch (\Throwable) {
            return ['evaluatedRules' => 0, 'opened' => 0, 'updated' => 0, 'resolved' => 0, 'pending' => 0, 'suppressed' => 0, 'errors' => 1];
        }
    }

    /** @return array<string, mixed> */
    public function evaluateFromJob(string $tenantId, array $payload = []): array
    {
        $tenant = $this->tenantById !== null ? ($this->tenantById)($tenantId) : null;
        if ($tenant === null) throw new \InvalidArgumentException('skywriter_health_scan tenant not found.');
        $ctx = new AuthContextDTO(
            user: null, tenant: $tenant, permissions: [], tokenAbilities: ['*'],
            actorType: 'app', actorLabel: 'skywriter-health-scan', actorless: true,
        );
        return $this->evaluateInternal($ctx, ['source' => 'job'] + $payload, true);
    }

    /** @return array<string, mixed> */
    public function queueHealthScan(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->assertCan($ctx, 'skywriter_health', 'scan', ['id' => 'health', 'tenantId' => $ctx->tenant->id]);
        if ($this->jobs === null) throw new HttpException(503, 'job_service_unavailable', 'The job service is not available.');
        $key = trim((string) ($input['idempotencyKey'] ?? ''));
        $job = $this->jobs->enqueueJob(self::JOB_TYPE, ['requestedBy' => $ctx->actorId() ?? '', 'source' => 'manual'], $ctx->tenant->id, $key !== '' ? $key : null, ['maxAttempts' => 3]);
        return ['queued' => true, 'job' => ['id' => $job->id, 'type' => $job->type, 'status' => $job->status, 'tenantId' => $job->tenantId, 'createdAt' => $job->createdAt]];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function evaluateInternal(AuthContextDTO $ctx, array $input = [], bool $internal = false): array
    {
        $rules = array_merge($this->repo->platformAlertRules(), $this->repo->alertRulesForTenant($ctx->tenant->id));
        $maxScan = max(1, min(500, (int) ($this->limits()['maxScanRules'] ?? 200)));
        $ruleIdFilter = trim((string) ($input['ruleId'] ?? ''));
        $summary = ['evaluatedRules' => 0, 'opened' => 0, 'updated' => 0, 'resolved' => 0, 'pending' => 0, 'suppressed' => 0, 'escalated' => 0, 'source' => (string) ($input['source'] ?? ($internal ? 'internal' : 'manual'))];
        $processed = 0;
        foreach ($rules as $rule) {
            if ($processed >= $maxScan) break;
            $processed++;
            if ($ruleIdFilter !== '' && $rule->id !== $ruleIdFilter) continue;
            if (!$rule->enabled) {
                $summary['resolved'] += $this->resolveAlertsForDisabledRule($ctx, $rule);
                continue;
            }
            $summary['evaluatedRules']++;
            $candidates = $this->candidatesForRule($ctx, $rule);
            $seen = [];
            foreach ($candidates as $candidate) {
                $dedupeKey = hash('sha256', $rule->id . '|' . $candidate['resourceType'] . '|' . $candidate['resourceId'] . '|' . $rule->metric);
                $seen[$dedupeKey] = true;
                $condition = $this->compare((float) $candidate['value'], $rule->comparator, $rule->threshold);
                $existing = $this->findAlertByDedupe($ctx, $rule, $dedupeKey);
                if (!$condition) {
                    if ($existing !== null && $existing->status !== 'resolved') {
                        $this->autoResolveAlert($ctx, $existing, 'condition_cleared');
                        $summary['resolved']++;
                    }
                    continue;
                }
                $now = Dates::now();
                $maintenance = (bool) ($candidate['maintenance'] ?? false);
                $suppressedByMaintenance = $maintenance && $rule->suppressDuringMaintenance;
                $alert = $existing;
                $isNew = false;
                if ($alert === null) {
                    $isNew = true;
                    $alert = new SkywriterAlertDTO(
                        id: Ids::new('swal'), tenantId: in_array($rule->scope, ['platform', 'site'], true) ? '' : $ctx->tenant->id,
                        ruleId: $rule->id, ruleName: $rule->name, scope: $rule->scope, scopeId: $rule->scopeId,
                        siteId: (string) ($candidate['siteId'] ?? $rule->siteId), resourceType: $candidate['resourceType'],
                        resourceId: $candidate['resourceId'], resourceName: $candidate['resourceName'], metric: $rule->metric,
                        value: (float) $candidate['value'], threshold: $rule->threshold, comparator: $rule->comparator,
                        severity: $rule->severity, status: 'pending', dedupeKey: $dedupeKey,
                        summary: $this->summaryForCandidate($rule, $candidate), details: $candidate['details'] ?? [],
                        firstSeen: $now, lastSeen: $now, ciId: (string) ($candidate['ciId'] ?? ''),
                        serviceId: (string) ($candidate['serviceId'] ?? ''),
                        planId: (string) ($candidate['planId'] ?? ''), createdAt: $now, updatedAt: $now,
                    );
                    if ($rule->durationSeconds <= 0) {
                        if ($suppressedByMaintenance) {
                            $alert->status = 'suppressed'; $alert->suppressedAt = $now; $alert->suppressionReason = 'maintenance_window';
                            $summary['suppressed']++;
                        } else {
                            $alert->status = 'open'; $alert->openedAt = $now;
                            $summary['opened']++;
                        }
                    } else {
                        $summary['pending']++;
                    }
                    $this->saveAlertByScope($alert);
                    if ($alert->status === 'open') $summary['escalated'] += $this->onAlertOpened($ctx, $rule, $alert);
                    elseif ($alert->status === 'suppressed') $this->publish($ctx, 'alert.suppressed', $this->alertEventPayload($alert) + ['suppressionReason' => 'maintenance_window'], 'alert-suppressed-' . $alert->id . '-' . $now);
                } else {
                    $previousStatus = $alert->status;
                    $alert->lastSeen = $now; $alert->updatedAt = $now; $alert->value = (float) $candidate['value'];
                    $alert->threshold = $rule->threshold; $alert->comparator = $rule->comparator; $alert->severity = $rule->severity;
                    $alert->summary = $this->summaryForCandidate($rule, $candidate); $alert->details = $candidate['details'] ?? [];
                    $alert->ruleName = $rule->name; $alert->resourceName = $candidate['resourceName'];
                    $alert->ciId = (string) ($candidate['ciId'] ?? $alert->ciId); $alert->serviceId = (string) ($candidate['serviceId'] ?? $alert->serviceId);
                    $alert->planId = (string) ($candidate['planId'] ?? $alert->planId);
                    if ($previousStatus === 'resolved') {
                        $alert->status = 'pending'; $alert->firstSeen = $now; $alert->openedAt = ''; $alert->resolvedAt = ''; $alert->resolutionReason = '';
                        $alert->acknowledgedAt = ''; $alert->acknowledgedBy = ''; $alert->suppressedAt = ''; $alert->suppressionReason = ''; $alert->suppressedUntil = '';
                        if ($rule->durationSeconds <= 0) {
                            if ($suppressedByMaintenance) {
                                $alert->status = 'suppressed'; $alert->suppressedAt = $now; $alert->suppressionReason = 'maintenance_window'; $summary['suppressed']++;
                            } else {
                                $alert->status = 'open'; $alert->openedAt = $now; $summary['opened']++;
                            }
                        } else { $summary['pending']++; }
                        $this->saveAlertByScope($alert);
                        if ($alert->status === 'open') $summary['escalated'] += $this->onAlertOpened($ctx, $rule, $alert);
                    } elseif ($previousStatus === 'pending') {
                        $elapsed = max(0, time() - (int) (strtotime($alert->firstSeen) ?: time()));
                        if ($elapsed >= $rule->durationSeconds) {
                            if ($suppressedByMaintenance) {
                                $alert->status = 'suppressed'; $alert->suppressedAt = $now; $alert->suppressionReason = 'maintenance_window'; $summary['suppressed']++;
                            } else {
                                $alert->status = 'open'; $alert->openedAt = $now; $summary['opened']++;
                            }
                            $this->saveAlertByScope($alert);
                            if ($alert->status === 'open') $summary['escalated'] += $this->onAlertOpened($ctx, $rule, $alert);
                        } else {
                            $summary['pending']++; $this->saveAlertByScope($alert);
                        }
                    } elseif ($previousStatus === 'suppressed') {
                        $expired = $alert->suppressedUntil !== '' && (int) (strtotime($alert->suppressedUntil) ?: PHP_INT_MAX) <= time();
                        $maintenanceCleared = $alert->suppressionReason === 'maintenance_window' && !$maintenance;
                        if ($expired || $maintenanceCleared) {
                            if ($suppressedByMaintenance) {
                                $alert->suppressionReason = 'maintenance_window'; $alert->suppressedAt = $now; $alert->suppressedUntil = '';
                                $summary['suppressed']++;
                            } else {
                                $alert->status = 'open'; $alert->openedAt = $now; $alert->suppressedAt = ''; $alert->suppressedBy = '';
                                $alert->suppressedUntil = ''; $alert->suppressionReason = ''; $summary['opened']++;
                                $this->saveAlertByScope($alert);
                                $summary['escalated'] += $this->onAlertOpened($ctx, $rule, $alert);
                                continue;
                            }
                        } else {
                            $summary['updated']++;
                        }
                        $this->saveAlertByScope($alert);
                    } elseif ($previousStatus === 'open' && $suppressedByMaintenance) {
                        $alert->status = 'suppressed'; $alert->suppressedAt = $now; $alert->suppressedBy = 'system';
                        $alert->suppressedUntil = ''; $alert->suppressionReason = 'maintenance_window';
                        $this->saveAlertByScope($alert);
                        $this->publish($ctx, 'alert.suppressed', $this->alertEventPayload($alert) + ['suppressionReason' => 'maintenance_window'], 'alert-suppressed-' . $alert->id . '-' . $now);
                        $summary['suppressed']++;
                    } else {
                        $summary['updated']++; $this->saveAlertByScope($alert);
                    }
                }
            }
            // Resolve active alerts for candidates that disappeared entirely.
            $activeRows = in_array($rule->scope, ['platform', 'site'], true) ? $this->repo->platformAlerts() : $this->repo->alertsForTenant($ctx->tenant->id);
            foreach ($activeRows as $row) {
                if ($row->ruleId === $rule->id && $row->status !== 'resolved' && !isset($seen[$row->dedupeKey])) {
                    $this->autoResolveAlert($ctx, $row, 'condition_cleared');
                    $summary['resolved']++;
                }
            }
        }
        $health = $this->healthProjection($ctx);
        $summary['health'] = ['status' => $health['status'], 'summary' => $health['summary']];
        return $summary;
    }

    private function resolveAlertsForDisabledRule(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule): int
    {
        $count = 0;
        $rows = in_array($rule->scope, ['platform', 'site'], true) ? $this->repo->platformAlerts() : $this->repo->alertsForTenant($ctx->tenant->id);
        foreach ($rows as $row) {
            if ($row->ruleId === $rule->id && $row->status !== 'resolved') {
                $this->autoResolveAlert($ctx, $row, 'rule_disabled');
                $count++;
            }
        }
        return $count;
    }

    private function autoResolveAlert(AuthContextDTO $ctx, SkywriterAlertDTO $alert, string $reason): void
    {
        $now = Dates::now();
        $alert->status = 'resolved'; $alert->resolvedAt = $now; $alert->updatedAt = $now;
        $alert->resolutionReason = $reason; $alert->suppressedUntil = ''; $alert->suppressionReason = '';
        $this->saveAlertByScope($alert);
        $this->publish($ctx, 'alert.resolved', $this->alertEventPayload($alert) + ['resolutionReason' => $reason], 'alert-resolved-' . $alert->id . '-' . $now);
    }

    /** @return int escalation count */
    private function onAlertOpened(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule, SkywriterAlertDTO $alert): int
    {
        $now = Dates::now();
        $this->saveAlertByScope($alert);
        $this->publish($ctx, 'alert.opened', $this->alertEventPayload($alert), 'alert-opened-' . $alert->id . '-' . $alert->openedAt);
        $escalated = 0;
        if ($rule->severity === 'critical') {
            $this->publish($ctx, 'alert.escalated', $this->alertEventPayload($alert), 'alert-escalated-' . $alert->id . '-' . $alert->openedAt);
            $escalated = 1;
        }
        $this->notifyAlertRecipients($ctx, $rule, $alert);
        if ($ctx->user !== null && ($rule->createIncident || $rule->createTask)) {
            $this->projectIncidentAndTask($ctx, $rule, $alert);
        }
        return $escalated;
    }

    private function notifyAlertRecipients(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule, SkywriterAlertDTO $alert): void
    {
        if ($this->notifications === null || $rule->notificationRoles === []) return;
        $ids = $this->roleUserIds !== null ? ($this->roleUserIds)($ctx->tenant->id, $rule->notificationRoles) : [];
        foreach ((is_array($ids) ? $ids : []) as $userId) {
            if (!is_string($userId) || $userId === '') continue;
            try {
                $this->notifications->notifyUser($ctx->tenant->id, $userId, [
                    'type' => 'skywriter_alert_opened', 'appId' => 'skywriter', 'entityType' => 'skywriter_alert',
                    'entityId' => $alert->id, 'reference' => $alert->id,
                    'title' => 'Skywriter alert opened',
                    'body' => $alert->severity . ': ' . $alert->summary,
                ]);
            } catch (\Throwable) {
            }
        }
    }

    private function projectIncidentAndTask(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule, SkywriterAlertDTO $alert): void
    {
        if ($alert->incidentId === '' && $this->incidentCreator !== null) {
            try {
                $assetIds = [];
                if ($alert->ciId !== '' && $this->assetRepositoryProvider !== null) {
                    $repo = ($this->assetRepositoryProvider)();
                    if (is_object($repo) && method_exists($repo, 'find') && $repo->find($ctx->tenant->id, $alert->ciId) !== null) $assetIds[] = $alert->ciId;
                }
                $incident = ($this->incidentCreator)($ctx, [
                    'type' => 'incident',
                    'title' => mb_substr('Skywriter alert: ' . $rule->name . ($alert->resourceName !== '' ? ' - ' . $alert->resourceName : ''), 0, 180),
                    'description' => $alert->severity . ' alert from rule ' . $rule->name . ': ' . $alert->summary,
                    'requesterEmail' => $ctx->user?->email ?? '',
                    'requesterName' => $ctx->user?->name ?? $ctx->actorName(),
                    'channel' => 'portal',
                    'impact' => $rule->severity === 'critical' ? 'high' : ($rule->severity === 'warning' ? 'medium' : 'low'),
                    'urgency' => $rule->severity === 'critical' ? 'high' : ($rule->severity === 'warning' ? 'medium' : 'low'),
                    'assetIds' => $assetIds,
                ]);
                $incidentId = (string) ($incident['id'] ?? ($incident['ticket']['id'] ?? ''));
                if ($incidentId !== '') { $alert->incidentId = $incidentId; $alert->updatedAt = Dates::now(); $this->saveAlertByScope($alert); }
            } catch (\Throwable) {
            }
        }
        if ($rule->createTask && $alert->taskId === '' && $alert->incidentId !== '' && $this->taskCreator !== null) {
            try {
                $task = ($this->taskCreator)($ctx, [
                    'parentType' => 'ticket', 'parentId' => $alert->incidentId,
                    'title' => mb_substr('Investigate Skywriter alert: ' . $rule->name, 0, 180),
                    'description' => $alert->summary, 'status' => 'todo',
                ]);
                $taskId = (string) ($task['task']['id'] ?? ($task['id'] ?? ''));
                if ($taskId !== '') { $alert->taskId = $taskId; $alert->updatedAt = Dates::now(); $this->saveAlertByScope($alert); }
            } catch (\Throwable) {
            }
        }
    }

    private function compare(float $value, string $comparator, float $threshold): bool
    {
        return match ($comparator) {
            'gt' => $value > $threshold,
            'gte' => $value >= $threshold,
            'lt' => $value < $threshold,
            'lte' => $value <= $threshold,
            'eq' => abs($value - $threshold) < 0.0001,
            default => false,
        };
    }

    /** @param array<string, mixed> $candidate */
    private function summaryForCandidate(SkywriterAlertRuleDTO $rule, array $candidate): string
    {
        $metricLabel = $this->labelFor('alertMetrics', $rule->metric);
        $op = match ($rule->comparator) { 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'eq' => '=', default => $rule->comparator };
        $value = is_float($candidate['value']) && floor($candidate['value']) == $candidate['value'] ? (string) (int) $candidate['value'] : (string) round((float) $candidate['value'], 2);
        $threshold = floor($rule->threshold) == $rule->threshold ? (string) (int) $rule->threshold : (string) round($rule->threshold, 2);
        $resource = (string) ($candidate['resourceName'] ?? $candidate['resourceId'] ?? 'resource');
        return $resource . ': ' . $metricLabel . ' ' . $value . ' ' . $op . ' ' . $threshold;
    }

    /** @return array<int, array<string, mixed>> */
    private function candidatesForRule(AuthContextDTO $ctx, SkywriterAlertRuleDTO $rule): array
    {
        $metric = $rule->metric;
        $scope = $rule->scope;
        $siteFilter = $rule->siteId !== '' ? $rule->siteId : ($scope === 'site' ? $rule->scopeId : '');
        $tenantId = $ctx->tenant->id;
        $tenantRule = !in_array($scope, ['platform', 'site'], true);
        $rows = [];
        $add = function (string $type, string $id, string $name, string $siteId, float|int $value, array $details = [], string $ciId = '', bool $maintenance = false, string $planId = '') use (&$rows, $ctx): void {
            [$resolvedCi, $serviceId] = $this->resolveLinkage($ctx, $ciId);
            $rows[] = [
                'resourceType' => $type, 'resourceId' => $id, 'resourceName' => $name, 'siteId' => $siteId,
                'value' => (float) $value, 'details' => $details, 'ciId' => $resolvedCi, 'serviceId' => $serviceId,
                'maintenance' => $maintenance, 'planId' => $planId,
            ];
        };
        if ($metric === 'site_heartbeat_stale') {
            if ($tenantRule) return [];
            $cells = $this->repo->siteCells();
            $sitesWithCells = [];
            foreach ($cells as $cell) {
                if ($siteFilter !== '' && $cell->siteId !== $siteFilter) continue;
                $sitesWithCells[$cell->siteId] = true;
                $ts = $cell->lastHeartbeatAt ? strtotime($cell->lastHeartbeatAt) : false;
                $age = $ts === false ? 9999999 : max(0, time() - $ts);
                $site = $this->repo->findSite($cell->siteId);
                $maintenance = $site !== null && $site->status === 'maintenance';
                $add('site_cell', $cell->id, $cell->name, $cell->siteId, $age, ['lastHeartbeatAt' => $cell->lastHeartbeatAt, 'status' => $cell->status, 'siteId' => $cell->siteId], '', $maintenance);
            }
            foreach ($this->repo->sites() as $site) {
                if (isset($sitesWithCells[$site->id])) continue;
                if ($siteFilter !== '' && $site->id !== $siteFilter) continue;
                $ts = $site->lastObservedAt ? strtotime($site->lastObservedAt) : false;
                $age = $ts === false ? 9999999 : max(0, time() - $ts);
                $add('site', $site->id, $site->name, $site->id, $age, ['lastObservedAt' => $site->lastObservedAt, 'status' => $site->status], '', $site->status === 'maintenance');
            }
            return $rows;
        }
        if ($metric === 'host_not_ready') {
            if ($tenantRule) return [];
            foreach ($this->repo->hosts() as $host) {
                if ($siteFilter !== '' && $host->siteId !== $siteFilter) continue;
                $value = $host->state === 'ready' ? 0 : 1;
                $add('host', $host->id, $host->name, $host->siteId, $value, ['state' => $host->state, 'observedState' => $host->observedState, 'fenced' => $host->fenced, 'siteId' => $host->siteId], (string) ($host->ciId ?? ''), $host->state === 'maintenance' || $host->state === 'maintenance');
            }
            return $rows;
        }
        if ($metric === 'provider_unhealthy') {
            if ($tenantRule) return [];
            try {
                $health = $this->skywriter->providerHealth($ctx)['health'] ?? [];
                $status = (string) ($health['status'] ?? 'unknown');
                $message = (string) ($health['message'] ?? '');
                $value = $status === 'ok' ? 0 : 1;
                $add('provider', 'provider', 'Skywriter provider', $siteFilter, $value, ['status' => $status, 'message' => mb_substr($message, 0, 240)]);
            } catch (\Throwable) {
            }
            return $rows;
        }
        if ($metric === 'vm_failed') {
            foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
                if ($siteFilter !== '' && $vm->siteId !== $siteFilter) continue;
                if ($scope === 'project' && $rule->scopeId !== '' && (!isset($vm->projectId) || (string) $vm->projectId !== $rule->scopeId)) continue;
                $failed = in_array($vm->state, ['failed', 'error'], true) || in_array($vm->observedState, ['failed', 'error'], true) || ($vm->lastError ?? '') !== '';
                $add('virtual_machine', $vm->id, $vm->name, $vm->siteId, $failed ? 1 : 0, ['state' => $vm->state, 'observedState' => $vm->observedState, 'siteId' => $vm->siteId], (string) ($vm->ciId ?? ''), false, (string) ($vm->planId ?? ''));
            }
            return $rows;
        }
        if ($metric === 'quota_usage_percent') {
            foreach ($this->repo->quotasForTenant($tenantId) as $quota) {
                if ($siteFilter !== '' && (string) ($quota->siteId ?? '') !== '' && (string) $quota->siteId !== $siteFilter) continue;
                $usage = $this->quotaUsage($ctx, $quota->id, $quota->resourceType);
                $percent = $quota->limitValue > 0 ? ($usage / $quota->limitValue) * 100 : 0;
                $add('quota', $quota->id, $quota->name, (string) ($quota->siteId ?? ''), $percent, ['resourceType' => $quota->resourceType, 'currentUsage' => $usage, 'limitValue' => $quota->limitValue, 'unit' => $quota->resourceType, 'siteId' => (string) ($quota->siteId ?? '')], '', $quota->status !== 'active');
            }
            return $rows;
        }
        if ($metric === 'storage_pool_usage_percent') {
            $volumes = $this->repo->volumesForTenant($tenantId);
            foreach ($this->repo->storagePools() as $pool) {
                $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
                $poolSite = $cluster?->siteId ?? '';
                if ($siteFilter !== '' && $poolSite !== '' && $poolSite !== $siteFilter) continue;
                $allocated = 0;
                foreach ($volumes as $volume) if ($volume->storagePoolId === $pool->id) $allocated += $volume->sizeGiB;
                $percent = $pool->capacityGiB > 0 ? ($allocated / $pool->capacityGiB) * 100 : 0;
                $add('storage_pool', $pool->id, $pool->name, $poolSite, $percent, ['capacityGiB' => $pool->capacityGiB, 'allocatedGiB' => $allocated, 'status' => $pool->status], '', $pool->status === 'maintenance');
            }
            return $rows;
        }
        if ($metric === 'backup_rpo_breach') {
            foreach ($this->repo->replicationPoliciesForTenant($tenantId) as $policy) {
                if ($siteFilter !== '' && $policy->sourceSiteId !== $siteFilter) continue;
                $add('replication_policy', $policy->id, $policy->name, $policy->sourceSiteId, max(0, $policy->lastLagSeconds), ['rpoSeconds' => $policy->rpoSeconds, 'status' => $policy->status, 'lastSyncAt' => $policy->lastSyncAt]);
            }
            return $rows;
        }
        if ($metric === 'restore_point_expiring_days') {
            foreach ($this->repo->restorePointsForTenant($tenantId) as $point) {
                if ($point->expiresAt === '' || strtotime($point->expiresAt) === false) continue;
                if ($siteFilter !== '' && $point->siteId !== $siteFilter) continue;
                $days = (strtotime($point->expiresAt) - time()) / 86400;
                $add('restore_point', $point->id, $point->id, $point->siteId, $days, ['expiresAt' => $point->expiresAt, 'status' => $point->status, 'verificationStatus' => $point->verificationStatus, 'backupPolicyId' => $point->backupPolicyId]);
            }
            return $rows;
        }
        if ($metric === 'secret_expiring_days') {
            foreach ($this->repo->secretRefsForTenant($tenantId) as $ref) {
                if ($ref->expiresAt === null || strtotime((string) $ref->expiresAt) === false) continue;
                if ($siteFilter !== '' && (string) ($ref->siteId ?? '') !== '' && (string) $ref->siteId !== $siteFilter) continue;
                $days = (strtotime((string) $ref->expiresAt) - time()) / 86400;
                $add('secret_ref', $ref->id, $ref->name, (string) ($ref->siteId ?? ''), $days, ['expiresAt' => $ref->expiresAt, 'provider' => $ref->provider, 'purpose' => $ref->purpose, 'active' => $ref->active]);
            }
            return $rows;
        }
        if ($metric === 'failed_plan_count') {
            $count = count(array_filter($this->repo->plansForTenant($tenantId), static fn ($p): bool => $p->status === 'failed'));
            $add('tenant', $tenantId, $ctx->tenant->name, $siteFilter, $count, ['tenantId' => $tenantId]);
            return $rows;
        }
        if ($metric === 'failed_rollout_count') {
            $count = count(array_filter($this->repo->rolloutsForTenant($tenantId), static fn ($r): bool => $r->status === 'failed'));
            $add('tenant', $tenantId, $ctx->tenant->name, $siteFilter, $count, ['tenantId' => $tenantId]);
            return $rows;
        }
        return [];
    }

    /** @return array{0:string,1:string} */
    private function resolveLinkage(AuthContextDTO $ctx, string $ciId): array
    {
        if ($ciId === '' || $this->assetRepositoryProvider === null) return [$ciId, ''];
        try {
            $repo = ($this->assetRepositoryProvider)();
            if (!is_object($repo) || !method_exists($repo, 'find')) return [$ciId, ''];
            $asset = $repo->find($ctx->tenant->id, $ciId);
            if ($asset === null) return ['', ''];
            $custom = is_array($asset->customFields ?? null) ? $asset->customFields : [];
            $serviceId = '';
            if (isset($custom['serviceId']) && is_scalar($custom['serviceId'])) $serviceId = trim((string) $custom['serviceId']);
            elseif (is_array($custom['skywriter'] ?? null) && isset($custom['skywriter']['serviceId']) && is_scalar($custom['skywriter']['serviceId'])) $serviceId = trim((string) $custom['skywriter']['serviceId']);
            return [$ciId, $serviceId];
        } catch (\Throwable) {
            return [$ciId, ''];
        }
    }

    private function quotaUsage(AuthContextDTO $ctx, string $quotaId, string $resourceType): int
    {
        $tenantId = $ctx->tenant->id;
        return match ($resourceType) {
            'storage_gib' => (int) array_sum(array_map(static fn ($v): int => $v->sizeGiB, $this->repo->volumesForTenant($tenantId))),
            'snapshot_gib' => (int) array_sum(array_map(static fn ($s): int => $s->sizeGiB, $this->repo->snapshotsForTenant($tenantId))),
            'ip_address' => count(array_filter($this->repo->ipAllocationsForTenant($tenantId), static fn ($ip): bool => $ip->status !== 'released')),
            'vcpu' => (int) array_sum(array_map(static fn ($vm): int => $vm->cpuCores, array_filter($this->repo->vmsForTenant($tenantId), static fn ($vm): bool => !in_array($vm->state, ['deleted', 'deleting'], true)))),
            'memory_gib' => (int) array_sum(array_map(static fn ($vm): int => $vm->memoryGiB, array_filter($this->repo->vmsForTenant($tenantId), static fn ($vm): bool => !in_array($vm->state, ['deleted', 'deleting'], true)))),
            'volume_count' => count($this->repo->volumesForTenant($tenantId)),
            'snapshot_count' => count($this->repo->snapshotsForTenant($tenantId)),
            'vm_count' => count(array_filter($this->repo->vmsForTenant($tenantId), static fn ($vm): bool => !in_array($vm->state, ['deleted', 'deleting'], true))),
            default => 0,
        };
    }

    // ---------------------------------------------------------------- health/capacity

    /** @return array<string, mixed> */
    public function health(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_health', 'read', ['id' => 'health', 'tenantId' => $ctx->tenant->id]);
        return $this->healthProjection($ctx);
    }

    /** @return array<string, mixed> */
    public function overviewSummary(AuthContextDTO $ctx): array
    {
        $health = $this->healthProjection($ctx);
        return [
            'status' => $health['status'],
            'summary' => $health['summary'],
            'alerts' => $health['alerts'],
            'warnings' => $health['warnings'],
            'permissions' => $health['permissions'],
            'generatedAt' => $health['generatedAt'],
        ];
    }

    /** @return array<string, mixed> */
    private function healthProjection(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $warnings = [];
        $warningPercent = max(1, min(100, (int) ($this->config()['quotaWarningPercent'] ?? 80)));

        $alerts = array_merge($this->repo->platformAlerts(), $this->repo->alertsForTenant($tenantId));
        $alertCounts = ['total' => count($alerts), 'pending' => 0, 'open' => 0, 'acknowledged' => 0, 'suppressed' => 0, 'resolved' => 0, 'criticalOpen' => 0];
        foreach ($alerts as $alert) {
            if (isset($alertCounts[$alert->status])) $alertCounts[$alert->status]++;
            if (in_array($alert->status, ['open', 'acknowledged', 'pending'], true) && $alert->severity === 'critical') $alertCounts['criticalOpen']++;
        }

        $quotas = [];
        foreach ($this->repo->quotasForTenant($tenantId) as $quota) {
            $usage = $this->quotaUsage($ctx, $quota->id, $quota->resourceType);
            $remaining = $quota->limitValue > 0 ? max(0, $quota->limitValue - $usage) : 0;
            $percent = $quota->limitValue > 0 ? round(($usage / $quota->limitValue) * 100, 2) : 0.0;
            $near = $percent >= $warningPercent && $percent <= 100;
            $exceeded = $percent > 100;
            if ($exceeded) $warnings[] = 'Quota ' . $quota->name . ' is exceeded.';
            elseif ($near) $warnings[] = 'Quota ' . $quota->name . ' is near its limit.';
            $quotas[] = ['id' => $quota->id, 'name' => $quota->name, 'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue, 'currentUsage' => $usage, 'remaining' => $remaining, 'usagePercent' => $percent, 'nearLimit' => $near, 'exceeded' => $exceeded, 'siteId' => $quota->siteId];
        }

        $volumes = $this->repo->volumesForTenant($tenantId);
        $pools = [];
        foreach ($this->repo->storagePools() as $pool) {
            $allocated = 0;
            foreach ($volumes as $volume) if ($volume->storagePoolId === $pool->id) $allocated += $volume->sizeGiB;
            $percent = $pool->capacityGiB > 0 ? round(($allocated / $pool->capacityGiB) * 100, 2) : 0.0;
            $near = $percent >= $warningPercent && $percent <= 100;
            $exceeded = $percent > 100;
            if ($exceeded) $warnings[] = 'Storage pool ' . $pool->name . ' is over capacity.';
            elseif ($near) $warnings[] = 'Storage pool ' . $pool->name . ' is near capacity.';
            $pools[] = ['id' => $pool->id, 'name' => $pool->name, 'capacityGiB' => $pool->capacityGiB, 'allocatedGiB' => $allocated, 'usagePercent' => $percent, 'nearLimit' => $near, 'exceeded' => $exceeded, 'status' => $pool->status];
        }

        $vms = array_values(array_filter($this->repo->vmsForTenant($tenantId), static fn ($vm): bool => !in_array($vm->state, ['deleted', 'deleting'], true)));
        $hosts = [];
        foreach ($this->repo->hosts() as $host) {
            $allocVcpu = 0; $allocMem = 0;
            foreach ($vms as $vm) if ((string) ($vm->hostId ?? '') === $host->id) { $allocVcpu += $vm->cpuCores; $allocMem += $vm->memoryGiB; }
            $cpuPercent = $host->cpuCores > 0 ? round(($allocVcpu / $host->cpuCores) * 100, 2) : 0.0;
            $memPercent = $host->memoryGiB > 0 ? round(($allocMem / $host->memoryGiB) * 100, 2) : 0.0;
            $near = max($cpuPercent, $memPercent) >= $warningPercent;
            if ($near) $warnings[] = 'Host ' . $host->name . ' has high workload allocation.';
            $hosts[] = ['id' => $host->id, 'name' => $host->name, 'siteId' => $host->siteId, 'state' => $host->state, 'cpuCores' => $host->cpuCores, 'memoryGiB' => $host->memoryGiB, 'allocatedVcpus' => $allocVcpu, 'allocatedMemoryGiB' => $allocMem, 'cpuPercent' => $cpuPercent, 'memoryPercent' => $memPercent, 'nearLimit' => $near];
        }

        $replicationRows = [];
        foreach ($this->repo->replicationPoliciesForTenant($tenantId) as $policy) {
            $breached = $policy->lastLagSeconds > $policy->rpoSeconds;
            if ($breached) $warnings[] = 'Replication policy ' . $policy->name . ' exceeds its RPO.';
            $replicationRows[] = ['id' => $policy->id, 'name' => $policy->name, 'status' => $policy->status, 'rpoSeconds' => $policy->rpoSeconds, 'lastLagSeconds' => $policy->lastLagSeconds, 'rpoBreached' => $breached, 'lastSyncAt' => $policy->lastSyncAt];
        }
        $now = time();
        $expiringSoon = 0; $expired = 0;
        foreach ($this->repo->restorePointsForTenant($tenantId) as $point) {
            if ($point->expiresAt === '' || strtotime($point->expiresAt) === false) continue;
            $ts = strtotime($point->expiresAt);
            if ($ts <= $now) $expired++;
            elseif ($ts - $now <= 7 * 86400) $expiringSoon++;
        }
        if ($expiringSoon > 0) $warnings[] = $expiringSoon . ' restore point(s) expire within 7 days.';
        if ($expired > 0) $warnings[] = $expired . ' restore point(s) have expired.';
        $failedBackups = count(array_filter($this->repo->backupPoliciesForTenant($tenantId), static fn ($p): bool => $p->lastRunStatus === 'failed'));
        if ($failedBackups > 0) $warnings[] = $failedBackups . ' backup policy last run(s) failed.';

        $critical = $alertCounts['criticalOpen'] > 0;
        foreach ($quotas as $row) if ($row['exceeded']) $critical = true;
        foreach ($pools as $row) if ($row['exceeded']) $critical = true;
        $status = $critical ? 'critical' : ($warnings !== [] ? 'warning' : 'ok');
        return [
            'status' => $status,
            'summary' => ['alerts' => $alertCounts, 'warningsCount' => count($warnings), 'openCriticalAlerts' => $alertCounts['criticalOpen'], 'failedBackups' => $failedBackups, 'replicationBreaches' => count(array_filter($replicationRows, static fn (array $r): bool => $r['rpoBreached'])), 'expiringRestorePoints' => $expiringSoon, 'expiredRestorePoints' => $expired],
            'alerts' => $alertCounts,
            'quotas' => $quotas,
            'storagePools' => $pools,
            'hosts' => $hosts,
            'replication' => $replicationRows,
            'warnings' => array_values(array_unique(array_slice($warnings, 0, 50))),
            'permissions' => $this->rulePermissions($ctx) + $this->alertPermissions($ctx),
            'generatedAt' => Dates::now(),
            'limits' => ['forecast' => 'Deterministic capacity projection only; no ML or raw telemetry.'],
        ];
    }
}
