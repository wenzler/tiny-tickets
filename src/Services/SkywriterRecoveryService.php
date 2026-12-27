<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterBackupPolicyDTO;
use TinyTickets\Dto\SkywriterRecoveryPlanDTO;
use TinyTickets\Dto\SkywriterRecoveryRunDTO;
use TinyTickets\Dto\SkywriterReplicationPolicyDTO;
use TinyTickets\Dto\SkywriterRestorePointDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Policy-bounded backup, one-way replication, restore-point verification,
 * non-destructive recovery drills and approved failover/failback/restore
 * orchestration. Core validates intent and delegates every execution step to
 * durable plans and typed provider operations; external services own backup
 * transport, immutable storage, replication, restore and traffic cutover.
 */
final class SkywriterRecoveryService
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
        private readonly ?\Closure $projectExists = null,
    ) {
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

    private function labelFor(string $key, string $id): string
    {
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) return (string) ($row['label'] ?? $id);
        }
        return ucfirst(str_replace('_', ' ', $id));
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

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['recovery'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) throw HttpException::forbidden('This deployment is read-only. Skywriter backup and recovery records cannot be changed.', 'read_only');
    }

    private function assertControlPlane(AuthContextDTO $ctx): void
    {
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    private function requireFeature(AuthContextDTO $ctx): void
    {
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_BACKUP_DR);
    }

    private function planService(): SkywriterPlanService
    {
        $plans = $this->skywriter->planService();
        if ($plans === null) throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        return $plans;
    }

    /** @param array<string, mixed> $object */
    private function assertCan(AuthContextDTO $ctx, string $objectType, string $operation, array $object): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' this Skywriter resource.');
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

    private function notifyRun(SkywriterRecoveryRunDTO $run, string $status): void
    {
        if ($this->notifications === null || $run->requestedBy === '') return;
        try {
            $this->notifications->notifyUser($run->tenantId, $run->requestedBy, [
                'type' => 'skywriter_recovery_updated', 'appId' => 'skywriter',
                'entityType' => 'skywriter_recovery_run', 'entityId' => $run->id,
                'reference' => $run->id, 'title' => 'Skywriter recovery run updated',
                'body' => 'Recovery run ' . $run->id . ' is now ' . $status . '.',
            ]);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function backupPolicyObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'backup-policies'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['siteId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function replicationPolicyObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'replication-policies'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['sourceSiteId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function restorePointObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'restore-points'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['siteId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function recoveryPlanObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'recovery-plans'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'scope' => (string) ($row['scope'] ?? 'tenant'), 'scopeId' => (string) ($row['scopeId'] ?? ''), 'siteId' => (string) ($row['sourceSiteId'] ?? ''), 'planType' => (string) ($row['planType'] ?? 'system_restore')];
    }

    /** @return array<string, mixed> */
    private function runObject(array $row): array
    {
        return ['id' => (string) ($row['id'] ?? 'recovery-runs'), 'tenantId' => (string) ($row['tenantId'] ?? ''), 'recoveryPlanId' => (string) ($row['recoveryPlanId'] ?? '')];
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'scopes' => $this->config()['backupPolicyScopes'] ?? [],
            'schedules' => $this->config()['backupSchedules'] ?? [],
            'destinations' => $this->config()['backupDestinations'] ?? [],
            'resourceTypes' => $this->config()['backupResourceTypes'] ?? [],
            'replicationModes' => $this->config()['replicationModes'] ?? [],
            'replicationDirections' => $this->config()['replicationDirections'] ?? [],
            'recoveryPlanTypes' => $this->config()['recoveryPlanTypes'] ?? [],
            'runKinds' => $this->config()['recoveryRunKinds'] ?? [],
            'runStates' => $this->config()['recoveryRunStates'] ?? [],
            'verificationStates' => $this->config()['restorePointVerificationStates'] ?? [],
            'limits' => $this->limits(),
        ];
    }

    /** @return array<string, bool> */
    private function backupPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'backup-policies', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'scopeId' => '', 'siteId' => ''];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_backup_policy', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_backup_policy', 'manage', $base),
            'canBackup' => $this->authorization->can($ctx, 'skywriter_backup_policy', 'backup', $base),
        ];
    }

    /** @return array<string, bool> */
    private function replicationPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'replication-policies', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'scopeId' => '', 'siteId' => ''];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_replication_policy', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_replication_policy', 'manage', $base),
            'canSync' => $this->authorization->can($ctx, 'skywriter_replication_policy', 'sync', $base),
        ];
    }

    /** @return array<string, bool> */
    private function recoveryPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'recovery-plans', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'scopeId' => '', 'siteId' => '', 'planType' => 'system_restore'];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'manage', $base),
            'canDrill' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'drill', $base),
            'canFailover' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'failover', $base),
            'canFailback' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'failback', $base),
            'canExecute' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'execute', $base),
            'canApprove' => $this->authorization->can($ctx, 'skywriter_recovery_plan', 'approve', $base),
        ];
    }

    /** @param array<string, mixed> $buffer @param array<string, mixed> $value @return array<string, mixed> */
    private function rejectSecretFields(array $value, string $path = ''): array
    {
        $allowed = ['secretRefId' => true, 'encryptionKeyRef' => true, 'secretRefs' => true];
        foreach ($value as $key => $item) {
            $keyName = (string) $key;
            $lower = strtolower($keyName);
            if (!isset($allowed[$keyName]) && preg_match('/(secretvalue|secretkey|password|passwd|privatekey|private_key|token|passphrase|credential|apikey|api_key)/', $lower) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
            if (is_array($item)) {
                $this->rejectSecretFields($item, $path === '' ? $keyName : $path . '.' . $keyName);
            } elseif (is_string($item) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $item) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
        }
        return $value;
    }

    /** @param array<string, string> $errors @return array{scope:string,scopeId:string,siteId:string} */
    private function resolveScope(AuthContextDTO $ctx, string $scope, string $scopeId, string $siteId, array &$errors): array
    {
        $allowed = $this->configIds('backupPolicyScopes', SkywriterBackupPolicyDTO::SCOPES);
        if (!in_array($scope, $allowed, true)) {
            $errors['scope'] = 'Select a valid recovery scope.';
            return ['scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId];
        }
        $scopeId = trim($scopeId);
        $siteId = trim($siteId);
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
            if ($scopeId !== '' && $scopeId !== $ctx->tenant->id) $errors['scopeId'] = 'Tenant-scoped policies apply to the active tenant only.';
            if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
            return ['scope' => 'tenant', 'scopeId' => '', 'siteId' => $siteId];
        }
        // project
        if ($scopeId === '') {
            $errors['scopeId'] = 'Enter the project identifier for a project-scoped policy.';
        } elseif ($this->projectExists !== null && !($this->projectExists)($ctx->tenant->id, $scopeId)) {
            $errors['scopeId'] = 'Choose an existing project in the active tenant.';
        }
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
        return ['scope' => 'project', 'scopeId' => $scopeId, 'siteId' => $siteId];
    }

    /** @param string[] $values @return string[] */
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

    private function safeRef(string $value, int $max = 240): bool
    {
        return $value === '' || (strlen($value) <= $max && preg_match('#^[A-Za-z0-9._:/-]+$#', $value) === 1 && !str_contains($value, '..') && preg_match('/-----BEGIN/', $value) !== 1);
    }

    private function nextRunAt(string $schedule, string $fromIso): string
    {
        $seconds = match ($schedule) {
            'hourly' => 3600,
            'weekly' => 604800,
            'monthly' => 2592000,
            default => 86400,
        };
        return Dates::addSeconds($fromIso, $seconds);
    }

    /** @return string[] */
    private function resourceTypeLabels(array $types): array
    {
        $map = $this->labelMap('backupResourceTypes');
        return array_map(static fn (string $type): string => $map[$type] ?? ucfirst(str_replace('_', ' ', $type)), $types);
    }

    /** @return array<string, mixed> */
    private function backupPolicyView(AuthContextDTO $ctx, SkywriterBackupPolicyDTO $policy): array
    {
        $raw = $policy->toArray();
        $raw['scopeLabel'] = $this->labelFor('backupPolicyScopes', $policy->scope);
        $raw['scheduleLabel'] = $this->labelFor('backupSchedules', $policy->schedule);
        $raw['destinationProviderLabel'] = $this->labelFor('backupDestinations', $policy->destinationProvider);
        $raw['resourceTypeLabels'] = $this->resourceTypeLabels($policy->resourceTypes);
        $raw['siteName'] = $policy->siteId !== '' ? ($this->repo->findSite($policy->siteId)?->name ?? $policy->siteId) : '';
        $raw['access'] = $this->access($ctx, 'skywriter_backup_policy', $this->backupPolicyObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function replicationPolicyView(AuthContextDTO $ctx, SkywriterReplicationPolicyDTO $policy): array
    {
        $raw = $policy->toArray();
        $raw['scopeLabel'] = $this->labelFor('backupPolicyScopes', $policy->scope);
        $raw['modeLabel'] = $this->labelFor('replicationModes', $policy->mode);
        $raw['directionLabel'] = $this->labelFor('replicationDirections', $policy->direction);
        $raw['statusLabel'] = $this->labelFor('replicationStates', $policy->status);
        $raw['resourceTypeLabels'] = $this->resourceTypeLabels($policy->resourceTypes);
        $raw['sourceSiteName'] = $this->repo->findSite($policy->sourceSiteId)?->name ?? $policy->sourceSiteId;
        $raw['targetSiteNames'] = array_map(fn (string $id): string => $this->repo->findSite($id)?->name ?? $id, $policy->targetSiteIds);
        $raw['access'] = $this->access($ctx, 'skywriter_replication_policy', $this->replicationPolicyObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function restorePointView(AuthContextDTO $ctx, SkywriterRestorePointDTO $point): array
    {
        $raw = $point->toArray();
        $raw['statusLabel'] = $this->labelFor('backupStates', $point->status);
        $raw['verificationStatusLabel'] = $this->labelFor('restorePointVerificationStates', $point->verificationStatus);
        $raw['resourceTypeLabels'] = $this->resourceTypeLabels($point->resourceTypes);
        $policy = $this->findBackupPolicy($ctx, $point->backupPolicyId);
        $raw['backupPolicyName'] = $policy?->name ?? $point->backupPolicyId;
        $raw['siteName'] = $point->siteId !== '' ? ($this->repo->findSite($point->siteId)?->name ?? $point->siteId) : '';
        $raw['displayName'] = ($policy?->name ?? $point->backupPolicyId) . ($point->generatedAt !== '' ? ' · ' . $point->generatedAt : '');
        $raw['expired'] = ($point->expiresAt !== '' && strtotime($point->expiresAt) !== false && strtotime($point->expiresAt) < time()) || $point->verificationStatus === 'expired';
        $raw['access'] = $this->access($ctx, 'skywriter_restore_point', $this->restorePointObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function recoveryPlanView(AuthContextDTO $ctx, SkywriterRecoveryPlanDTO $plan): array
    {
        $raw = $plan->toArray();
        $raw['scopeLabel'] = $this->labelFor('backupPolicyScopes', $plan->scope);
        $raw['planTypeLabel'] = $this->labelFor('recoveryPlanTypes', $plan->planType);
        $raw['statusLabel'] = $this->labelFor('recoveryStates', $plan->status);
        $raw['sourceSiteName'] = $plan->sourceSiteId !== '' ? ($this->repo->findSite($plan->sourceSiteId)?->name ?? $plan->sourceSiteId) : '';
        $raw['targetSiteName'] = $plan->targetSiteId !== '' ? ($this->repo->findSite($plan->targetSiteId)?->name ?? $plan->targetSiteId) : '';
        $raw['backupPolicyName'] = $plan->backupPolicyId !== '' ? ($this->findBackupPolicy($ctx, $plan->backupPolicyId)?->name ?? $plan->backupPolicyId) : '';
        $raw['replicationPolicyName'] = $plan->replicationPolicyId !== '' ? ($this->findReplicationPolicy($ctx, $plan->replicationPolicyId)?->name ?? $plan->replicationPolicyId) : '';
        $point = $plan->restorePointId !== '' ? $this->findRestorePoint($ctx, $plan->restorePointId) : null;
        $raw['restorePoint'] = $point !== null ? [
            'id' => $point->id, 'status' => $point->status, 'verificationStatus' => $point->verificationStatus,
            'expiresAt' => $point->expiresAt, 'manifestChecksum' => $point->manifestChecksum,
            'backupPolicyName' => $this->findBackupPolicy($ctx, $point->backupPolicyId)?->name ?? $point->backupPolicyId,
            'generatedAt' => $point->generatedAt,
        ] : null;
        $raw['access'] = $this->access($ctx, 'skywriter_recovery_plan', $this->recoveryPlanObject($raw));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function runView(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run): array
    {
        $raw = $run->toArray();
        $raw['kindLabel'] = $this->labelFor('recoveryRunKinds', $run->kind);
        $raw['statusLabel'] = $this->labelFor('recoveryRunStates', $run->status);
        $plan = $run->recoveryPlanId !== '' ? $this->findRecoveryPlan($ctx, $run->recoveryPlanId) : null;
        $raw['recoveryPlanName'] = $plan?->name ?? $run->recoveryPlanId;
        $point = $run->restorePointId !== '' ? $this->findRestorePoint($ctx, $run->restorePointId) : null;
        $raw['restorePointName'] = $point !== null
            ? (($this->findBackupPolicy($ctx, $point->backupPolicyId)?->name ?? $point->backupPolicyId) . ($point->generatedAt !== '' ? ' · ' . $point->generatedAt : ''))
            : $run->restorePointId;
        $raw['access'] = $this->access($ctx, 'skywriter_recovery_run', $this->runObject($raw));
        return $raw;
    }

    // ---------------------------------------------------------------- backup policies

    /** @return array<string, mixed> */
    public function listBackupPolicies(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $scope = trim((string) ($filters['scope'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformBackupPolicies(), $this->repo->backupPoliciesForTenant($ctx->tenant->id)) as $policy) {
            if ($scope !== '' && $policy->scope !== $scope) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$policy->id, $policy->name, $policy->scope, $policy->scopeId, $policy->schedule, $policy->destinationProvider])), $search)) continue;
            $rows[] = $this->backupPolicyView($ctx, $policy);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['scope' => $scope, 'search' => $search], 'permissions' => $this->backupPermissions($ctx), 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showBackupPolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $policy = $this->findBackupPolicyOrFail($ctx, $id);
        return $this->backupPolicyView($ctx, $policy);
    }

    /** @return array<string, mixed> */
    public function createBackupPolicy(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $scopeRequest = trim((string) ($input['scope'] ?? 'tenant'));
        $baseObject = ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => $scopeRequest, 'scopeId' => trim((string) ($input['scopeId'] ?? '')), 'siteId' => trim((string) ($input['siteId'] ?? ''))];
        $this->assertCan($ctx, 'skywriter_backup_policy', 'create', $baseObject);
        $errors = [];
        $policy = $this->validateBackupPolicyInput($ctx, $input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $limitKey = in_array($policy->scope, ['platform', 'site'], true) ? 'maxPlatformPolicies' : 'maxPoliciesPerTenant';
        $existingCount = in_array($policy->scope, ['platform', 'site'], true) ? count($this->repo->platformBackupPolicies()) : count($this->repo->backupPoliciesForTenant($ctx->tenant->id));
        if ($existingCount >= max(1, (int) ($this->limits()[$limitKey] ?? 50))) {
            throw HttpException::conflict('The backup policy limit has been reached.', 'recovery_limit_exceeded', ['limit' => $limitKey]);
        }
        $now = Dates::now();
        $policy->id = Ids::new('swbp');
        $policy->createdBy = $ctx->actorId() ?? $ctx->actorName();
        $policy->updatedBy = $policy->createdBy;
        $policy->createdAt = $now; $policy->updatedAt = $now;
        $this->saveBackupPolicyByScope($policy);
        $this->publish($ctx, 'backup_policy.created', $this->backupPolicyEventPayload($policy), 'backup-policy-created-' . $policy->id);
        return $this->backupPolicyView($ctx, $policy);
    }

    /** @return array<string, mixed> */
    public function updateBackupPolicy(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $existing = $this->findBackupPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_backup_policy', 'update', $this->backupPolicyObject($existing->toArray()));
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $policy = $this->validateBackupPolicyInput($ctx, $merged, $errors, $existing);
        if ($errors !== []) throw HttpException::validation($errors);
        $policy->id = $existing->id; $policy->tenantId = $existing->tenantId;
        $policy->createdBy = $existing->createdBy; $policy->createdAt = $existing->createdAt;
        $policy->lastRunAt = $existing->lastRunAt; $policy->lastRunStatus = $existing->lastRunStatus;
        $policy->lastRestorePointId = $existing->lastRestorePointId; $policy->nextRunAt = $existing->nextRunAt;
        $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = Dates::now();
        // Scope changes across platform/tenant storage are rejected to keep storage ownership explicit.
        if ($existing->scope !== $policy->scope) {
            throw HttpException::validation(['scope' => 'Create a new backup policy to change its scope.']);
        }
        $this->saveBackupPolicyByScope($policy);
        $this->publish($ctx, 'backup_policy.updated', $this->backupPolicyEventPayload($policy), 'backup-policy-updated-' . $policy->id . '-' . $policy->updatedAt);
        return $this->backupPolicyView($ctx, $policy);
    }

    /** @return array<string, mixed> */
    public function deleteBackupPolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $policy = $this->findBackupPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_backup_policy', 'delete', $this->backupPolicyObject($policy->toArray()));
        if (in_array($policy->scope, ['platform', 'site'], true)) $this->repo->deletePlatformBackupPolicy($policy->id);
        else $this->repo->deleteBackupPolicy($ctx->tenant->id, $policy->id);
        $this->publish($ctx, 'backup_policy.deleted', $this->backupPolicyEventPayload($policy), 'backup-policy-deleted-' . $policy->id . '-' . Dates::now());
        return ['id' => $policy->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function runBackupPolicy(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $policy = $this->findBackupPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_backup_policy', 'backup', $this->backupPolicyObject($policy->toArray()));
        if (!$policy->active) throw HttpException::conflict('This backup policy is paused.', 'backup_policy_inactive');
        $siteId = $policy->siteId;
        if ($siteId === '') {
            $sites = $this->repo->sites();
            $siteId = $sites !== [] ? $sites[0]->id : '';
        }
        if ($siteId === '' || $this->repo->findSite($siteId) === null) throw HttpException::validation(['siteId' => 'Choose an existing Skywriter site for the backup run.']);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, restorePointId: '', kind: 'backup', status: 'pending',
            objectiveRpoSeconds: 0, objectiveRtoSeconds: 0, requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(),
            details: ['backupPolicyId' => $policy->id, 'siteId' => $siteId],
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveRecoveryRun($run, max(1, (int) ($this->limits()['maxRunsStored'] ?? 500)));
        $plan = $this->planService()->createPlan($ctx, [
            'type' => 'backup_restore', 'resourceType' => 'site', 'resourceId' => $siteId, 'siteId' => $siteId,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'backupPolicyId' => $policy->id, 'kind' => 'backup'],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => 'backup', 'type' => 'backup_create', 'operationType' => 'backup.create',
                'resourceType' => 'site', 'resourceId' => $siteId, 'siteId' => $siteId,
                'input' => array_filter([
                    'runId' => $run->id, 'backupPolicyId' => $policy->id, 'siteId' => $siteId,
                    'resourceTypes' => $policy->resourceTypes, 'retentionDays' => $policy->retentionDays,
                    'destinationProvider' => $policy->destinationProvider, 'destinationRef' => $policy->destinationRef,
                    'secretRefId' => $policy->secretRefId, 'encryptionKeyRef' => $policy->encryptionKeyRef,
                    'immutable' => $policy->immutable, 'offsite' => $policy->offsite, 'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null && $v !== []),
            ]],
        ], true);
        $run->planId = (string) ($plan['id'] ?? '');
        $run->approvalId = (string) ($plan['approvalId'] ?? '');
        if ((string) ($plan['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['policy' => $this->backupPolicyView($ctx, $policy), 'run' => $this->runView($ctx, $run)];
        }
        $run = $this->applyPlanOutcome($ctx, $run, $plan);
        $freshPolicy = $this->findBackupPolicy($ctx, $policy->id) ?? $policy;
        return ['policy' => $this->backupPolicyView($ctx, $freshPolicy), 'run' => $this->runView($ctx, $run), 'restorePoint' => $run->restorePointId !== '' ? $this->restorePointView($ctx, $this->findRestorePointOrFail($ctx, $run->restorePointId)) : null];
    }

    /** @param array<string, string> $errors */
    private function validateBackupPolicyInput(AuthContextDTO $ctx, array $input, array &$errors, ?SkywriterBackupPolicyDTO $existing = null): SkywriterBackupPolicyDTO
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $scope = trim((string) ($input['scope'] ?? 'tenant'));
        $resolved = $this->resolveScope($ctx, $scope, (string) ($input['scopeId'] ?? ''), (string) ($input['siteId'] ?? ''), $errors);
        $resourceTypes = $this->normalizeList($input['resourceTypes'] ?? []);
        $allowedResources = $this->configIds('backupResourceTypes');
        if ($resourceTypes === []) $errors['resourceTypes'] = 'Select at least one backup resource type.';
        foreach ($resourceTypes as $type) if (!in_array($type, $allowedResources, true)) { $errors['resourceTypes'] = 'Select valid backup resource types.'; break; }
        $schedule = trim((string) ($input['schedule'] ?? 'daily'));
        if (!in_array($schedule, $this->configIds('backupSchedules'), true)) $errors['schedule'] = 'Select a valid backup schedule.';
        $maxRetention = max(1, min(3650, (int) ($this->limits()['maxRetentionDays'] ?? 3650)));
        $retentionRaw = $input['retentionDays'] ?? 14;
        if (!is_numeric($retentionRaw) || (int) $retentionRaw != $retentionRaw || (int) $retentionRaw < 1 || (int) $retentionRaw > $maxRetention) $errors['retentionDays'] = 'Retention must be between 1 and ' . $maxRetention . ' days.';
        $destination = trim((string) ($input['destinationProvider'] ?? 'local_mock'));
        if (!in_array($destination, $this->configIds('backupDestinations'), true)) $errors['destinationProvider'] = 'Select a valid backup destination provider.';
        $destinationRef = trim((string) ($input['destinationRef'] ?? ''));
        if (!$this->safeRef($destinationRef)) $errors['destinationRef'] = 'Enter a safe destination locator without credentials, query strings or "..".';
        $secretRefId = trim((string) ($input['secretRefId'] ?? ''));
        if ($secretRefId !== '' && $this->findTenantSecretRef($ctx, $secretRefId) === null) $errors['secretRefId'] = 'Choose an existing Skywriter secret reference in the active tenant.';
        $encryptionKeyRef = trim((string) ($input['encryptionKeyRef'] ?? ''));
        if (!$this->safeRef($encryptionKeyRef, 160)) $errors['encryptionKeyRef'] = 'Enter a safe encryption key reference identifier.';
        $active = $this->bool($input['active'] ?? true, true);
        $immutable = $this->bool($input['immutable'] ?? true, true);
        $offsite = $this->bool($input['offsite'] ?? false, false);
        $siteId = $resolved['siteId'];
        if ($resolved['scope'] === 'site') $siteId = $resolved['scopeId'];
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        $now = Dates::now();
        return new SkywriterBackupPolicyDTO(
            id: $existing?->id ?? '', tenantId: in_array($resolved['scope'], ['platform', 'site'], true) ? '' : $ctx->tenant->id,
            name: $name, description: $description, scope: $resolved['scope'], scopeId: $resolved['scopeId'], siteId: $siteId,
            resourceTypes: $resourceTypes, schedule: $schedule, retentionDays: max(1, (int) $retentionRaw),
            destinationProvider: $destination, destinationRef: $destinationRef, secretRefId: $secretRefId,
            encryptionKeyRef: $encryptionKeyRef, immutable: $immutable, offsite: $offsite, active: $active,
            nextRunAt: $existing?->nextRunAt ?: $this->nextRunAt($schedule, $now),
            createdBy: $existing?->createdBy ?? '', updatedBy: $existing?->updatedBy ?? '',
            createdAt: $existing?->createdAt ?? $now, updatedAt: $now,
        );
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

    private function findTenantSecretRef(AuthContextDTO $ctx, string $id): ?object
    {
        foreach ($this->repo->secretRefsForTenant($ctx->tenant->id) as $ref) {
            if ($ref->id === trim($id)) return $ref;
        }
        return null;
    }

    private function validateSimulation(string $simulate, array $input): void
    {
        if ($simulate === '') return;
        if (!in_array($simulate, SkywriterProviderContract::SIMULATION_MODES, true)) {
            throw HttpException::validation(['simulate' => 'Select a valid recovery simulation mode.']);
        }
    }

    private function saveBackupPolicyByScope(SkywriterBackupPolicyDTO $policy): void
    {
        if (in_array($policy->scope, ['platform', 'site'], true)) $this->repo->savePlatformBackupPolicy($policy);
        else $this->repo->saveBackupPolicy($policy);
    }

    private function findBackupPolicy(AuthContextDTO $ctx, string $id): ?SkywriterBackupPolicyDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformBackupPolicy($id) ?? $this->repo->findBackupPolicy($ctx->tenant->id, $id);
    }

    private function findBackupPolicyOrFail(AuthContextDTO $ctx, string $id): SkywriterBackupPolicyDTO
    {
        $policy = $this->findBackupPolicy($ctx, $id);
        if ($policy === null) throw HttpException::notFound('Skywriter backup policy not found.', 'skywriter_backup_policy_not_found');
        return $policy;
    }

    /** @return array<string, mixed> */
    private function backupPolicyEventPayload(SkywriterBackupPolicyDTO $policy): array
    {
        return ['policyId' => $policy->id, 'policyName' => $policy->name, 'scope' => $policy->scope, 'scopeId' => $policy->scopeId, 'siteId' => $policy->siteId, 'active' => $policy->active, 'schedule' => $policy->schedule, 'retentionDays' => $policy->retentionDays, 'destinationProvider' => $policy->destinationProvider];
    }

    // ---------------------------------------------------------------- replication policies

    /** @return array<string, mixed> */
    public function listReplicationPolicies(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $scope = trim((string) ($filters['scope'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformReplicationPolicies(), $this->repo->replicationPoliciesForTenant($ctx->tenant->id)) as $policy) {
            if ($scope !== '' && $policy->scope !== $scope) continue;
            if ($status !== '' && $policy->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$policy->id, $policy->name, $policy->sourceSiteId, implode(' ', $policy->targetSiteIds), $policy->mode, $policy->status])), $search)) continue;
            $rows[] = $this->replicationPolicyView($ctx, $policy);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['scope' => $scope, 'status' => $status, 'search' => $search], 'permissions' => $this->replicationPermissions($ctx), 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showReplicationPolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->replicationPolicyView($ctx, $this->findReplicationPolicyOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createReplicationPolicy(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $scopeRequest = trim((string) ($input['scope'] ?? 'tenant'));
        $baseObject = ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => $scopeRequest, 'scopeId' => trim((string) ($input['scopeId'] ?? '')), 'siteId' => trim((string) ($input['sourceSiteId'] ?? ''))];
        $this->assertCan($ctx, 'skywriter_replication_policy', 'create', $baseObject);
        $errors = [];
        $policy = $this->validateReplicationPolicyInput($ctx, $input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $limitKey = in_array($policy->scope, ['platform', 'site'], true) ? 'maxPlatformPolicies' : 'maxPoliciesPerTenant';
        $count = in_array($policy->scope, ['platform', 'site'], true) ? count($this->repo->platformReplicationPolicies()) : count($this->repo->replicationPoliciesForTenant($ctx->tenant->id));
        if ($count >= max(1, (int) ($this->limits()[$limitKey] ?? 50))) throw HttpException::conflict('The replication policy limit has been reached.', 'recovery_limit_exceeded');
        $now = Dates::now();
        $policy->id = Ids::new('swrpl');
        $policy->createdBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedBy = $policy->createdBy;
        $policy->createdAt = $now; $policy->updatedAt = $now;
        $this->saveReplicationPolicyByScope($policy);
        $this->publish($ctx, 'replication_policy.created', $this->replicationPolicyEventPayload($policy), 'replication-policy-created-' . $policy->id);
        return $this->replicationPolicyView($ctx, $policy);
    }

    /** @return array<string, mixed> */
    public function updateReplicationPolicy(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $existing = $this->findReplicationPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_replication_policy', 'update', $this->replicationPolicyObject($existing->toArray()));
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $policy = $this->validateReplicationPolicyInput($ctx, $merged, $errors, $existing);
        if ($errors !== []) throw HttpException::validation($errors);
        if ($existing->scope !== $policy->scope) throw HttpException::validation(['scope' => 'Create a new replication policy to change its scope.']);
        $policy->id = $existing->id; $policy->tenantId = $existing->tenantId;
        $policy->status = $existing->status; $policy->lastSyncAt = $existing->lastSyncAt; $policy->nextSyncAt = $existing->nextSyncAt;
        $policy->lastLagSeconds = $existing->lastLagSeconds; $policy->lastRunStatus = $existing->lastRunStatus;
        $policy->createdBy = $existing->createdBy; $policy->createdAt = $existing->createdAt;
        $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = Dates::now();
        $this->saveReplicationPolicyByScope($policy);
        $this->publish($ctx, 'replication_policy.updated', $this->replicationPolicyEventPayload($policy), 'replication-policy-updated-' . $policy->id . '-' . $policy->updatedAt);
        return $this->replicationPolicyView($ctx, $policy);
    }

    /** @return array<string, mixed> */
    public function deleteReplicationPolicy(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $policy = $this->findReplicationPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_replication_policy', 'delete', $this->replicationPolicyObject($policy->toArray()));
        if (in_array($policy->scope, ['platform', 'site'], true)) $this->repo->deletePlatformReplicationPolicy($policy->id);
        else $this->repo->deleteReplicationPolicy($ctx->tenant->id, $policy->id);
        $this->publish($ctx, 'replication_policy.deleted', $this->replicationPolicyEventPayload($policy), 'replication-policy-deleted-' . $policy->id . '-' . Dates::now());
        return ['id' => $policy->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function syncReplicationPolicy(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $policy = $this->findReplicationPolicyOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_replication_policy', 'sync', $this->replicationPolicyObject($policy->toArray()));
        if (!$policy->active) throw HttpException::conflict('This replication policy is paused.', 'replication_policy_inactive');
        if ($policy->sourceSiteId === '' || $this->repo->findSite($policy->sourceSiteId) === null) throw HttpException::validation(['sourceSiteId' => 'Choose an existing source Skywriter site.']);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, kind: 'replication', status: 'pending',
            details: ['replicationPolicyId' => $policy->id, 'sourceSiteId' => $policy->sourceSiteId, 'targetSiteIds' => $policy->targetSiteIds],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $plan = $this->planService()->createPlan($ctx, [
            'type' => 'backup_restore', 'resourceType' => 'site', 'resourceId' => $policy->sourceSiteId, 'siteId' => $policy->sourceSiteId,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'replicationPolicyId' => $policy->id, 'kind' => 'replication'],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => 'replicate', 'type' => 'replication_sync', 'operationType' => 'replication.sync',
                'resourceType' => 'site', 'resourceId' => $policy->sourceSiteId, 'siteId' => $policy->sourceSiteId,
                'input' => array_filter([
                    'runId' => $run->id, 'replicationPolicyId' => $policy->id, 'sourceSiteId' => $policy->sourceSiteId,
                    'targetSiteIds' => $policy->targetSiteIds, 'resourceTypes' => $policy->resourceTypes,
                    'mode' => $policy->mode, 'direction' => $policy->direction, 'rpoSeconds' => $policy->rpoSeconds,
                    'batchSize' => $policy->batchSize, 'maxConcurrent' => $policy->maxConcurrent, 'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null && $v !== []),
            ]],
        ], true);
        $run->planId = (string) ($plan['id'] ?? '');
        $run->approvalId = (string) ($plan['approvalId'] ?? '');
        if ((string) ($plan['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['policy' => $this->replicationPolicyView($ctx, $policy), 'run' => $this->runView($ctx, $run)];
        }
        $run = $this->applyPlanOutcome($ctx, $run, $plan);
        $freshPolicy = $this->findReplicationPolicy($ctx, $policy->id) ?? $policy;
        return ['policy' => $this->replicationPolicyView($ctx, $freshPolicy), 'run' => $this->runView($ctx, $run)];
    }

    /** @param array<string, string> $errors */
    private function validateReplicationPolicyInput(AuthContextDTO $ctx, array $input, array &$errors, ?SkywriterReplicationPolicyDTO $existing = null): SkywriterReplicationPolicyDTO
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $resolved = $this->resolveScope($ctx, trim((string) ($input['scope'] ?? 'tenant')), (string) ($input['scopeId'] ?? ''), (string) ($input['siteId'] ?? ''), $errors);
        $sourceSiteId = trim((string) ($input['sourceSiteId'] ?? ''));
        if ($sourceSiteId === '' || $this->repo->findSite($sourceSiteId) === null) $errors['sourceSiteId'] = 'Choose an existing source Skywriter site.';
        $targets = $this->normalizeList($input['targetSiteIds'] ?? ($input['targetSiteId'] ?? []));
        $maxTargets = max(1, min(8, (int) ($this->limits()['maxReplicationTargets'] ?? 8)));
        if ($targets === []) $errors['targetSiteIds'] = 'Select at least one target Skywriter site.';
        elseif (count($targets) > $maxTargets) $errors['targetSiteIds'] = 'Select at most ' . $maxTargets . ' target sites.';
        foreach ($targets as $target) {
            if ($target === $sourceSiteId) $errors['targetSiteIds'] = 'The source site cannot also be a replication target.';
            elseif ($this->repo->findSite($target) === null) $errors['targetSiteIds'] = 'Select existing target Skywriter sites.';
        }
        $resourceTypes = $this->normalizeList($input['resourceTypes'] ?? []);
        $allowedResources = $this->configIds('backupResourceTypes');
        if ($resourceTypes === []) $errors['resourceTypes'] = 'Select at least one replication resource type.';
        foreach ($resourceTypes as $type) if (!in_array($type, $allowedResources, true)) { $errors['resourceTypes'] = 'Select valid replication resource types.'; break; }
        $mode = trim((string) ($input['mode'] ?? 'async'));
        if (!in_array($mode, $this->configIds('replicationModes'), true)) $errors['mode'] = 'Select a valid replication mode.';
        $direction = trim((string) ($input['direction'] ?? 'one_way'));
        if ($direction !== 'one_way') $errors['direction'] = 'Only one-way replication is supported; bidirectional multi-master writes are not allowed.';
        $maxRpo = max(1, min(604800, (int) ($this->limits()['maxRpoSeconds'] ?? 604800)));
        $rpo = $input['rpoSeconds'] ?? 900;
        if (!is_numeric($rpo) || (int) $rpo != $rpo || (int) $rpo < 1 || (int) $rpo > $maxRpo) $errors['rpoSeconds'] = 'RPO must be between 1 and ' . $maxRpo . ' seconds.';
        $batch = $input['batchSize'] ?? 10;
        if (!is_numeric($batch) || (int) $batch != $batch || (int) $batch < 1 || (int) $batch > 100) $errors['batchSize'] = 'Batch size must be between 1 and 100.';
        $concurrent = $input['maxConcurrent'] ?? 2;
        if (!is_numeric($concurrent) || (int) $concurrent != $concurrent || (int) $concurrent < 1 || (int) $concurrent > 20) $errors['maxConcurrent'] = 'Max concurrent must be between 1 and 20.';
        $now = Dates::now();
        return new SkywriterReplicationPolicyDTO(
            id: $existing?->id ?? '', tenantId: in_array($resolved['scope'], ['platform', 'site'], true) ? '' : $ctx->tenant->id,
            name: $name, description: $description, scope: $resolved['scope'], scopeId: $resolved['scopeId'],
            sourceSiteId: $sourceSiteId, targetSiteIds: $targets, resourceTypes: $resourceTypes, mode: $mode,
            direction: 'one_way', rpoSeconds: max(1, (int) $rpo), batchSize: max(1, (int) $batch),
            maxConcurrent: max(1, (int) $concurrent), active: $this->bool($input['active'] ?? true, true),
            status: $existing?->status ?? 'pending', lastSyncAt: $existing?->lastSyncAt ?? '',
            nextSyncAt: $existing?->nextSyncAt ?? '', lastLagSeconds: $existing?->lastLagSeconds ?? 0,
            lastRunStatus: $existing?->lastRunStatus ?? '', createdBy: $existing?->createdBy ?? '',
            updatedBy: $existing?->updatedBy ?? '', createdAt: $existing?->createdAt ?? $now, updatedAt: $now,
        );
    }

    private function saveReplicationPolicyByScope(SkywriterReplicationPolicyDTO $policy): void
    {
        if (in_array($policy->scope, ['platform', 'site'], true)) $this->repo->savePlatformReplicationPolicy($policy);
        else $this->repo->saveReplicationPolicy($policy);
    }

    private function findReplicationPolicy(AuthContextDTO $ctx, string $id): ?SkywriterReplicationPolicyDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformReplicationPolicy($id) ?? $this->repo->findReplicationPolicy($ctx->tenant->id, $id);
    }

    private function findReplicationPolicyOrFail(AuthContextDTO $ctx, string $id): SkywriterReplicationPolicyDTO
    {
        $policy = $this->findReplicationPolicy($ctx, $id);
        if ($policy === null) throw HttpException::notFound('Skywriter replication policy not found.', 'skywriter_replication_policy_not_found');
        return $policy;
    }

    /** @return array<string, mixed> */
    private function replicationPolicyEventPayload(SkywriterReplicationPolicyDTO $policy): array
    {
        return ['replicationPolicyId' => $policy->id, 'policyName' => $policy->name, 'scope' => $policy->scope, 'scopeId' => $policy->scopeId, 'sourceSiteId' => $policy->sourceSiteId, 'targetSiteIds' => $policy->targetSiteIds, 'mode' => $policy->mode, 'rpoSeconds' => $policy->rpoSeconds, 'status' => $policy->status, 'active' => $policy->active];
    }

    // ---------------------------------------------------------------- restore points

    /** @return array<string, mixed> */
    public function listRestorePoints(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $status = trim((string) ($filters['status'] ?? ''));
        $verification = trim((string) ($filters['verificationStatus'] ?? ''));
        $policyId = trim((string) ($filters['backupPolicyId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformRestorePoints(), $this->repo->restorePointsForTenant($ctx->tenant->id)) as $point) {
            if ($status !== '' && $point->status !== $status) continue;
            if ($verification !== '' && $point->verificationStatus !== $verification) continue;
            if ($policyId !== '' && $point->backupPolicyId !== $policyId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$point->id, $point->backupPolicyId, $point->siteId, $point->externalId, $point->manifestChecksum, $point->status, $point->verificationStatus])), $search)) continue;
            $rows[] = $this->restorePointView($ctx, $point);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['status' => $status, 'verificationStatus' => $verification, 'backupPolicyId' => $policyId, 'search' => $search], 'permissions' => ['canVerify' => $this->authorization->can($ctx, 'skywriter_restore_point', 'verify', ['id' => 'restore-points', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant'])], 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showRestorePoint(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->restorePointView($ctx, $this->findRestorePointOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function deleteRestorePoint(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $point = $this->findRestorePointOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_restore_point', 'delete', $this->restorePointObject($point->toArray()));
        if (in_array($point->scope, ['platform', 'site'], true)) $this->repo->deletePlatformRestorePoint($point->id);
        else $this->repo->deleteRestorePoint($ctx->tenant->id, $point->id);
        return ['id' => $point->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function verifyRestorePoint(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $point = $this->findRestorePointOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_restore_point', 'verify', $this->restorePointObject($point->toArray()));
        $this->assertRestorePointUsable($point, false);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $siteId = $this->resolvePointSite($point);
        if ($siteId === '') throw HttpException::validation(['siteId' => 'The restore point has no Skywriter site for verification.']);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, restorePointId: $point->id, kind: 'verify', status: 'pending',
            details: ['backupPolicyId' => $point->backupPolicyId, 'siteId' => $siteId],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $plan = $this->planService()->createPlan($ctx, [
            'type' => 'backup_restore', 'resourceType' => 'site', 'resourceId' => $siteId, 'siteId' => $siteId,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'restorePointId' => $point->id, 'kind' => 'verify'],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => 'verify', 'type' => 'restore_verify', 'operationType' => 'restore.verify',
                'resourceType' => 'site', 'resourceId' => $siteId, 'siteId' => $siteId,
                'input' => array_filter([
                    'runId' => $run->id, 'restorePointId' => $point->id, 'backupPolicyId' => $point->backupPolicyId,
                    'siteId' => $siteId, 'manifestChecksum' => $point->manifestChecksum, 'externalId' => $point->externalId,
                    'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null && $v !== []),
            ]],
        ], true);
        $run->planId = (string) ($plan['id'] ?? '');
        $run = $this->applyPlanOutcome($ctx, $run, $plan);
        $fresh = $this->findRestorePointOrFail($ctx, $point->id);
        return ['restorePoint' => $this->restorePointView($ctx, $fresh), 'run' => $this->runView($ctx, $run)];
    }

    private function resolvePointSite(SkywriterRestorePointDTO $point): string
    {
        if ($point->siteId !== '' && $this->repo->findSite($point->siteId) !== null) return $point->siteId;
        $sites = $this->repo->sites();
        return $sites !== [] ? $sites[0]->id : '';
    }

    private function assertRestorePointUsable(SkywriterRestorePointDTO $point, bool $requireVerified = true): void
    {
        if ($point->verificationStatus === 'missing' || $point->status === 'failed' && $point->externalId === '') {
            throw HttpException::conflict('The restore point is missing and cannot be used safely.', 'restore_point_missing', ['restorePointId' => $point->id]);
        }
        if ($point->verificationStatus === 'corrupt') {
            throw HttpException::conflict('The restore point failed its checksum or manifest verification.', 'restore_point_corrupt', ['restorePointId' => $point->id]);
        }
        if ($point->verificationStatus === 'expired' || $point->status === 'expired' || ($point->expiresAt !== '' && strtotime($point->expiresAt) !== false && strtotime($point->expiresAt) < time())) {
            throw HttpException::conflict('The restore point has expired.', 'restore_point_expired', ['restorePointId' => $point->id]);
        }
        if ($point->verificationStatus === 'failed' || ($point->status === 'failed' && $point->verificationStatus !== 'unverified')) {
            throw HttpException::conflict('The restore point failed verification and cannot be used.', 'restore_point_invalid', ['restorePointId' => $point->id]);
        }
        if ($point->manifestChecksum === '' || preg_match('/^[a-f0-9]{64}$/', strtolower($point->manifestChecksum)) !== 1) {
            throw HttpException::conflict('The restore point is missing a valid SHA-256 manifest checksum.', 'restore_point_checksum_invalid', ['restorePointId' => $point->id]);
        }
        if (!$requireVerified) return;
        if ($point->verificationStatus !== 'verified') {
            throw HttpException::conflict('Verify the restore point before using it for recovery.', 'restore_point_unverified', ['restorePointId' => $point->id]);
        }
    }

    private function findRestorePoint(AuthContextDTO $ctx, string $id): ?SkywriterRestorePointDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformRestorePoint($id) ?? $this->repo->findRestorePoint($ctx->tenant->id, $id);
    }

    private function findRestorePointOrFail(AuthContextDTO $ctx, string $id): SkywriterRestorePointDTO
    {
        $point = $this->findRestorePoint($ctx, $id);
        if ($point === null) throw HttpException::notFound('Skywriter restore point not found.', 'skywriter_restore_point_not_found');
        return $point;
    }

    private function saveRestorePointByScope(SkywriterRestorePointDTO $point): void
    {
        if (in_array($point->scope, ['platform', 'site'], true)) $this->repo->savePlatformRestorePoint($point);
        else $this->repo->saveRestorePoint($point);
    }

    // ---------------------------------------------------------------- recovery plans and runs

    /** @return array<string, mixed> */
    public function listRecoveryPlans(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $scope = trim((string) ($filters['scope'] ?? ''));
        $planType = trim((string) ($filters['planType'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach (array_merge($this->repo->platformRecoveryPlans(), $this->repo->recoveryPlansForTenant($ctx->tenant->id)) as $plan) {
            if ($scope !== '' && $plan->scope !== $scope) continue;
            if ($planType !== '' && $plan->planType !== $planType) continue;
            if ($status !== '' && $plan->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$plan->id, $plan->name, $plan->planType, $plan->status, $plan->sourceSiteId, $plan->targetSiteId])), $search)) continue;
            $rows[] = $this->recoveryPlanView($ctx, $plan);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['scope' => $scope, 'planType' => $planType, 'status' => $status, 'search' => $search], 'permissions' => $this->recoveryPermissions($ctx), 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showRecoveryPlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createRecoveryPlan(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $scopeRequest = trim((string) ($input['scope'] ?? 'tenant'));
        $baseObject = ['id' => 'new', 'tenantId' => $ctx->tenant->id, 'scope' => $scopeRequest, 'scopeId' => trim((string) ($input['scopeId'] ?? '')), 'siteId' => trim((string) ($input['sourceSiteId'] ?? '')), 'planType' => trim((string) ($input['planType'] ?? 'system_restore'))];
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'create', $baseObject);
        $errors = [];
        $plan = $this->validateRecoveryPlanInput($ctx, $input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $limitKey = in_array($plan->scope, ['platform', 'site'], true) ? 'maxPlatformPolicies' : 'maxRecoveryPlansPerTenant';
        $count = in_array($plan->scope, ['platform', 'site'], true) ? count($this->repo->platformRecoveryPlans()) : count($this->repo->recoveryPlansForTenant($ctx->tenant->id));
        if ($count >= max(1, (int) ($this->limits()[$limitKey] ?? 50))) throw HttpException::conflict('The recovery plan limit has been reached.', 'recovery_limit_exceeded');
        $now = Dates::now();
        $plan->id = Ids::new('swrcp');
        $plan->createdBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedBy = $plan->createdBy;
        $plan->createdAt = $now; $plan->updatedAt = $now;
        $this->saveRecoveryPlanByScope($plan);
        $this->publish($ctx, 'recovery_plan.created', $this->recoveryPlanEventPayload($plan), 'recovery-plan-created-' . $plan->id);
        return $this->recoveryPlanView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function updateRecoveryPlan(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $existing = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'update', $this->recoveryPlanObject($existing->toArray()));
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $plan = $this->validateRecoveryPlanInput($ctx, $merged, $errors, $existing);
        if ($errors !== []) throw HttpException::validation($errors);
        if ($existing->scope !== $plan->scope) throw HttpException::validation(['scope' => 'Create a new recovery plan to change its scope.']);
        foreach (['id', 'tenantId', 'status', 'lastDrillRunId', 'lastDrillAt', 'lastDrillStatus', 'lastRunId', 'lastRunAt', 'lastRunStatus', 'currentRunId', 'planId', 'approvalId', 'createdBy', 'createdAt'] as $preserve) {
            $plan->{$preserve} = $existing->{$preserve};
        }
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now();
        $this->saveRecoveryPlanByScope($plan);
        $this->publish($ctx, 'recovery_plan.updated', $this->recoveryPlanEventPayload($plan), 'recovery-plan-updated-' . $plan->id . '-' . $plan->updatedAt);
        return $this->recoveryPlanView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function deleteRecoveryPlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'delete', $this->recoveryPlanObject($plan->toArray()));
        if ($plan->currentRunId !== '') {
            $run = $this->repo->findRecoveryRun($ctx->tenant->id, $plan->currentRunId);
            if ($run !== null && in_array($run->status, ['pending', 'awaiting_approval', 'running'], true)) {
                throw HttpException::conflict('Complete or fail the active recovery run before deleting this plan.', 'invalid_recovery_state', ['runId' => $run->id, 'status' => $run->status]);
            }
        }
        if (in_array($plan->scope, ['platform', 'site'], true)) $this->repo->deletePlatformRecoveryPlan($plan->id);
        else $this->repo->deleteRecoveryPlan($ctx->tenant->id, $plan->id);
        $this->publish($ctx, 'recovery_plan.deleted', $this->recoveryPlanEventPayload($plan), 'recovery-plan-deleted-' . $plan->id . '-' . Dates::now());
        return ['id' => $plan->id, 'deleted' => true];
    }

    /** @param array<string, string> $errors */
    private function validateRecoveryPlanInput(AuthContextDTO $ctx, array $input, array &$errors, ?SkywriterRecoveryPlanDTO $existing = null): SkywriterRecoveryPlanDTO
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $resolved = $this->resolveScope($ctx, trim((string) ($input['scope'] ?? 'tenant')), (string) ($input['scopeId'] ?? ''), (string) ($input['siteId'] ?? ''), $errors);
        $planType = trim((string) ($input['planType'] ?? 'system_restore'));
        if (!in_array($planType, $this->configIds('recoveryPlanTypes'), true)) $errors['planType'] = 'Select a valid recovery plan type.';
        $sourceSiteId = trim((string) ($input['sourceSiteId'] ?? $resolved['siteId']));
        $targetSiteId = trim((string) ($input['targetSiteId'] ?? ''));
        if (in_array($planType, ['site_failover', 'site_failback'], true)) {
            if (!in_array($resolved['scope'], ['platform', 'site'], true)) $errors['scope'] = 'Site failover and failback plans require platform or site scope.';
            if ($sourceSiteId === '' || $this->repo->findSite($sourceSiteId) === null) $errors['sourceSiteId'] = 'Choose the primary Skywriter site.';
            if ($targetSiteId === '' || $this->repo->findSite($targetSiteId) === null) $errors['targetSiteId'] = 'Choose the recovery target Skywriter site.';
            if ($sourceSiteId !== '' && $sourceSiteId === $targetSiteId) $errors['targetSiteId'] = 'The recovery target site must differ from the primary site.';
        } else {
            if ($sourceSiteId !== '' && $this->repo->findSite($sourceSiteId) === null) $errors['sourceSiteId'] = 'Choose an existing Skywriter site.';
            if ($targetSiteId !== '' && $this->repo->findSite($targetSiteId) === null) $errors['targetSiteId'] = 'Choose an existing Skywriter site.';
        }
        $restorePointId = trim((string) ($input['restorePointId'] ?? ''));
        $restorePoint = $restorePointId !== '' ? $this->findRestorePoint($ctx, $restorePointId) : null;
        if ($restorePoint === null) {
            $errors['restorePointId'] = 'Choose an existing Skywriter restore point.';
        } else {
            try {
                $this->assertRestorePointUsable($restorePoint, false);
            } catch (HttpException $e) {
                $errors['restorePointId'] = $e->getMessage();
            }
        }
        $backupPolicyId = trim((string) ($input['backupPolicyId'] ?? ''));
        if ($backupPolicyId !== '' && $this->findBackupPolicy($ctx, $backupPolicyId) === null) $errors['backupPolicyId'] = 'Choose an existing Skywriter backup policy.';
        $replicationPolicyId = trim((string) ($input['replicationPolicyId'] ?? ''));
        if ($replicationPolicyId !== '' && $this->findReplicationPolicy($ctx, $replicationPolicyId) === null) $errors['replicationPolicyId'] = 'Choose an existing Skywriter replication policy.';
        $maxRpo = max(1, min(604800, (int) ($this->limits()['maxRpoSeconds'] ?? 604800)));
        $maxRto = max(1, min(604800, (int) ($this->limits()['maxRtoSeconds'] ?? 604800)));
        $rpo = $input['objectiveRpoSeconds'] ?? 900;
        if (!is_numeric($rpo) || (int) $rpo != $rpo || (int) $rpo < 1 || (int) $rpo > $maxRpo) $errors['objectiveRpoSeconds'] = 'Objective RPO must be between 1 and ' . $maxRpo . ' seconds.';
        $rto = $input['objectiveRtoSeconds'] ?? 3600;
        if (!is_numeric($rto) || (int) $rto != $rto || (int) $rto < 1 || (int) $rto > $maxRto) $errors['objectiveRtoSeconds'] = 'Objective RTO must be between 1 and ' . $maxRto . ' seconds.';
        $preconditions = $this->normalizeList($input['preconditions'] ?? []);
        $checks = $this->normalizeList($input['checks'] ?? []);
        // Keep explicit safe preconditions/checks bounded.
        $preconditions = array_slice(array_map(static fn (string $v): string => mb_substr($v, 0, 240), $preconditions), 0, 20);
        $checks = array_slice(array_map(static fn (string $v): string => mb_substr($v, 0, 240), $checks), 0, 20);
        $now = Dates::now();
        return new SkywriterRecoveryPlanDTO(
            id: $existing?->id ?? '', tenantId: in_array($resolved['scope'], ['platform', 'site'], true) ? '' : $ctx->tenant->id,
            name: $name, description: $description, scope: $resolved['scope'], scopeId: $resolved['scopeId'],
            planType: $planType, sourceSiteId: $sourceSiteId, targetSiteId: $targetSiteId,
            backupPolicyId: $backupPolicyId, replicationPolicyId: $replicationPolicyId, restorePointId: $restorePointId,
            objectiveRpoSeconds: max(1, (int) $rpo), objectiveRtoSeconds: max(1, (int) $rto),
            preconditions: $preconditions, checks: $checks, status: $existing?->status ?? 'planned',
            createdBy: $existing?->createdBy ?? '', updatedBy: $existing?->updatedBy ?? '',
            createdAt: $existing?->createdAt ?? $now, updatedAt: $now,
        );
    }

    /** @return array<string, mixed> */
    public function listRecoveryRuns(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $kind = trim((string) ($filters['kind'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $planId = trim((string) ($filters['recoveryPlanId'] ?? ''));
        $restorePointId = trim((string) ($filters['restorePointId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach ($this->repo->recoveryRunsForTenant($ctx->tenant->id) as $run) {
            if ($kind !== '' && $run->kind !== $kind) continue;
            if ($status !== '' && $run->status !== $status) continue;
            if ($planId !== '' && $run->recoveryPlanId !== $planId) continue;
            if ($restorePointId !== '' && $run->restorePointId !== $restorePointId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$run->id, $run->kind, $run->status, $run->recoveryPlanId, $run->restorePointId, $run->summary, $run->error])), $search)) continue;
            $rows[] = $this->runView($ctx, $run);
        }
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['kind' => $kind, 'status' => $status, 'recoveryPlanId' => $planId, 'restorePointId' => $restorePointId, 'search' => $search], 'options' => $this->options()];
    }

    /** @return array<string, mixed> */
    public function showRecoveryRun(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        return $this->runView($ctx, $this->findRunOrFail($ctx, $id));
    }

    private function assertNoActiveRecoveryRun(AuthContextDTO $ctx, SkywriterRecoveryPlanDTO $plan): void
    {
        if ($plan->currentRunId === '') return;
        $current = $this->repo->findRecoveryRun($ctx->tenant->id, $plan->currentRunId);
        if ($current === null) return;
        if (in_array($current->status, ['pending', 'awaiting_approval', 'running'], true)) {
            throw HttpException::conflict('A recovery run is already active for this plan.', 'invalid_recovery_state', ['runId' => $current->id, 'status' => $current->status]);
        }
    }

    /** @return array<string, mixed> */
    public function drillRecoveryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'drill', $this->recoveryPlanObject($plan->toArray()));
        $point = $this->findRestorePointOrFail($ctx, $plan->restorePointId);
        $this->assertRestorePointUsable($point, true);
        $this->assertNoActiveRecoveryRun($ctx, $plan);
        $siteId = $this->resolveRecoveryStepSite($plan, 'drill');
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, recoveryPlanId: $plan->id, restorePointId: $point->id,
            kind: 'drill', status: 'pending', objectiveRpoSeconds: $plan->objectiveRpoSeconds,
            objectiveRtoSeconds: $plan->objectiveRtoSeconds,
            details: ['siteId' => $siteId, 'sourceSiteId' => $plan->sourceSiteId, 'targetSiteId' => $plan->targetSiteId],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $planId = $this->createRecoveryPlanActionPlan($ctx, $run, $plan, 'drill', $siteId, $siteId, $simulate);
        $run->planId = (string) ($planId['id'] ?? ''); $run->approvalId = (string) ($planId['approvalId'] ?? ''); $run->updatedAt = Dates::now(); $this->saveRun($run);
        $plan->currentRunId = $run->id; $plan->planId = $run->planId; $plan->approvalId = $run->approvalId;
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now();
        $this->saveRecoveryPlanByScope($plan);
        if ((string) ($planId['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $this->saveRun($run);
            $plan->lastRunId = $run->id; $plan->lastRunAt = Dates::now(); $plan->lastRunStatus = 'awaiting_approval'; $this->saveRecoveryPlanByScope($plan);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['plan' => $this->recoveryPlanView($ctx, $plan), 'run' => $this->runView($ctx, $run)];
        }
        $run = $this->applyPlanOutcome($ctx, $run, $planId);
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    /** @return array<string, mixed> */
    public function failoverRecoveryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'failover', $this->recoveryPlanObject($plan->toArray()));
        if ($plan->planType !== 'site_failover') throw HttpException::conflict('Only site failover plans can be failed over.', 'invalid_recovery_state', ['planType' => $plan->planType]);
        if (!in_array($plan->scope, ['platform', 'site'], true)) throw HttpException::conflict('Site failover requires a platform or site-scoped recovery plan.', 'invalid_recovery_state');
        $source = $plan->sourceSiteId !== '' ? $this->repo->findSite($plan->sourceSiteId) : null;
        $target = $plan->targetSiteId !== '' ? $this->repo->findSite($plan->targetSiteId) : null;
        if ($source === null || $target === null || $source->id === $target->id) throw HttpException::validation(['site' => 'Failover requires distinct existing primary and target sites.']);
        if ($source->fenced) throw HttpException::conflict('The primary site is already fenced.', 'site_already_fenced', ['siteId' => $source->id, 'fencingEpoch' => $source->fencingEpoch]);
        if ($target->fenced) throw HttpException::conflict('The recovery target site is already fenced.', 'site_already_fenced', ['siteId' => $target->id, 'fencingEpoch' => $target->fencingEpoch]);
        $point = $this->findRestorePointOrFail($ctx, $plan->restorePointId);
        $this->assertRestorePointUsable($point, true);
        $this->assertNoActiveRecoveryRun($ctx, $plan);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, recoveryPlanId: $plan->id, restorePointId: $point->id,
            kind: 'failover', status: 'pending', objectiveRpoSeconds: $plan->objectiveRpoSeconds,
            objectiveRtoSeconds: $plan->objectiveRtoSeconds,
            details: ['siteId' => $source->id, 'sourceSiteId' => $source->id, 'targetSiteId' => $target->id],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $planRecord = $this->planService()->createPlan($ctx, [
            'type' => 'site_recovery', 'resourceType' => 'site', 'resourceId' => $source->id, 'siteId' => $source->id,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'recoveryPlanId' => $plan->id, 'kind' => 'failover', 'sourceSiteId' => $source->id, 'targetSiteId' => $target->id],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => 'failover', 'type' => 'site_failover', 'operationType' => 'site.failover',
                'resourceType' => 'site', 'resourceId' => $source->id, 'siteId' => $source->id,
                'input' => array_filter([
                    'runId' => $run->id, 'recoveryPlanId' => $plan->id, 'restorePointId' => $point->id,
                    'sourceSiteId' => $source->id, 'targetSiteId' => $target->id,
                    'observedRpoSeconds' => $this->observedRpoSeconds($ctx, $plan), 'observedRtoSeconds' => 0,
                    'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null),
            ]],
        ], true);
        $run->planId = (string) ($planRecord['id'] ?? ''); $run->approvalId = (string) ($planRecord['approvalId'] ?? '');
        $plan->currentRunId = $run->id; $plan->planId = $run->planId; $plan->approvalId = $run->approvalId;
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now();
        if ((string) ($planRecord['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $plan->lastRunId = $run->id; $plan->lastRunAt = Dates::now(); $plan->lastRunStatus = 'awaiting_approval';
            $this->saveRecoveryPlanByScope($plan);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['plan' => $this->recoveryPlanView($ctx, $plan), 'run' => $this->runView($ctx, $run)];
        }
        $this->saveRecoveryPlanByScope($plan);
        $run = $this->applyPlanOutcome($ctx, $run, $planRecord);
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    /** @return array<string, mixed> */
    public function failbackRecoveryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'failback', $this->recoveryPlanObject($plan->toArray()));
        if (!in_array($plan->planType, ['site_failover', 'site_failback'], true)) throw HttpException::conflict('Only site failover/failback plans can be failed back.', 'invalid_recovery_state');
        if (!in_array($plan->scope, ['platform', 'site'], true)) throw HttpException::conflict('Site failback requires a platform or site-scoped recovery plan.', 'invalid_recovery_state');
        $primary = $plan->sourceSiteId !== '' ? $this->repo->findSite($plan->sourceSiteId) : null;
        $recovery = $plan->targetSiteId !== '' ? $this->repo->findSite($plan->targetSiteId) : null;
        if ($primary === null || $recovery === null || $primary->id === $recovery->id) throw HttpException::validation(['site' => 'Failback requires distinct existing primary and recovery sites.']);
        if (!$primary->fenced) throw HttpException::conflict('Failback requires the primary site to be fenced from a completed failover.', 'invalid_recovery_state', ['siteId' => $primary->id]);
        if ($recovery->fenced) throw HttpException::conflict('The recovery site is already fenced.', 'site_already_fenced', ['siteId' => $recovery->id]);
        $point = $this->findRestorePointOrFail($ctx, $plan->restorePointId);
        $this->assertRestorePointUsable($point, true);
        $this->assertNoActiveRecoveryRun($ctx, $plan);
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, recoveryPlanId: $plan->id, restorePointId: $point->id,
            kind: 'failback', status: 'pending', objectiveRpoSeconds: $plan->objectiveRpoSeconds,
            objectiveRtoSeconds: $plan->objectiveRtoSeconds,
            details: ['siteId' => $recovery->id, 'sourceSiteId' => $recovery->id, 'targetSiteId' => $primary->id],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $planRecord = $this->planService()->createPlan($ctx, [
            'type' => 'site_recovery', 'resourceType' => 'site', 'resourceId' => $recovery->id, 'siteId' => $recovery->id,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'recoveryPlanId' => $plan->id, 'kind' => 'failback', 'sourceSiteId' => $recovery->id, 'targetSiteId' => $primary->id],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => 'failback', 'type' => 'site_failback', 'operationType' => 'site.failback',
                'resourceType' => 'site', 'resourceId' => $recovery->id, 'siteId' => $recovery->id,
                'input' => array_filter([
                    'runId' => $run->id, 'recoveryPlanId' => $plan->id, 'restorePointId' => $point->id,
                    'sourceSiteId' => $recovery->id, 'targetSiteId' => $primary->id,
                    'observedRpoSeconds' => $this->observedRpoSeconds($ctx, $plan), 'observedRtoSeconds' => 0,
                    'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null),
            ]],
        ], true);
        $run->planId = (string) ($planRecord['id'] ?? ''); $run->approvalId = (string) ($planRecord['approvalId'] ?? '');
        $plan->currentRunId = $run->id; $plan->planId = $run->planId; $plan->approvalId = $run->approvalId;
        $plan->status = 'failing_back';
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now();
        if ((string) ($planRecord['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $plan->lastRunId = $run->id; $plan->lastRunAt = Dates::now(); $plan->lastRunStatus = 'awaiting_approval';
            $this->saveRecoveryPlanByScope($plan);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['plan' => $this->recoveryPlanView($ctx, $plan), 'run' => $this->runView($ctx, $run)];
        }
        $this->saveRecoveryPlanByScope($plan);
        $run = $this->applyPlanOutcome($ctx, $run, $planRecord);
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    /** @return array<string, mixed> */
    public function executeRecoveryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx); $this->requireFeature($ctx);
        $this->rejectSecretFields($input);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'execute', $this->recoveryPlanObject($plan->toArray()));
        if ($plan->planType !== 'system_restore' && !in_array($plan->scope, ['platform', 'site'], true)) {
            throw HttpException::conflict('This recovery plan cannot execute an in-place restore in its current state.', 'invalid_recovery_state');
        }
        $point = $this->findRestorePointOrFail($ctx, $plan->restorePointId);
        $this->assertRestorePointUsable($point, true);
        $this->assertNoActiveRecoveryRun($ctx, $plan);
        $siteId = $this->resolveRecoveryStepSite($plan, 'execute');
        $simulate = trim((string) ($input['simulate'] ?? ''));
        $this->validateSimulation($simulate, $input);
        $now = Dates::now();
        $run = new SkywriterRecoveryRunDTO(
            id: Ids::new('swrr'), tenantId: $ctx->tenant->id, recoveryPlanId: $plan->id, restorePointId: $point->id,
            kind: 'restore', status: 'pending', objectiveRpoSeconds: $plan->objectiveRpoSeconds,
            objectiveRtoSeconds: $plan->objectiveRtoSeconds,
            details: ['siteId' => $siteId, 'sourceSiteId' => $plan->sourceSiteId, 'targetSiteId' => $plan->targetSiteId],
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
        );
        $this->saveRun($run);
        $planRecord = $this->createRecoveryPlanActionPlan($ctx, $run, $plan, 'restore', $siteId, $siteId, $simulate);
        $run->planId = (string) ($planRecord['id'] ?? ''); $run->approvalId = (string) ($planRecord['approvalId'] ?? '');
        $plan->currentRunId = $run->id; $plan->planId = $run->planId; $plan->approvalId = $run->approvalId;
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now();
        if ((string) ($planRecord['status'] ?? '') === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $plan->lastRunId = $run->id; $plan->lastRunAt = Dates::now(); $plan->lastRunStatus = 'awaiting_approval';
            $this->saveRecoveryPlanByScope($plan);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return ['plan' => $this->recoveryPlanView($ctx, $plan), 'run' => $this->runView($ctx, $run)];
        }
        $this->saveRecoveryPlanByScope($plan);
        $run = $this->applyPlanOutcome($ctx, $run, $planRecord);
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function approveRecoveryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $plan = $this->findRecoveryPlanOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_recovery_plan', 'approve', $this->recoveryPlanObject($plan->toArray()));
        if ($plan->currentRunId === '') throw HttpException::conflict('This recovery plan has no run awaiting approval.', 'approval_not_found');
        $run = $this->repo->findRecoveryRun($ctx->tenant->id, $plan->currentRunId);
        if ($run === null) throw HttpException::notFound('Skywriter recovery run not found.', 'skywriter_recovery_run_not_found');
        if ($run->status !== 'awaiting_approval' || $run->planId === '') throw HttpException::conflict('This recovery run is not awaiting approval.', 'invalid_recovery_state', ['status' => $run->status]);
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject'], true)) throw HttpException::validation(['action' => 'Select approve or reject.']);
        $decided = $this->planService()->decidePlanApproval($ctx, $run->planId, ['action' => $action, 'note' => trim((string) ($input['note'] ?? $input['decisionNote'] ?? ''))]);
        $approval = is_array($decided['approval'] ?? null) ? $decided['approval'] : [];
        $approvalStatus = (string) ($approval['status'] ?? 'pending');
        $run->approvalId = (string) ($approval['id'] ?? $run->approvalId);
        $planView = is_array($decided['plan'] ?? null) ? $decided['plan'] : [];
        if ($approvalStatus === 'approved') {
            $this->publish($ctx, 'recovery.run_approved', $this->runEventPayload($run), 'recovery-run-approved-' . $run->id);
            $run = $this->applyPlanOutcome($ctx, $run, $planView);
        } elseif ($approvalStatus === 'rejected') {
            $run->status = 'failed'; $run->error = 'Recovery approval rejected.'; $run->completedAt = Dates::now(); $run->updatedAt = Dates::now();
            $this->saveRun($run);
            $plan->lastRunId = $run->id; $plan->lastRunAt = Dates::now(); $plan->lastRunStatus = 'failed'; $plan->status = 'failed';
            $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = Dates::now(); $this->saveRecoveryPlanByScope($plan);
            $this->publish($ctx, 'recovery.run_failed', $this->runEventPayload($run), 'recovery-run-failed-' . $run->id);
            $this->notifyRun($run, 'failed');
        } else {
            $run->updatedAt = Dates::now(); $this->saveRun($run);
        }
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    private function resolveRecoveryStepSite(SkywriterRecoveryPlanDTO $plan, string $kind): string
    {
        $candidate = match ($kind) {
            'execute' => $plan->targetSiteId !== '' ? $plan->targetSiteId : ($plan->sourceSiteId !== '' ? $plan->sourceSiteId : $plan->scopeId),
            default => $plan->sourceSiteId !== '' ? $plan->sourceSiteId : ($plan->targetSiteId !== '' ? $plan->targetSiteId : $plan->scopeId),
        };
        if ($candidate !== '' && $this->repo->findSite($candidate) !== null) return $candidate;
        $sites = $this->repo->sites();
        $siteId = $sites !== [] ? $sites[0]->id : '';
        if ($siteId === '') throw HttpException::validation(['siteId' => 'Create a Skywriter site before running a recovery action.']);
        return $siteId;
    }

    /** @return array<string, mixed> */
    private function createRecoveryPlanActionPlan(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, SkywriterRecoveryPlanDTO $plan, string $kind, string $resourceSiteId, string $planSiteId, string $simulate): array
    {
        $point = $this->findRestorePointOrFail($ctx, $plan->restorePointId);
        $stepType = match ($kind) {
            'drill' => 'restore_drill', 'restore' => 'restore_apply', default => 'restore_drill',
        };
        $operationType = match ($kind) {
            'drill' => 'restore.drill', 'restore' => 'restore.apply', default => 'restore.drill',
        };
        $planType = $kind === 'restore' ? 'site_recovery' : 'backup_restore';
        return $this->planService()->createPlan($ctx, [
            'type' => $planType, 'resourceType' => 'site', 'resourceId' => $planSiteId, 'siteId' => $planSiteId,
            'desiredGeneration' => 1, 'input' => ['runId' => $run->id, 'recoveryPlanId' => $plan->id, 'restorePointId' => $point->id, 'kind' => $kind],
            'rollbackOnFailure' => false,
            'steps' => [[
                'key' => $kind, 'type' => $stepType, 'operationType' => $operationType,
                'resourceType' => 'site', 'resourceId' => $resourceSiteId, 'siteId' => $resourceSiteId,
                'input' => array_filter([
                    'runId' => $run->id, 'recoveryPlanId' => $plan->id, 'restorePointId' => $point->id,
                    'backupPolicyId' => $plan->backupPolicyId, 'sourceSiteId' => $plan->sourceSiteId,
                    'targetSiteId' => $plan->targetSiteId, 'manifestChecksum' => $point->manifestChecksum,
                    'externalId' => $point->externalId,
                    'observedRpoSeconds' => $this->observedRpoSeconds($ctx, $plan), 'observedRtoSeconds' => 0,
                    'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null),
            ]],
        ], true);
    }

    private function observedRpoSeconds(AuthContextDTO $ctx, SkywriterRecoveryPlanDTO $plan): int
    {
        if ($plan->replicationPolicyId === '') return 0;
        $policy = $this->findReplicationPolicy($ctx, $plan->replicationPolicyId);
        return $policy?->lastLagSeconds ?? 0;
    }

    /** @return array<string, mixed> */
    private function finalizeRecoveryAction(AuthContextDTO $ctx, SkywriterRecoveryPlanDTO $plan, SkywriterRecoveryRunDTO $run): array
    {
        $planRecord = $run->planId !== '' ? $this->repo->findPlan($ctx->tenant->id, $run->planId) : null;
        $planView = $planRecord !== null ? $this->planService()->showPlan($ctx, $planRecord->id) : ['status' => 'failed', 'error' => 'Recovery plan record missing.', 'steps' => []];
        $run = $this->applyPlanOutcome($ctx, $run, $planView);
        return ['plan' => $this->recoveryPlanView($ctx, $this->findRecoveryPlanOrFail($ctx, $plan->id)), 'run' => $this->runView($ctx, $run)];
    }

    /** @param array<string, mixed> $planView @return SkywriterRecoveryRunDTO */
    private function applyPlanOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $planView): SkywriterRecoveryRunDTO
    {
        $run->planId = (string) ($run->planId !== '' ? $run->planId : ($planView['id'] ?? ''));
        $run->approvalId = (string) ($run->approvalId !== '' ? $run->approvalId : ($planView['approvalId'] ?? ''));
        $planStatus = (string) ($planView['status'] ?? 'failed');
        if ($planStatus === 'awaiting_approval') {
            $run->status = 'awaiting_approval'; $run->updatedAt = Dates::now(); $this->saveRun($run);
            $this->publish($ctx, 'recovery.run_requested', $this->runEventPayload($run), 'recovery-run-requested-' . $run->id);
            return $run;
        }
        $steps = is_array($planView['steps'] ?? null) ? $planView['steps'] : [];
        $first = is_array($steps[0] ?? null) ? $steps[0] : [];
        $operationId = (string) ($first['operationId'] ?? '');
        $operation = $operationId !== '' ? $this->repo->findOperation($ctx->tenant->id, $operationId) : null;
        if ($operationId !== '') $run->operationId = $operationId;
        $result = $operation !== null && is_array($operation->result) ? $operation->result : [];
        $run->startedAt = $run->startedAt !== '' ? $run->startedAt : Dates::now();

        if ($planStatus !== 'succeeded' || ($operation !== null && $operation->status !== 'succeeded')) {
            $error = $operation?->error ?: (string) ($planView['error'] ?? ($first['operationError'] ?? 'Recovery operation failed.'));
            $error = trim((string) $error);
            if ($error === '') $error = 'Recovery operation failed.';
            $run->status = 'failed'; $run->error = $error; $run->completedAt = Dates::now(); $run->updatedAt = Dates::now();
            $run->checks = $this->checksForRun($run, $result, false);
            $this->saveRun($run);
            $this->applyRunSideEffects($ctx, $run, $result, false, $error);
            $this->publish($ctx, 'recovery.run_failed', $this->runEventPayload($run), 'recovery-run-failed-' . $run->id);
            $this->notifyRun($run, 'failed');
            return $run;
        }

        $run->status = 'succeeded'; $run->completedAt = Dates::now(); $run->updatedAt = Dates::now();
        $run->summary = $this->summaryForRun($run, $result);
        $run->checks = $this->checksForRun($run, $result, true);
        if (is_array($result['recovery'] ?? null)) {
            $run->observedRpoSeconds = max(0, (int) ($result['recovery']['observedRpoSeconds'] ?? $run->observedRpoSeconds));
            $run->observedRtoSeconds = max(0, (int) ($result['recovery']['observedRtoSeconds'] ?? $run->observedRtoSeconds));
        }
        if (is_array($result['replication'] ?? null)) {
            $run->details['replication'] = $result['replication'];
            $run->observedRpoSeconds = max(0, (int) ($result['replication']['lagSeconds'] ?? 0));
        }
        $this->saveRun($run);
        $this->applyRunSideEffects($ctx, $run, $result, true, '');
        if ($run->status !== 'succeeded') {
            $this->saveRun($run);
            $this->publish($ctx, 'recovery.run_failed', $this->runEventPayload($run), 'recovery-run-failed-' . $run->id);
            $this->notifyRun($run, $run->status);
            return $run;
        }
        $this->publish($ctx, 'recovery.run_completed', $this->runEventPayload($run), 'recovery-run-completed-' . $run->id);
        $this->notifyRun($run, $run->status);
        return $run;
    }

    /** @return string[] */
    private function checksForRun(SkywriterRecoveryRunDTO $run, array $result, bool $succeeded): array
    {
        $checks = is_array($result['recovery']['checks'] ?? null) ? array_values(array_map('strval', $result['recovery']['checks'])) : [];
        if ($checks !== []) return $checks;
        if ($run->kind === 'verify') return ['checksum', 'manifest'];
        if (in_array($run->kind, ['drill', 'restore', 'failover', 'failback'], true)) {
            return $succeeded ? ['checksum', 'manifest', 'boot', 'network', 'dependencies'] : ['checksum'];
        }
        return [];
    }

    private function summaryForRun(SkywriterRecoveryRunDTO $run, array $result): string
    {
        if ($run->kind === 'backup') return 'Backup completed and restore point metadata recorded.';
        if ($run->kind === 'replication') {
            $rep = is_array($result['replication'] ?? null) ? $result['replication'] : [];
            return 'Replication synced; observed lag ' . max(0, (int) ($rep['lagSeconds'] ?? 0)) . ' seconds.';
        }
        if ($run->kind === 'verify') return 'Restore point checksum and manifest verified.';
        if ($run->kind === 'drill') return 'Non-destructive recovery drill completed.';
        if ($run->kind === 'failover') return 'Site failover completed and the old primary site fenced.';
        if ($run->kind === 'failback') return 'Site failback completed; primary site restored and recovery site fenced.';
        if ($run->kind === 'restore') return 'Restore operation completed.';
        return 'Recovery run completed.';
    }

    /** @param array<string, mixed> $result */
    private function applyRunSideEffects(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $result, bool $succeeded, string $error): void
    {
        if ($run->kind === 'backup') {
            $this->applyBackupOutcome($ctx, $run, $result, $succeeded, $error);
            return;
        }
        if ($run->kind === 'replication') {
            $this->applyReplicationOutcome($ctx, $run, $result, $succeeded, $error);
            return;
        }
        if ($run->kind === 'verify') {
            $this->applyVerifyOutcome($ctx, $run, $succeeded, $error);
            return;
        }
        if ($run->kind === 'drill') {
            $this->applyDrillOutcome($ctx, $run, $result, $succeeded, $error);
            return;
        }
        if (in_array($run->kind, ['failover', 'failback', 'restore'], true)) {
            $this->applyRecoveryActionOutcome($ctx, $run, $result, $succeeded, $error);
        }
    }

    /** @param array<string, mixed> $result */
    private function applyBackupOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $result, bool $succeeded, string $error): void
    {
        $policyId = (string) ($run->details['backupPolicyId'] ?? '');
        $policy = $this->findBackupPolicy($ctx, $policyId);
        $pointMeta = is_array($result['restorePoint'] ?? null) ? $result['restorePoint'] : [];
        $now = Dates::now();
        $point = null;
        if ($succeeded && $pointMeta !== []) {
            $verification = (string) ($pointMeta['verificationStatus'] ?? 'unverified');
            $pointStatus = (string) ($pointMeta['status'] ?? 'failed');
            $pointError = (string) ($pointMeta['error'] ?? '');
            $corruptOrMissing = in_array($verification, ['corrupt', 'missing'], true) || $pointStatus === 'failed';
            $siteId = (string) ($run->details['siteId'] ?? ($policy?->siteId ?? ''));
            $scope = $policy?->scope ?? 'tenant';
            $point = new SkywriterRestorePointDTO(
                id: Ids::new('swrp'), tenantId: in_array($scope, ['platform', 'site'], true) ? '' : $ctx->tenant->id,
                backupPolicyId: $policy?->id ?? '', scope: $scope, scopeId: $policy?->scopeId ?? '', siteId: $siteId,
                resourceTypes: $policy?->resourceTypes ?? [], provider: 'local', externalId: (string) ($pointMeta['externalId'] ?? ''),
                manifestChecksum: (string) ($pointMeta['manifestChecksum'] ?? ''), sizeBytes: (int) ($pointMeta['sizeBytes'] ?? 0),
                manifest: is_array($pointMeta['manifest'] ?? null) ? $pointMeta['manifest'] : [],
                status: $pointStatus, verificationStatus: $verification,
                generatedAt: (string) ($pointMeta['generatedAt'] ?? $now), expiresAt: (string) ($pointMeta['expiresAt'] ?? ''),
                immutable: (bool) ($pointMeta['immutable'] ?? true), offsite: (bool) ($pointMeta['offsite'] ?? false),
                secretRefId: $policy?->secretRefId ?? '', operationId: $run->operationId, error: $pointError,
                createdBy: $run->requestedBy, createdAt: $now, updatedAt: $now,
            );
            $this->saveRestorePointByScope($point);
            $run->restorePointId = $point->id;
            $this->saveRun($run);
            $this->publish($ctx, 'restore_point.created', $this->restorePointEventPayload($point), 'restore-point-created-' . $point->id);
            if ($corruptOrMissing) {
                $run->status = 'failed'; $run->error = $pointError !== '' ? $pointError : ($verification === 'missing' ? 'Restore point metadata is missing.' : 'Restore point checksum verification failed.');
                $run->completedAt = $now; $run->updatedAt = $now; $this->saveRun($run);
                $this->publish($ctx, 'restore_point.failed', $this->restorePointEventPayload($point) + ['error' => $run->error], 'restore-point-failed-' . $point->id);
            }
        }
        if ($policy !== null) {
            $effectiveStatus = ($succeeded && $run->status === 'succeeded') ? 'succeeded' : 'failed';
            $policy->lastRunAt = $now; $policy->lastRunStatus = $effectiveStatus;
            if ($point !== null) $policy->lastRestorePointId = $point->id;
            $policy->nextRunAt = $this->nextRunAt($policy->schedule, $now);
            $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = $now;
            $this->saveBackupPolicyByScope($policy);
        }
    }

    /** @param array<string, mixed> $result */
    private function applyReplicationOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $result, bool $succeeded, string $error): void
    {
        $policyId = (string) ($run->details['replicationPolicyId'] ?? '');
        $policy = $this->findReplicationPolicy($ctx, $policyId);
        if ($policy === null) return;
        $now = Dates::now();
        $rep = is_array($result['replication'] ?? null) ? $result['replication'] : [];
        $status = $succeeded ? (string) ($rep['status'] ?? 'in_sync') : 'failed';
        $policy->status = in_array($status, ['pending', 'syncing', 'in_sync', 'lagging', 'failed', 'paused'], true) ? $status : 'failed';
        $policy->lastSyncAt = $succeeded ? $now : $policy->lastSyncAt;
        $policy->lastLagSeconds = $succeeded ? max(0, (int) ($rep['lagSeconds'] ?? 0)) : $policy->lastLagSeconds;
        $policy->lastRunStatus = $succeeded ? 'succeeded' : 'failed';
        $policy->nextSyncAt = $this->nextRunAt('hourly', $now);
        $policy->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $policy->updatedAt = $now;
        $this->saveReplicationPolicyByScope($policy);
        if ($run->status === 'succeeded' && $policy->status === 'lagging') {
            $run->status = 'succeeded';
            $run->summary = 'Replication synced with lag ' . $policy->lastLagSeconds . ' seconds (RPO ' . $policy->rpoSeconds . ' seconds).';
            $this->saveRun($run);
        }
        $this->publish($ctx, 'replication_policy.synced', $this->replicationPolicyEventPayload($policy), 'replication-policy-synced-' . $policy->id . '-' . $run->id);
    }

    private function applyVerifyOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, bool $succeeded, string $error): void
    {
        if ($run->restorePointId === '') return;
        $point = $this->findRestorePoint($ctx, $run->restorePointId);
        if ($point === null) return;
        $now = Dates::now();
        if ($succeeded) {
            $point->status = 'succeeded'; $point->verificationStatus = 'verified'; $point->verifiedAt = $now; $point->error = '';
            $point->updatedAt = $now;
            $this->saveRestorePointByScope($point);
            $this->publish($ctx, 'restore_point.verified', $this->restorePointEventPayload($point), 'restore-point-verified-' . $point->id . '-' . $run->id);
        } else {
            $point->verificationStatus = 'failed'; $point->status = 'failed';
            $point->error = $error !== '' ? $error : 'Restore point verification failed.'; $point->updatedAt = $now;
            $this->saveRestorePointByScope($point);
            $this->publish($ctx, 'restore_point.failed', $this->restorePointEventPayload($point) + ['error' => $point->error], 'restore-point-failed-' . $point->id . '-' . $run->id);
        }
    }

    /** @param array<string, mixed> $result */
    private function applyDrillOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $result, bool $succeeded, string $error): void
    {
        if ($run->recoveryPlanId === '') return;
        $plan = $this->findRecoveryPlan($ctx, $run->recoveryPlanId);
        if ($plan === null) return;
        $now = Dates::now();
        $plan->lastDrillRunId = $run->id; $plan->lastDrillAt = $now; $plan->lastDrillStatus = $succeeded ? 'succeeded' : 'failed';
        $plan->lastRunId = $run->id; $plan->lastRunAt = $now; $plan->lastRunStatus = $succeeded ? 'succeeded' : 'failed';
        $plan->currentRunId = ''; $plan->planId = $run->planId; $plan->approvalId = $run->approvalId;
        if ($succeeded) {
            $plan->status = 'ready';
            $plan->checks = $run->checks !== [] ? $run->checks : $plan->checks;
        } else {
            $plan->status = 'failed';
        }
        $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = $now;
        $this->saveRecoveryPlanByScope($plan);
        $this->publish($ctx, $succeeded ? 'recovery.drill_completed' : 'recovery.drill_failed', [
            'recoveryPlanId' => $plan->id, 'planName' => $plan->name, 'runId' => $run->id,
            'status' => $succeeded ? 'succeeded' : 'failed', 'rpoSeconds' => $run->objectiveRpoSeconds,
            'rtoSeconds' => $run->objectiveRtoSeconds, 'observedRpoSeconds' => $run->observedRpoSeconds,
            'observedRtoSeconds' => $run->observedRtoSeconds, 'checks' => $run->checks, 'error' => $error,
        ], ($succeeded ? 'recovery-drill-completed-' : 'recovery-drill-failed-') . $run->id);
    }

    /** @param array<string, mixed> $result */
    private function applyRecoveryActionOutcome(AuthContextDTO $ctx, SkywriterRecoveryRunDTO $run, array $result, bool $succeeded, string $error): void
    {
        $plan = $run->recoveryPlanId !== '' ? $this->findRecoveryPlan($ctx, $run->recoveryPlanId) : null;
        $now = Dates::now();
        $effectiveStatus = $succeeded ? $run->status : 'failed';
        if ($succeeded && $run->kind === 'failover') {
            $sourceSiteId = (string) ($run->details['sourceSiteId'] ?? '');
            try {
                $this->setSiteFence($ctx, $sourceSiteId, true, 'dr_failover');
                if ($plan !== null) $plan->status = 'failed_over';
            } catch (\Throwable $e) {
                $run->status = 'partial'; $run->error = 'Failover executed but source-site fencing failed: ' . $e->getMessage();
                $run->completedAt = Dates::now(); $run->updatedAt = Dates::now(); $this->saveRun($run);
                if ($plan !== null) $plan->status = 'failed';
            }
        } elseif ($succeeded && $run->kind === 'failback') {
            $recoverySiteId = (string) ($run->details['sourceSiteId'] ?? '');
            $primarySiteId = (string) ($run->details['targetSiteId'] ?? '');
            try {
                $this->setSiteFence($ctx, $recoverySiteId, true, 'dr_failback');
                $this->setSiteFence($ctx, $primarySiteId, false, '');
                if ($plan !== null) $plan->status = 'ready';
            } catch (\Throwable $e) {
                $run->status = 'partial'; $run->error = 'Failback executed but site fencing transition failed: ' . $e->getMessage();
                $run->completedAt = Dates::now(); $run->updatedAt = Dates::now(); $this->saveRun($run);
                if ($plan !== null) $plan->status = 'failed';
            }
        } elseif ($succeeded && $run->kind === 'restore') {
            if ($plan !== null && $plan->status === 'planned') $plan->status = 'ready';
        } elseif (!$succeeded) {
            if ($plan !== null) $plan->status = 'failed';
        }
        if ($plan !== null) {
            $plan->lastRunId = $run->id; $plan->lastRunAt = $now; $plan->lastRunStatus = $run->status;
            $plan->currentRunId = in_array($run->status, ['pending', 'awaiting_approval', 'running'], true) ? $run->id : '';
            $plan->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $plan->updatedAt = $now;
            $this->saveRecoveryPlanByScope($plan);
            $eventType = match ([$run->kind, $run->status === 'succeeded']) {
                ['failover', true] => 'recovery.failover_completed',
                ['failback', true] => 'recovery.failback_completed',
                ['restore', true] => 'recovery.restore_completed',
                default => $run->status === 'succeeded' ? 'recovery.run_completed' : 'recovery.run_failed',
            };
            if ($eventType !== 'recovery.run_completed' && $eventType !== 'recovery.run_failed') {
                $this->publish($ctx, $eventType, [
                    'recoveryPlanId' => $plan->id, 'planName' => $plan->name, 'runId' => $run->id,
                    'kind' => $run->kind, 'status' => $run->status, 'planId' => $run->planId,
                    'approvalId' => $run->approvalId, 'error' => $error,
                ], $eventType . '-' . $run->id);
            }
        }
    }

    private function setSiteFence(AuthContextDTO $ctx, string $siteId, bool $fenced, string $reason): void
    {
        if ($siteId === '') return;
        $site = $this->repo->findSite($siteId);
        if ($site === null) throw HttpException::notFound('Skywriter site not found.', 'skywriter_site_not_found');
        if ($site->fenced === $fenced) return;
        $previousEpoch = $site->fencingEpoch;
        $site->fenced = $fenced;
        $site->fencingEpoch = max(1, $site->fencingEpoch + 1);
        $site->fencingReason = $fenced ? $reason : null;
        $site->updatedBy = $ctx->actorId() ?? $ctx->actorName();
        $site->updatedAt = Dates::now();
        $this->repo->saveSite($site);
        if ($fenced) {
            $this->publish($ctx, 'site.fenced', [
                'siteId' => $site->id, 'siteName' => $site->name, 'status' => $site->status,
                'fenced' => true, 'fencingEpoch' => $site->fencingEpoch, 'fencingReason' => $reason,
            ], 'site-fenced-' . $site->id . '-' . $site->fencingEpoch);
            $this->publish($ctx, 'recovery.fencing_applied', [
                'recoveryPlanId' => '', 'siteId' => $site->id, 'fenced' => true,
                'fencingEpoch' => $site->fencingEpoch, 'fencingReason' => $reason,
            ], 'recovery-fencing-' . $site->id . '-' . $site->fencingEpoch);
        } else {
            $this->publish($ctx, 'site.unfenced', [
                'siteId' => $site->id, 'siteName' => $site->name, 'status' => $site->status,
                'fenced' => false, 'fencingEpoch' => $site->fencingEpoch, 'previousFencingEpoch' => $previousEpoch,
            ], 'site-unfenced-' . $site->id . '-' . $site->fencingEpoch);
        }
    }

    private function saveRun(SkywriterRecoveryRunDTO $run): void
    {
        $this->repo->saveRecoveryRun($run, max(1, (int) ($this->limits()['maxRunsStored'] ?? 500)));
    }

    private function findRunOrFail(AuthContextDTO $ctx, string $id): SkywriterRecoveryRunDTO
    {
        $run = $this->repo->findRecoveryRun($ctx->tenant->id, trim($id));
        if ($run === null) throw HttpException::notFound('Skywriter recovery run not found.', 'skywriter_recovery_run_not_found');
        return $run;
    }

    private function findRecoveryPlan(AuthContextDTO $ctx, string $id): ?SkywriterRecoveryPlanDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findPlatformRecoveryPlan($id) ?? $this->repo->findRecoveryPlan($ctx->tenant->id, $id);
    }

    private function findRecoveryPlanOrFail(AuthContextDTO $ctx, string $id): SkywriterRecoveryPlanDTO
    {
        $plan = $this->findRecoveryPlan($ctx, $id);
        if ($plan === null) throw HttpException::notFound('Skywriter recovery plan not found.', 'skywriter_recovery_plan_not_found');
        return $plan;
    }

    private function saveRecoveryPlanByScope(SkywriterRecoveryPlanDTO $plan): void
    {
        if (in_array($plan->scope, ['platform', 'site'], true)) $this->repo->savePlatformRecoveryPlan($plan);
        else $this->repo->saveRecoveryPlan($plan);
    }

    /** @return array<string, mixed> */
    private function restorePointEventPayload(SkywriterRestorePointDTO $point): array
    {
        return ['restorePointId' => $point->id, 'backupPolicyId' => $point->backupPolicyId, 'siteId' => $point->siteId, 'status' => $point->status, 'verificationStatus' => $point->verificationStatus, 'manifestChecksum' => $point->manifestChecksum, 'scope' => $point->scope];
    }

    /** @return array<string, mixed> */
    private function recoveryPlanEventPayload(SkywriterRecoveryPlanDTO $plan): array
    {
        return ['recoveryPlanId' => $plan->id, 'planName' => $plan->name, 'scope' => $plan->scope, 'scopeId' => $plan->scopeId, 'planType' => $plan->planType, 'sourceSiteId' => $plan->sourceSiteId, 'targetSiteId' => $plan->targetSiteId, 'status' => $plan->status, 'restorePointId' => $plan->restorePointId];
    }

    /** @return array<string, mixed> */
    private function runEventPayload(SkywriterRecoveryRunDTO $run): array
    {
        return ['runId' => $run->id, 'recoveryPlanId' => $run->recoveryPlanId, 'restorePointId' => $run->restorePointId, 'kind' => $run->kind, 'status' => $run->status, 'planId' => $run->planId, 'approvalId' => $run->approvalId, 'operationId' => $run->operationId, 'error' => $run->error];
    }
}
