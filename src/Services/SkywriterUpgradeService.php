<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
use TinyTickets\Dto\SkywriterRolloutDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Policy-bounded rolling upgrade orchestration. Core validates targets,
 * compatibility, capacity, maintenance windows and batches, then delegates
 * all mutations to durable #101 plans and typed provider host.upgrade/
 * host.rollback plus #104 drain/migration operations. No external host-agent,
 * OS/package upgrade implementation or core self-upgrade runs here.
 */
final class SkywriterUpgradeService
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
            if (is_array($row) && is_scalar($row['id'] ?? null) && trim((string) $row['id']) !== '') $out[] = trim((string) $row['id']);
            elseif (is_scalar($row) && trim((string) $row) !== '') $out[] = trim((string) $row);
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

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) throw HttpException::forbidden('This deployment is read-only. Skywriter rollouts cannot be changed.', 'read_only');
    }

    private function assertCan(AuthContextDTO $ctx, string $operation, ?SkywriterRolloutDTO $rollout = null): void
    {
        $object = $rollout !== null ? ['id' => $rollout->id, 'tenantId' => $ctx->tenant->id] : ['id' => 'rollouts', 'tenantId' => $ctx->tenant->id];
        if (!$this->authorization->can($ctx, 'skywriter_rollout', $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter rollouts.');
        }
    }

    /** @return array<string, bool> */
    private function permissions(AuthContextDTO $ctx): array
    {
        $canManage = $this->authorization->can($ctx, 'skywriter_rollout', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]);
        return [
            'canManage' => $canManage,
            'canPause' => $this->authorization->can($ctx, 'skywriter_rollout', 'pause', ['id' => 'rollout', 'tenantId' => $ctx->tenant->id]),
            'canRollback' => $this->authorization->can($ctx, 'skywriter_rollout', 'rollback', ['id' => 'rollout', 'tenantId' => $ctx->tenant->id]),
            'canApprove' => $this->authorization->can($ctx, 'skywriter_rollout', 'approve', ['id' => 'rollout', 'tenantId' => $ctx->tenant->id]),
        ];
    }

    /** @return array<string, mixed> */
    private function planService(): SkywriterPlanService
    {
        $plans = $this->skywriter->planService();
        if ($plans === null) throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        return $plans;
    }

    /** @return array<string, mixed> */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
        }
    }

    private function notify(SkywriterRolloutDTO $rollout, string $status): void
    {
        if ($this->notifications === null || $rollout->requestedBy === '') return;
        try {
            $this->notifications->notifyUser($rollout->tenantId, $rollout->requestedBy, [
                'type' => 'skywriter_rollout_updated', 'appId' => 'skywriter',
                'entityType' => 'skywriter_rollout', 'entityId' => $rollout->id,
                'reference' => $rollout->name, 'title' => 'Skywriter rollout updated',
                'body' => $rollout->name . ' is now ' . $status . '.',
            ]);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function rolloutEventPayload(SkywriterRolloutDTO $rollout): array
    {
        return [
            'rolloutId' => $rollout->id, 'rolloutName' => $rollout->name, 'sourceType' => $rollout->sourceType,
            'sourceId' => $rollout->sourceId, 'strategy' => $rollout->strategy, 'status' => $rollout->status,
            'siteId' => $rollout->siteId, 'planId' => $rollout->planId, 'currentBatch' => $rollout->currentBatch,
            'totalBatches' => $rollout->totalBatches, 'successCount' => $rollout->successCount,
            'failedCount' => $rollout->failedCount, 'rolledBackCount' => $rollout->rolledBackCount,
            'error' => $rollout->error, 'failureReason' => $rollout->failureReason,
        ];
    }

    /** @return array<string, mixed> */
    private function rolloutView(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout): array
    {
        $raw = $rollout->toArray();
        $raw['strategyLabel'] = $this->labelFor('upgradeStrategies', $rollout->strategy);
        $raw['statusLabel'] = $this->labelFor('rolloutStatuses', $rollout->status);
        $raw['orderingLabel'] = $this->labelFor('rolloutOrderings', $rollout->ordering);
        $raw['drainPolicyLabel'] = $this->labelFor('drainPolicies', $rollout->drainPolicy);
        $raw['sourceName'] = $rollout->sourceType === 'host_image'
            ? ($this->repo->findHostImage($rollout->sourceId)?->name ?? $rollout->sourceId)
            : ($this->repo->findHostConfig($rollout->sourceId)?->name ?? $rollout->sourceId);
        $raw['targetImageName'] = $rollout->targetImageId !== '' ? ($this->repo->findHostImage($rollout->targetImageId)?->name ?? $rollout->targetImageId) : '';
        $raw['targetHostConfigName'] = $rollout->targetHostConfigId !== '' ? ($this->repo->findHostConfig($rollout->targetHostConfigId)?->name ?? $rollout->targetHostConfigId) : '';
        $raw['siteName'] = $rollout->siteId !== '' ? ($this->repo->findSite($rollout->siteId)?->name ?? '') : '';
        $raw['clusterName'] = $rollout->clusterId !== '' ? ($this->repo->findCluster($rollout->clusterId)?->name ?? '') : '';
        if ($rollout->planId !== '') {
            $plan = $this->repo->findPlan($ctx->tenant->id, $rollout->planId);
            if ($plan !== null) {
                $raw['currentPlanStatus'] = $plan->status;
                $raw['currentPlanError'] = $plan->error;
                $raw['currentPlanApprovalId'] = $plan->approvalId;
                $raw['currentPlanTypeLabel'] = $this->labelFor('planTypes', $plan->type);
            }
        }
        $hosts = [];
        $hostNames = [];
        foreach ($rollout->hostIds as $hostId) {
            if (!is_string($hostId) || $hostId === '') continue;
            $hostNames[$hostId] = $this->repo->findHost($hostId)?->name ?? $hostId;
        }
        foreach ($rollout->hosts as $row) {
            if (!is_array($row)) continue;
            $hostId = (string) ($row['hostId'] ?? '');
            if ($hostId !== '' && ((string) ($row['hostName'] ?? '')) === '') {
                $row['hostName'] = $hostNames[$hostId] ?? ($this->repo->findHost($hostId)?->name ?? '');
            }
            if ($hostId !== '' && ((string) ($row['hostName'] ?? '')) !== '') {
                $hostNames[$hostId] = (string) $row['hostName'];
            }
            $operationId = (string) ($row['operationId'] ?? '');
            if ($operationId !== '') {
                $operation = $this->repo->findOperation($ctx->tenant->id, $operationId);
                if ($operation !== null) {
                    $row['operationType'] = $operation->type;
                    $row['operationTypeLabel'] = $this->labelFor('operationTypes', $operation->type);
                }
            }
            $hosts[] = $row;
        }
        $raw['hosts'] = $hosts;
        $batches = [];
        foreach ($rollout->batches as $batch) {
            if (!is_array($batch)) continue;
            $batchHostIds = is_array($batch['hostIds'] ?? null) ? $batch['hostIds'] : [];
            $batch['hostNames'] = array_map(static fn ($hostId): string => (string) ($hostNames[(string) $hostId] ?? $hostId), $batchHostIds);
            $batchPlanId = (string) ($batch['planId'] ?? '');
            if ($batchPlanId !== '') {
                $batchPlan = $this->repo->findPlan($ctx->tenant->id, $batchPlanId);
                if ($batchPlan !== null) {
                    $batch['planTypeLabel'] = $this->labelFor('planTypes', $batchPlan->type);
                }
            }
            $batches[] = $batch;
        }
        $raw['batches'] = $batches;
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_rollout', ['id' => $rollout->id, 'tenantId' => $ctx->tenant->id]);
        return $raw;
    }

    /** @return array<string, mixed> */
    public function listRollouts(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'read');
        $status = trim((string) ($filters['status'] ?? ''));
        $strategy = trim((string) ($filters['strategy'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->rolloutsForTenant($ctx->tenant->id) as $rollout) {
            if ($status !== '' && $rollout->status !== $status) continue;
            if ($strategy !== '' && $rollout->strategy !== $strategy) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$rollout->id, $rollout->name, $rollout->sourceType, $rollout->sourceId, $rollout->strategy, $rollout->status])), $search)) continue;
            $items[] = $this->rolloutView($ctx, $rollout);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['status' => $status, 'strategy' => $strategy, 'search' => $search],
            'permissions' => $this->permissions($ctx),
            'options' => $this->options(),
        ];
    }

    /** @return array<string, mixed> */
    public function showRollout(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'read');
        $rollout = $this->repo->findRollout($ctx->tenant->id, trim($id));
        if ($rollout === null) throw HttpException::notFound('Skywriter rollout not found.', 'skywriter_rollout_not_found');
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'strategies' => $this->config()['upgradeStrategies'] ?? [],
            'orderings' => $this->config()['rolloutOrderings'] ?? [],
            'drainPolicies' => $this->config()['drainPolicies'] ?? [],
            'migrationModes' => $this->config()['migrationModes'] ?? [],
            'imageFormats' => $this->config()['hostImageFormats'] ?? [],
            'limits' => $this->config()['rollouts'] ?? [],
        ];
    }

    /** @param array<string, mixed> $input @param array<string, string> $errors @return array<string, mixed> */
    private function normalizeWindow(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === '' || $raw === []) return [];
        if (!is_array($raw)) { $errors['maintenanceWindow'] = 'Maintenance window must be an object.'; return []; }
        $mode = trim((string) ($raw['mode'] ?? 'immediate'));
        if (!in_array($mode, $this->configIds('maintenanceWindowModes', ['immediate', 'scheduled', 'recurring', 'blackout']), true)) {
            $errors['maintenanceWindow.mode'] = 'Select a valid maintenance window mode.';
        }
        $window = ['mode' => $mode];
        $timezone = trim((string) ($raw['timezone'] ?? 'UTC')) ?: 'UTC';
        if (!in_array($timezone, timezone_identifiers_list(), true) && !in_array(strtoupper($timezone), ['UTC', 'GMT'], true)) {
            $errors['maintenanceWindow.timezone'] = 'Enter a valid timezone identifier.';
        } else {
            $window['timezone'] = $timezone;
        }
        foreach (['startAt', 'endAt'] as $key) {
            $value = trim((string) ($raw[$key] ?? ''));
            if ($value === '') continue;
            if (strlen($value) > 60 || strtotime($value) === false) $errors['maintenanceWindow.' . $key] = 'Enter a valid ISO date/time.';
            else $window[$key] = Dates::normalize($value);
        }
        if (isset($raw['durationSeconds']) && $raw['durationSeconds'] !== '' && $raw['durationSeconds'] !== null) {
            $duration = (int) $raw['durationSeconds'];
            if ($duration < 1 || $duration > 2592000) $errors['maintenanceWindow.durationSeconds'] = 'Duration must be between 1 and 2592000 seconds.';
            elseif (isset($window['startAt']) && !isset($window['endAt'])) $window['endAt'] = Dates::addSeconds($window['startAt'], $duration);
        }
        if (in_array($mode, ['scheduled', 'recurring'], true) && (!isset($window['startAt']) || !isset($window['endAt']))) {
            $errors['maintenanceWindow'] = 'Scheduled and recurring maintenance windows need startAt and endAt.';
        }
        if (isset($window['startAt'], $window['endAt'])) {
            $span = Dates::diffMs($window['startAt'], $window['endAt']);
            if ($span <= 0) $errors['maintenanceWindow.endAt'] = 'Maintenance window end must be after start.';
            elseif ($span > 7 * 86400 * 1000) $errors['maintenanceWindow.endAt'] = 'Maintenance window may span at most 7 days.';
        }
        return $window;
    }

    private function windowBlocks(array $window): string
    {
        if ($window === []) return '';
        $mode = (string) ($window['mode'] ?? 'immediate');
        if ($mode === 'blackout') return 'maintenance_window_blocked';
        if (in_array($mode, ['scheduled', 'recurring'], true)) {
            $start = isset($window['startAt']) ? strtotime((string) $window['startAt']) : false;
            $end = isset($window['endAt']) ? strtotime((string) $window['endAt']) : false;
            if ($start === false || $end === false || time() < $start || time() > $end) return 'maintenance_window_closed';
        }
        return '';
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function createInternal(AuthContextDTO $ctx, string $sourceType, string $sourceId, array $input, bool $preview = false): array
    {
        $this->requireEnabled($ctx);
        if (!$preview) {
            $this->assertWritable();
            $this->skywriter->assertControlPlaneAvailable($ctx);
        }
        $this->assertCan($ctx, 'create');
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_PLANS);
        $limits = is_array($this->config()['rollouts'] ?? null) ? $this->config()['rollouts'] : [];
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Display name must be between 2 and 120 characters.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $source = $sourceType === 'host_image' ? $this->repo->findHostImage($sourceId) : $this->repo->findHostConfig($sourceId);
        if ($source === null) throw HttpException::notFound($sourceType === 'host_image' ? 'Skywriter host image not found.' : 'Skywriter host config not found.');
        $targetImageId = $sourceType === 'host_image' ? $sourceId : trim((string) ($input['targetImageId'] ?? ($source->imageId ?? '')));
        $targetImage = $targetImageId !== '' ? $this->repo->findHostImage($targetImageId) : null;
        if ($sourceType === 'host_image' && $targetImage === null) $errors['targetImageId'] = 'Choose an existing Skywriter host image.';
        if ($sourceType === 'host_config' && $targetImageId !== '' && $targetImage === null) $errors['targetImageId'] = 'Choose an existing Skywriter host image.';
        $strategy = trim((string) ($input['strategy'] ?? 'rolling'));
        if (!in_array($strategy, $this->configIds('upgradeStrategies', SkywriterRolloutDTO::STRATEGIES), true)) $errors['strategy'] = 'Select a valid upgrade strategy.';
        $scope = trim((string) ($input['scope'] ?? 'site'));
        if (!in_array($scope, ['site', 'cluster', 'hosts'], true)) $errors['scope'] = 'Select site, cluster or hosts scope.';
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $clusterId = trim((string) ($input['clusterId'] ?? ''));
        $hostIdsInput = $input['hostIds'] ?? [];
        if (is_string($hostIdsInput)) $hostIdsInput = array_values(array_filter(array_map('trim', explode(',', $hostIdsInput)), static fn (string $v): bool => $v !== ''));
        $hostIdFilter = [];
        if (is_array($hostIdsInput)) {
            foreach ($hostIdsInput as $hostId) {
                $hostId = is_scalar($hostId) ? trim((string) $hostId) : '';
                if ($hostId !== '' && !in_array($hostId, $hostIdFilter, true)) $hostIdFilter[] = $hostId;
            }
        }
        if ($sourceType === 'host_config') {
            if ($source->siteId !== null && $source->siteId !== '') $siteId = $siteId !== '' ? $siteId : (string) $source->siteId;
            if ($source->clusterId !== null && $source->clusterId !== '') $clusterId = $clusterId !== '' ? $clusterId : (string) $source->clusterId;
            if ($source->hostId !== null && $source->hostId !== '' && $hostIdFilter === []) $hostIdFilter = [$source->hostId];
        }
        if ($scope === 'site' && ($siteId === '' || $this->repo->findSite($siteId) === null)) $errors['siteId'] = 'Choose an existing Skywriter site.';
        if ($scope === 'cluster') {
            $cluster = $clusterId !== '' ? $this->repo->findCluster($clusterId) : null;
            if ($cluster === null) $errors['clusterId'] = 'Choose an existing Skywriter cluster.';
            elseif ($siteId !== '' && $cluster->siteId !== $siteId) $errors['siteId'] = 'The cluster belongs to a different site.';
            elseif ($siteId === '') $siteId = $cluster->siteId;
        }
        if ($scope === 'hosts' && $hostIdFilter === []) $errors['hostIds'] = 'Select at least one target host.';
        $ordering = trim((string) ($input['ordering'] ?? 'name'));
        if (!in_array($ordering, $this->configIds('rolloutOrderings', SkywriterRolloutDTO::ORDERINGS), true)) $errors['ordering'] = 'Select a valid host ordering.';
        $intVal = static function (string $key, int $default, int $min, int $max) use ($input, &$errors): int {
            $raw = $input[$key] ?? $default;
            if (!is_numeric($raw) || (int) $raw != $raw || (int) $raw < $min || (int) $raw > $max) {
                $errors[$key] = ucfirst(str_replace('_', ' ', $key)) . ' must be between ' . $min . ' and ' . $max . '.';
                return $default;
            }
            return (int) $raw;
        };
        $maxTargets = max(1, (int) ($limits['maxTargetsPerRollout'] ?? 100));
        $maxConcurrentLimit = max(1, (int) ($limits['maxConcurrentLimit'] ?? 20));
        $batchSize = $intVal('batchSize', (int) ($limits['defaultBatchSize'] ?? 1), 1, $maxTargets);
        $canaryCount = $intVal('canaryCount', 1, 1, $maxTargets);
        $maxConcurrent = $intVal('maxConcurrent', 1, 1, $maxConcurrentLimit);
        $maxUnavailable = $intVal('maxUnavailable', 1, 1, $maxTargets);
        $failureThresholdCount = $intVal('failureThresholdCount', 0, 0, (int) ($limits['maxFailureThresholdCount'] ?? 50));
        $failureThresholdPercent = $intVal('failureThresholdPercent', 0, 0, 100);
        $healthCheckGraceSeconds = $intVal('healthCheckGraceSeconds', (int) ($limits['defaultHealthCheckGraceSeconds'] ?? 30), 0, 3600);
        $maxDowntimeSeconds = $intVal('maxDowntimeSeconds', 0, 0, 86400);
        $drainPolicy = trim((string) ($input['drainPolicy'] ?? 'migrate_live'));
        if (!in_array($drainPolicy, $this->configIds('drainPolicies', ['migrate_live', 'migrate_cold', 'stop', 'leave']), true)) $errors['drainPolicy'] = 'Select a valid drain policy.';
        $drainMode = trim((string) ($input['drainMode'] ?? ($drainPolicy === 'migrate_cold' ? 'cold' : 'live')));
        if (!in_array($drainMode, $this->configIds('migrationModes', ['live', 'cold']), true)) $errors['drainMode'] = 'Select a valid migration mode.';
        $window = $this->normalizeWindow($input['maintenanceWindow'] ?? [], $errors);
        $requiredImageFormat = trim((string) ($input['requiredImageFormat'] ?? ''));
        if ($requiredImageFormat !== '' && !in_array($requiredImageFormat, $this->configIds('hostImageFormats', ['iso', 'qcow2', 'raw', 'pxe']), true)) {
            $errors['requiredImageFormat'] = 'Select a valid image format.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $windowError = $this->windowBlocks($window);
        if ($windowError !== '') {
            throw HttpException::conflict($windowError === 'maintenance_window_blocked' ? 'The requested maintenance window is a blackout period.' : 'The rollout is outside its maintenance window.', $windowError, ['maintenanceWindow' => $window]);
        }
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_PLANS);

        // Resolve and validate targets.
        $hosts = [];
        foreach ($this->repo->hosts() as $host) {
            if ($scope === 'site' && $host->siteId !== $siteId) continue;
            if ($scope === 'cluster' && $host->clusterId !== $clusterId) continue;
            if ($hostIdFilter !== [] && !in_array($host->id, $hostIdFilter, true)) continue;
            if ($sourceType === 'host_config') {
                if ($source->siteId !== null && $source->siteId !== '' && $host->siteId !== $source->siteId) continue;
                if ($source->clusterId !== null && $source->clusterId !== '' && $host->clusterId !== $source->clusterId) continue;
                if ($source->hostId !== null && $source->hostId !== '' && $host->id !== $source->hostId) continue;
            }
            if ($host->state === 'retired') continue;
            $hosts[] = $host;
        }
        if ($hosts === []) throw HttpException::validation(['hostIds' => 'No eligible target hosts match this rollout scope.']);
        if (count($hosts) > $maxTargets) throw HttpException::validation(['hostIds' => 'A rollout supports at most ' . $maxTargets . ' target hosts.']);
        if (count($hosts) > 1 && $maxUnavailable >= count($hosts)) {
            throw HttpException::validation(['maxUnavailable' => 'At least one target host must remain available when upgrading multiple hosts.']);
        }
        if ($strategy === 'canary' && $canaryCount > count($hosts)) $canaryCount = count($hosts);
        if ($batchSize > count($hosts)) $batchSize = count($hosts);
        if ($canaryCount > $batchSize && $strategy === 'canary') $batchSize = $canaryCount;
        // Concurrency and availability limits cap each batch even if a larger
        // nominal batch size was requested; preflight metadata records the cap.
        $effectiveBatch = max(1, min($batchSize, $maxConcurrent, $maxUnavailable, count($hosts)));
        $effectiveCanary = max(1, min($canaryCount, $maxConcurrent, $maxUnavailable, count($hosts)));

        // Compatibility/health/capacity preflight before side effects.
        $preflight = [];
        $failures = [];
        $capabilities = $this->skywriter->providerClient($ctx)->capabilities();
        $providerVersion = (string) ($capabilities['providerApiVersion'] ?? '');
        $minProvider = trim((string) ($input['minProviderApiVersion'] ?? ''));
        if ($minProvider !== '') {
            if ($providerVersion === '' || strcmp($providerVersion, $minProvider) < 0) {
                $failures[] = 'provider_api_version';
                $preflight[] = ['check' => 'provider_api_version', 'status' => 'failed', 'message' => 'Provider API version ' . ($providerVersion ?: 'unknown') . ' is older than required ' . $minProvider . '.'];
            } else {
                $preflight[] = ['check' => 'provider_api_version', 'status' => 'ok', 'message' => 'Provider API ' . $providerVersion . ' satisfies ' . $minProvider . '.'];
            }
        }
        if ($targetImage !== null) {
            if (!$targetImage->active) {
                $failures[] = 'image_inactive';
                $preflight[] = ['check' => 'image', 'status' => 'failed', 'message' => 'Target host image is inactive.'];
            } elseif ($requiredImageFormat !== '' && $targetImage->format !== $requiredImageFormat) {
                $failures[] = 'image_format';
                $preflight[] = ['check' => 'image_format', 'status' => 'failed', 'message' => 'Target image format ' . $targetImage->format . ' does not match required ' . $requiredImageFormat . '.'];
            } else {
                $preflight[] = ['check' => 'image', 'status' => 'ok', 'message' => 'Target image ' . $targetImage->name . ' (' . $targetImage->format . ') is active.'];
            }
        }
        $minAgent = trim((string) ($input['minHostAgentVersion'] ?? ''));
        foreach ($hosts as $host) {
            if ($host->fenced || !in_array($host->state, ['available', 'assigned', 'ready', 'maintenance'], true)) {
                $failures[] = 'host_unavailable';
                $preflight[] = ['check' => 'host:' . $host->id, 'status' => 'failed', 'message' => $host->name . ' is not available for upgrade (state ' . $host->state . ').'];
                continue;
            }
            if ($host->maintenanceWindow !== []) {
                $hostWindowError = $this->windowBlocks($host->maintenanceWindow);
                if ($hostWindowError !== '') {
                    $failures[] = $hostWindowError;
                    $preflight[] = ['check' => 'host_window:' . $host->id, 'status' => 'failed', 'message' => $host->name . ' maintenance window blocks rollout.'];
                    continue;
                }
            }
            if ($minAgent !== '') {
                $agent = trim((string) ($host->observed['agentVersion'] ?? ''));
                $normalizedAgent = ltrim($agent, 'v');
                $normalizedMin = ltrim($minAgent, 'v');
                if ($agent === '' || version_compare($normalizedAgent, $normalizedMin, '<')) {
                    $failures[] = 'host_agent_version';
                    $preflight[] = ['check' => 'host_agent:' . $host->id, 'status' => 'failed', 'message' => $host->name . ' host agent version ' . ($agent ?: 'unknown') . ' is older than required ' . $minAgent . '.'];
                    continue;
                }
            }
            if (!empty($input['drain'])) {
                try {
                    $this->skywriter->buildHostDrainPlanSteps($ctx, $host->id, 'pf' . substr(hash('sha256', $host->id), 0, 8), $drainPolicy, 'upgrade', ['maintenanceWindow' => $window, 'drainTimeoutSeconds' => $input['drainTimeoutSeconds'] ?? null]);
                    $preflight[] = ['check' => 'drain_capacity:' . $host->id, 'status' => 'ok', 'message' => $host->name . ' has a feasible drain/migration plan.'];
                } catch (HttpException $e) {
                    $failures[] = $e->errorCode !== '' ? $e->errorCode : 'drain_preflight_failed';
                    $preflight[] = ['check' => 'drain_capacity:' . $host->id, 'status' => 'failed', 'message' => $host->name . ': ' . $e->getMessage()];
                }
            }
            // Compute ordering weights for least/most used.
            $hostUsage = count(array_filter($this->repo->vmsForTenant($ctx->tenant->id), static fn ($vm): bool => $vm->hostId === $host->id && !in_array($vm->state, ['deleted', 'deleting'], true)));
            $preflight[] = ['check' => 'host_ready:' . $host->id, 'status' => 'ok', 'message' => $host->name . ' preflight ok (VMs: ' . $hostUsage . ').'];
        }
        if ($failures !== []) {
            throw HttpException::conflict('Rollout preflight failed.', 'rollout_preflight_failed', ['failures' => array_values(array_unique($failures)), 'preflight' => $preflight]);
        }
        // Deterministic ordering.
        usort($hosts, function (SkywriterKvmHostDTO $a, SkywriterKvmHostDTO $b) use ($ordering, $ctx): int {
            if ($ordering === 'least_used' || $ordering === 'most_used') {
                $countA = count(array_filter($this->repo->vmsForTenant($ctx->tenant->id), static fn ($vm): bool => $vm->hostId === $a->id && !in_array($vm->state, ['deleted', 'deleting'], true)));
                $countB = count(array_filter($this->repo->vmsForTenant($ctx->tenant->id), static fn ($vm): bool => $vm->hostId === $b->id && !in_array($vm->state, ['deleted', 'deleting'], true)));
                if ($countA !== $countB) return $ordering === 'least_used' ? $countA <=> $countB : $countB <=> $countA;
            }
            return strnatcasecmp($a->name, $b->name);
        });
        // Build batches.
        $batches = [];
        $offset = 0;
        $index = 0;
        $total = count($hosts);
        while ($offset < $total) {
            $size = ($index === 0 && $strategy === 'canary') ? $effectiveCanary : $effectiveBatch;
            $slice = array_slice($hosts, $offset, $size);
            $batches[] = ['index' => $index, 'hostIds' => array_map(static fn (SkywriterKvmHostDTO $h): string => $h->id, $slice), 'status' => 'pending', 'planId' => ''];
            $offset += count($slice);
            $index++;
        }
        $maxBatches = max(1, (int) ($limits['maxBatches'] ?? 50));
        if (count($batches) > $maxBatches) throw HttpException::validation(['batchSize' => 'Rollout exceeds the maximum of ' . $maxBatches . ' batches.']);
        $hostRows = [];
        foreach ($hosts as $hostIndex => $host) {
            $batchIndex = 0;
            foreach ($batches as $batch) {
                if (in_array($host->id, $batch['hostIds'], true)) { $batchIndex = (int) $batch['index']; break; }
            }
            $hostRows[] = [
                'hostId' => $host->id, 'hostName' => $host->name, 'batch' => $batchIndex, 'status' => 'pending',
                'previousImageId' => (string) ($host->observed['imageId'] ?? ($sourceType === 'host_config' ? (string) ($source->imageId ?? '') : '')),
                'previousHostConfigId' => (string) ($host->observed['hostConfigId'] ?? ($sourceType === 'host_config' ? $source->id : '')),
                'operationId' => '', 'planId' => '', 'attempts' => 0, 'error' => '', 'updatedAt' => '',
            ];
        }
        $simulate = trim((string) ($input['simulate'] ?? ''));
        if ($simulate !== '' && !in_array($simulate, ['fail', 'health_fail', 'rollback_fail', 'fail_first'], true)) {
            throw HttpException::validation(['simulate' => 'Select a valid rollout simulation mode.']);
        }
        $preflight[] = ['check' => 'batch_limits', 'status' => 'ok', 'message' => 'Effective batch size ' . $effectiveBatch . '; effective canary ' . $effectiveCanary . '; max concurrent ' . $maxConcurrent . '; max unavailable ' . $maxUnavailable . '.'];
        $now = Dates::now();
        $rollout = new SkywriterRolloutDTO(
            id: Ids::new('swro'), tenantId: $ctx->tenant->id, name: $name, description: $description,
            sourceType: $sourceType, sourceId: $sourceId, targetImageId: $targetImageId, targetHostConfigId: $sourceType === 'host_config' ? $sourceId : '',
            strategy: $strategy, status: 'planned', scope: $scope, siteId: $siteId, clusterId: $clusterId,
            hostIds: array_map(static fn (SkywriterKvmHostDTO $h): string => $h->id, $hosts), ordering: $ordering,
            batchSize: $batchSize, canaryCount: $canaryCount, maxConcurrent: $maxConcurrent, maxUnavailable: $maxUnavailable,
            drain: ($input['drain'] ?? false) === true || ($input['drain'] ?? '') === '1',
            drainPolicy: $drainPolicy, drainMode: $drainMode, maxDowntimeSeconds: $maxDowntimeSeconds, maintenanceWindow: $window,
            failureThresholdCount: $failureThresholdCount, failureThresholdPercent: $failureThresholdPercent,
            healthCheckGraceSeconds: $healthCheckGraceSeconds,
            batchApproval: ($input['batchApproval'] ?? false) === true || ($input['batchApproval'] ?? '') === '1',
            requireApproval: ($input['requireApproval'] ?? false) === true || ($input['requireApproval'] ?? '') === '1',
            rollbackOnFailure: ($input['rollbackOnFailure'] ?? false) === true || ($input['rollbackOnFailure'] ?? '') === '1',
            minProviderApiVersion: $minProvider, minHostAgentVersion: $minAgent, requiredImageFormat: $requiredImageFormat,
            hosts: $hostRows, batches: $batches, preflight: $preflight, totalBatches: count($batches), simulate: $simulate,
            requestedBy: $ctx->actorId() ?? '', requestedByName: $ctx->actorName(),
            createdAt: $now, updatedAt: $now,
        );
        if ($preview) {
            $view = $rollout->toArray();
            $view['id'] = '';
            $view['preview'] = true;
            $view['status'] = 'planned';
            $view['strategyLabel'] = $this->labelFor('upgradeStrategies', $rollout->strategy);
            $view['statusLabel'] = $this->labelFor('rolloutStatuses', 'planned');
            $view['orderingLabel'] = $this->labelFor('rolloutOrderings', $rollout->ordering);
            $view['drainPolicyLabel'] = $this->labelFor('drainPolicies', $rollout->drainPolicy);
            $view['sourceName'] = $source->name;
            $view['targetImageName'] = $targetImage?->name ?? '';
            $view['targetHostConfigName'] = $sourceType === 'host_config' ? $source->name : '';
            $view['requiresApproval'] = $rollout->requireApproval;
            return $view;
        }
        if ($rollout->requireApproval) {
            $rollout->status = 'awaiting_approval';
            $rollout->pausedReason = 'rollout_approval';
            $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.approval_requested', $this->rolloutEventPayload($rollout), 'rollout-approval-requested-' . $rollout->id);
            $this->notify($rollout, 'awaiting_approval');
            $view = $this->rolloutView($ctx, $rollout);
            $view['requiresApproval'] = true;
            return $view;
        }
        $this->repo->saveRollout($rollout);
        $this->publish($ctx, 'rollout.created', $this->rolloutEventPayload($rollout), 'rollout-created-' . $rollout->id);
        $this->notify($rollout, $rollout->status);
        $rollout = $this->advanceRollout($ctx, $rollout);
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    public function createImageRollout(AuthContextDTO $ctx, string $imageId, array $input): array
    {
        return $this->createInternal($ctx, 'host_image', trim($imageId), $input);
    }

    /** @return array<string, mixed> */
    public function createConfigRollout(AuthContextDTO $ctx, string $configId, array $input): array
    {
        return $this->createInternal($ctx, 'host_config', trim($configId), $input);
    }

    /** @return array<string, mixed> */
    public function previewImageRollout(AuthContextDTO $ctx, string $imageId, array $input): array
    {
        return $this->createInternal($ctx, 'host_image', trim($imageId), $input, true);
    }

    /** @return array<string, mixed> */
    public function previewConfigRollout(AuthContextDTO $ctx, string $configId, array $input): array
    {
        return $this->createInternal($ctx, 'host_config', trim($configId), $input, true);
    }

    private function hostSimulation(SkywriterRolloutDTO $rollout, string $hostId): string
    {
        if ($rollout->simulate === '') return '';
        if ($rollout->simulate === 'rollback_fail') return '';
        if ($rollout->simulate === 'fail_first') return $rollout->hostIds !== [] && $rollout->hostIds[0] === $hostId ? 'fail' : '';
        return $rollout->simulate;
    }

    /** @return array<string, mixed> */
    private function advanceRollout(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout): SkywriterRolloutDTO
    {
        if (in_array($rollout->status, ['aborted', 'rolled_back', 'rolling_back', 'failed', 'succeeded', 'awaiting_approval'], true)) return $rollout;
        $plans = $this->planService();
        $maxIterations = max(1, $rollout->totalBatches + 2);
        for ($iteration = 0; $iteration < $maxIterations; $iteration++) {
            if ($rollout->currentBatch >= $rollout->totalBatches) {
                $rollout->status = $rollout->failedCount > 0 ? 'failed' : 'succeeded';
                $rollout->error = $rollout->failedCount > 0 ? ($rollout->failureReason !== '' ? $rollout->failureReason : 'Some hosts failed to upgrade.') : '';
                $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
                $this->repo->saveRollout($rollout);
                $this->publish($ctx, $rollout->status === 'succeeded' ? 'rollout.completed' : 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-' . $rollout->status . '-' . $rollout->id);
                $this->notify($rollout, $rollout->status);
                return $rollout;
            }
            $batchIndex = $rollout->currentBatch;
            $batch = null;
            foreach ($rollout->batches as $row) {
                if ((int) ($row['index'] ?? -1) === $batchIndex) { $batch = $row; break; }
            }
            if ($batch === null) {
                $rollout->currentBatch++; continue;
            }
            $existingPlan = $batch['planId'] !== '' ? $this->repo->findPlan($ctx->tenant->id, (string) $batch['planId']) : null;
            if ($existingPlan !== null && $existingPlan->status === 'awaiting_approval') {
                $rollout->status = 'awaiting_approval'; $rollout->pausedReason = 'plan_approval';
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->notify($rollout, 'awaiting_approval');
                return $rollout;
            }
            if ($existingPlan !== null && in_array($existingPlan->status, ['planned', 'leased', 'running', 'paused'], true)) {
                $rollout->status = $existingPlan->status === 'paused' ? 'paused' : 'running';
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                return $rollout;
            }
            if ($rollout->status !== 'running') {
                $rollout->status = 'running'; $rollout->startedAt = $rollout->startedAt ?: Dates::now(); $rollout->updatedAt = Dates::now();
                $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.started', $this->rolloutEventPayload($rollout), 'rollout-started-' . $rollout->id);
            }
            $steps = $this->batchStepsForContext($ctx, $rollout, $batch);
            $hostsInBatch = is_array($batch['hostIds'] ?? null) ? $batch['hostIds'] : [];
            foreach ($rollout->hosts as $idx => $row) {
                if (in_array($row['hostId'] ?? '', $hostsInBatch, true)) {
                    $rollout->hosts[$idx]['status'] = 'upgrading';
                    $rollout->hosts[$idx]['attempts'] = max(1, (int) ($row['attempts'] ?? 0) + 1);
                    $rollout->hosts[$idx]['updatedAt'] = Dates::now();
                }
            }
            $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.batch_started', $this->rolloutEventPayload($rollout) + ['batch' => $batchIndex, 'batchHostIds' => $hostsInBatch], 'rollout-batch-started-' . $rollout->id . '-' . $batchIndex);
            $firstSiteId = (string) ($rollout->siteId ?: ($this->findHostSite((string) ($rollout->hostIds[0] ?? ''))));
            if ($firstSiteId === '') {
                $rollout->status = 'failed'; $rollout->error = 'Rollout targets have no site reference.'; $rollout->failureReason = 'missing_site';
                $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                return $rollout;
            }
            $plan = $plans->createPlan($ctx, [
                'type' => 'rolling_upgrade',
                'resourceType' => 'site',
                'resourceId' => $firstSiteId,
                'siteId' => $firstSiteId,
                'desiredGeneration' => 1,
                'maintenanceWindow' => $rollout->maintenanceWindow,
                'rollbackOnFailure' => $rollout->rollbackOnFailure,
                'input' => ['rolloutId' => $rollout->id, 'batch' => $batchIndex, 'sourceType' => $rollout->sourceType, 'sourceId' => $rollout->sourceId],
                'steps' => $steps,
            ], true);
            $planId = (string) ($plan['id'] ?? '');
            $rollout->planId = $planId;
            foreach ($rollout->batches as $bi => $row) {
                if ((int) ($row['index'] ?? -1) === $batchIndex) { $rollout->batches[$bi]['planId'] = $planId; $rollout->batches[$bi]['status'] = (string) ($plan['status'] ?? 'running'); }
            }
            $planStatus = (string) ($plan['status'] ?? 'failed');
            if ($planStatus === 'awaiting_approval') {
                $rollout->status = 'awaiting_approval'; $rollout->pausedReason = 'plan_approval';
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.approval_requested', $this->rolloutEventPayload($rollout), 'rollout-approval-requested-' . $rollout->id . '-' . $batchIndex);
                $this->notify($rollout, 'awaiting_approval');
                return $rollout;
            }
            $stepResults = [];
            foreach ((is_array($plan['steps'] ?? null) ? $plan['steps'] : []) as $step) {
                $stepResults[(string) ($step['key'] ?? '')] = $step;
            }
            $batchFailedHosts = 0;
            foreach ($rollout->batches as $bi => $row) {
                if ((int) ($row['index'] ?? -1) === $batchIndex) $rollout->batches[$bi]['status'] = $planStatus;
            }
            if ($planStatus === 'succeeded') {
                foreach ($rollout->hosts as $hi => $row) {
                    $hostId = (string) ($row['hostId'] ?? '');
                    if (!in_array($hostId, $hostsInBatch, true)) continue;
                    $host = $this->repo->findHost($hostId);
                    $healthy = $host !== null && $host->state === 'ready' && $host->observedState === 'ready'
                        && strtolower((string) ($host->observed['health'] ?? 'healthy')) === 'healthy';
                    $upgradeKey = 'h' . (string) array_search($hostId, $rollout->hostIds, true) . '-upgrade';
                    $operationId = (string) ($stepResults[$upgradeKey]['operationId'] ?? '');
                    if ($healthy) {
                        $rollout->hosts[$hi]['status'] = 'healthy';
                        $rollout->hosts[$hi]['operationId'] = $operationId;
                        $rollout->hosts[$hi]['error'] = '';
                        $rollout->successCount++;
                    } else {
                        $batchFailedHosts++;
                        $rollout->failedCount++;
                        $rollout->hosts[$hi]['status'] = 'failed';
                        $rollout->hosts[$hi]['operationId'] = $operationId;
                        $rollout->hosts[$hi]['error'] = 'health_gate_failed';
                        if ($rollout->failureReason === '') $rollout->failureReason = 'health_gate_failed';
                    }
                    $rollout->hosts[$hi]['updatedAt'] = Dates::now();
                }
                if ($batchFailedHosts > 0) {
                    $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                    $rollout->currentBatch++;
                    if ($rollout->rollbackOnFailure) {
                        $this->publish($ctx, 'rollout.batch_failed', $this->rolloutEventPayload($rollout) + ['batch' => $batchIndex], 'rollout-batch-failed-' . $rollout->id . '-' . $batchIndex);
                        return $this->rollbackInternal($ctx, $rollout);
                    }
                    if ($this->thresholdExceeded($rollout)) {
                        $rollout->status = 'failed'; $rollout->error = $rollout->failureReason; $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
                        $this->repo->saveRollout($rollout);
                        $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-failed-' . $rollout->id);
                        $this->notify($rollout, 'failed');
                        return $rollout;
                    }
                    $rollout->status = 'paused'; $rollout->pausedReason = 'health_gate_failed'; $rollout->updatedAt = Dates::now();
                    $this->repo->saveRollout($rollout);
                    $this->publish($ctx, 'rollout.paused', $this->rolloutEventPayload($rollout) + ['reason' => 'health_gate_failed', 'batch' => $batchIndex], 'rollout-paused-' . $rollout->id . '-' . $batchIndex);
                    $this->notify($rollout, 'paused');
                    return $rollout;
                }
                $this->publish($ctx, 'rollout.batch_completed', $this->rolloutEventPayload($rollout) + ['batch' => $batchIndex], 'rollout-batch-completed-' . $rollout->id . '-' . $batchIndex);
            } else {
                $planError = trim((string) ($plan['error'] ?? 'Plan execution failed.'));
                $rollout->failureReason = $planError !== '' ? $planError : 'plan_failed';
                $rollout->error = $rollout->failureReason;
                foreach ($rollout->hosts as $hi => $row) {
                    $hostId = (string) ($row['hostId'] ?? '');
                    if (!in_array($hostId, $hostsInBatch, true)) continue;
                    $prefixKey = 'h' . (string) array_search($hostId, $rollout->hostIds, true) . '-upgrade';
                    $step = $stepResults[$prefixKey] ?? [];
                    $stepStatus = (string) ($step['status'] ?? 'skipped');
                    $operationId = (string) ($step['operationId'] ?? '');
                    $rollout->hosts[$hi]['operationId'] = $operationId;
                    if ($stepStatus === 'failed') {
                        $batchFailedHosts++;
                        $rollout->failedCount++;
                        $rollout->hosts[$hi]['status'] = 'failed';
                        $rollout->hosts[$hi]['error'] = (string) ($step['error'] ?? $planError);
                    } elseif (in_array($stepStatus, ['skipped', 'cancelled'], true)) {
                        $rollout->hosts[$hi]['status'] = 'skipped';
                        $rollout->hosts[$hi]['error'] = (string) ($step['error'] ?? 'Skipped after earlier step failure.');
                    }
                    $rollout->hosts[$hi]['updatedAt'] = Dates::now();
                }
                if ($batchFailedHosts === 0) $rollout->failedCount++;
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.batch_failed', $this->rolloutEventPayload($rollout) + ['batch' => $batchIndex, 'failedHosts' => $batchFailedHosts], 'rollout-batch-failed-' . $rollout->id . '-' . $batchIndex);
                if ($rollout->rollbackOnFailure && $rollout->successCount > 0) {
                    $rollout->currentBatch++;
                    return $this->rollbackInternal($ctx, $rollout);
                }
                if ($this->thresholdExceeded($rollout)) {
                    $rollout->currentBatch++;
                    $rollout->status = 'failed'; $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
                    $this->repo->saveRollout($rollout);
                    $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-failed-' . $rollout->id . '-' . $batchIndex);
                    $this->notify($rollout, 'failed');
                    return $rollout;
                }
            }
            $rollout->currentBatch++;
            $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $pauseNext = $rollout->currentBatch < $rollout->totalBatches && ($rollout->batchApproval || $rollout->strategy === 'manual_batches');
            if ($pauseNext) {
                $rollout->status = 'paused';
                $rollout->pausedReason = $rollout->batchApproval ? 'batch_approval' : 'manual_batches_next_batch';
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.paused', $this->rolloutEventPayload($rollout) + ['reason' => $rollout->pausedReason, 'nextBatch' => $rollout->currentBatch], 'rollout-paused-' . $rollout->id . '-' . $rollout->currentBatch);
                $this->notify($rollout, 'paused');
                return $rollout;
            }
        }
        $rollout->status = 'paused'; $rollout->pausedReason = 'iteration_limit';
        $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
        return $rollout;
    }

    /** @return array<int, array<string, mixed>> */
    private function batchStepsForContext(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout, array $batch): array
    {
        $steps = [];
        $batchHostIds = is_array($batch['hostIds'] ?? null) ? $batch['hostIds'] : [];
        foreach ($batchHostIds as $hostId) {
            $hostIndex = array_search($hostId, $rollout->hostIds, true);
            $prefix = 'h' . (string) ($hostIndex === false ? 0 : (int) $hostIndex);
            $host = $this->repo->findHost((string) $hostId);
            if ($host === null) continue;
            $depends = [];
            if ($rollout->drain) {
                $drain = $this->skywriter->buildHostDrainPlanSteps($ctx, $host->id, $prefix, $rollout->drainPolicy, 'upgrade', [
                    'maintenanceWindow' => $rollout->maintenanceWindow,
                ]);
                foreach ($drain['steps'] as $step) $steps[] = $step;
                $depends = $drain['dependencyKeys'];
            }
            $simulate = $this->hostSimulation($rollout, (string) $hostId);
            $steps[] = [
                'key' => $prefix . '-upgrade',
                'type' => 'upgrade_host',
                'operationType' => 'host.upgrade',
                'resourceType' => 'host',
                'resourceId' => $host->id,
                'siteId' => $host->siteId,
                'dependsOn' => $depends,
                'input' => array_filter([
                    'hostId' => $host->id,
                    'imageId' => $rollout->targetImageId,
                    'hostConfigId' => $rollout->targetHostConfigId,
                    'sourceType' => $rollout->sourceType,
                    'sourceId' => $rollout->sourceId,
                    'reason' => 'upgrade',
                    'rolloutId' => $rollout->id,
                    'batch' => (int) ($batch['index'] ?? 0),
                    'maintenanceWindow' => $rollout->maintenanceWindow,
                    'hostEpoch' => $host->hostEpoch,
                    'simulate' => $simulate,
                ], static fn ($v): bool => $v !== '' && $v !== null),
            ];
        }
        return $steps;
    }

    private function thresholdExceeded(SkywriterRolloutDTO $rollout): bool
    {
        if ($rollout->failedCount <= 0) return false;
        $targets = max(1, count($rollout->hostIds));
        $percent = ($rollout->failedCount / $targets) * 100;
        return $rollout->failedCount > $rollout->failureThresholdCount || $percent > $rollout->failureThresholdPercent;
    }

    private function findHostSite(string $hostId): string
    {
        return $this->repo->findHost($hostId)?->siteId ?? '';
    }

    /** @return array<string, mixed> */
    public function pauseRollout(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'pause', $rollout);
        if ($rollout->status === 'paused') return $this->rolloutView($ctx, $rollout) + ['idempotentReplay' => true];
        if (!in_array($rollout->status, ['planned', 'running'], true)) throw HttpException::conflict('Only planned or running rollouts can be paused.', 'invalid_rollout_status', ['status' => $rollout->status]);
        if ($rollout->planId !== '') {
            $plan = $this->repo->findPlan($ctx->tenant->id, $rollout->planId);
            if ($plan !== null && in_array($plan->status, ['planned', 'leased', 'running'], true)) {
                try { $this->planService()->pausePlan($ctx, $plan->id); } catch (HttpException $e) { if ($e->errorCode !== 'invalid_plan_status') throw $e; }
            }
        }
        $rollout->status = 'paused';
        $rollout->pausedReason = trim((string) ($input['reason'] ?? 'paused_by_operator')) ?: 'paused_by_operator';
        $rollout->updatedAt = Dates::now();
        $this->repo->saveRollout($rollout);
        $this->publish($ctx, 'rollout.paused', $this->rolloutEventPayload($rollout) + ['reason' => $rollout->pausedReason], 'rollout-paused-' . $rollout->id . '-' . $rollout->updatedAt);
        $this->notify($rollout, 'paused');
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    public function resumeRollout(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'resume', $rollout);
        if ($rollout->status !== 'paused') throw HttpException::conflict('Only paused Skywriter rollouts can be resumed.', 'invalid_rollout_status', ['status' => $rollout->status]);
        if ($rollout->pausedReason === 'batch_approval') {
            throw HttpException::conflict('The next rollout batch is awaiting approval.', 'approval_required', ['rolloutId' => $rollout->id, 'batch' => $rollout->currentBatch]);
        }
        if ($rollout->planId !== '') {
            $plan = $this->repo->findPlan($ctx->tenant->id, $rollout->planId);
            if ($plan !== null && $plan->status === 'awaiting_approval') {
                throw HttpException::conflict('The rollout plan approval is still pending.', 'approval_required', ['planId' => $plan->id, 'approvalId' => $plan->approvalId]);
            }
            if ($plan !== null && $plan->status === 'paused') {
                $this->planService()->resumePlan($ctx, $plan->id);
                $freshPlan = $this->repo->findPlan($ctx->tenant->id, $plan->id);
                if ($freshPlan !== null && $freshPlan->status === 'running') {
                    $rollout->status = 'running'; $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                    return $this->rolloutView($ctx, $rollout);
                }
            }
        }
        $rollout->status = 'running';
        $rollout->pausedReason = '';
        $rollout->updatedAt = Dates::now();
        $this->repo->saveRollout($rollout);
        $this->publish($ctx, 'rollout.resumed', $this->rolloutEventPayload($rollout), 'rollout-resumed-' . $rollout->id . '-' . $rollout->updatedAt);
        $rollout = $this->advanceRollout($ctx, $rollout);
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    public function approveRollout(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'approve', $rollout);
        if ($rollout->status === 'paused' && $rollout->pausedReason === 'batch_approval') {
            $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
            if (!in_array($action, ['approve', 'reject'], true)) throw HttpException::validation(['action' => 'Select approve or reject.']);
            if ($action === 'reject') {
                $rollout->status = 'failed'; $rollout->error = 'Batch approval rejected.'; $rollout->failureReason = 'approval_rejected';
                $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-rejected-' . $rollout->id . '-b' . $rollout->currentBatch);
                $this->notify($rollout, 'failed');
                return $this->rolloutView($ctx, $rollout);
            }
            $rollout->status = 'running'; $rollout->pausedReason = ''; $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.approved', $this->rolloutEventPayload($rollout), 'rollout-approved-' . $rollout->id . '-b' . $rollout->currentBatch);
            $rollout = $this->advanceRollout($ctx, $rollout);
            return $this->rolloutView($ctx, $rollout);
        }
        if ($rollout->status !== 'awaiting_approval') throw HttpException::conflict('This rollout is not awaiting approval.', 'invalid_rollout_status', ['status' => $rollout->status]);
        if ($rollout->pausedReason === 'rollback_plan_approval') {
            $planId = $rollout->planId;
            if ($planId === '') throw HttpException::conflict('This rollout has no rollback approval plan.', 'approval_not_found');
            $decided = $this->planService()->decidePlanApproval($ctx, $planId, $input);
            $approval = is_array($decided['approval'] ?? null) ? $decided['approval'] : [];
            $approvalStatus = (string) ($approval['status'] ?? 'pending');
            if ($approvalStatus === 'approved') {
                $rollout->pausedReason = ''; $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $freshPlan = $this->repo->findPlan($ctx->tenant->id, $planId);
                if ($freshPlan !== null && in_array($freshPlan->status, ['succeeded', 'failed', 'cancelled'], true)) {
                    $rollout = $this->applyRollbackPlanOutcome($ctx, $rollout, $this->planService()->showPlan($ctx, $planId));
                } else {
                    $rollout->status = 'rolling_back'; $this->repo->saveRollout($rollout);
                }
            } elseif ($approvalStatus === 'rejected') {
                $rollout->status = 'failed'; $rollout->error = 'Rollback approval rejected.'; $rollout->failureReason = 'approval_rejected';
                $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.rollback_failed', $this->rolloutEventPayload($rollout), 'rollout-rollback-failed-' . $rollout->id);
            }
            return $this->rolloutView($ctx, $rollout);
        }
        if ($rollout->requireApproval && $rollout->planId === '') {
            $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
            if ($action === 'approve') {
                $rollout->requireApproval = false;
                $rollout->status = 'planned';
                $rollout->pausedReason = '';
                $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.approved', $this->rolloutEventPayload($rollout), 'rollout-approved-' . $rollout->id);
                $rollout = $this->advanceRollout($ctx, $rollout);
            } else {
                $rollout->status = 'failed'; $rollout->error = 'Rollout approval rejected.'; $rollout->failureReason = 'approval_rejected';
                $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
                $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-rejected-' . $rollout->id);
            }
            return $this->rolloutView($ctx, $rollout);
        }
        $planId = $rollout->planId;
        if ($planId === '') throw HttpException::conflict('This rollout has no approval plan.', 'approval_not_found');
        $decided = $this->planService()->decidePlanApproval($ctx, $planId, $input);
        $plan = is_array($decided['plan'] ?? null) ? $decided['plan'] : [];
        $approval = is_array($decided['approval'] ?? null) ? $decided['approval'] : [];
        $approvalStatus = (string) ($approval['status'] ?? 'pending');
        if ($approvalStatus === 'approved') {
            $rollout->status = 'planned'; $rollout->pausedReason = '';
            $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.approved', $this->rolloutEventPayload($rollout), 'rollout-approved-' . $rollout->id . '-' . $rollout->currentBatch);
            $freshPlan = $this->repo->findPlan($ctx->tenant->id, $planId);
            if ($freshPlan !== null && in_array($freshPlan->status, ['succeeded', 'failed', 'cancelled'], true)) {
                $rollout = $this->reconcilePlanResult($ctx, $rollout, $planId);
            } else {
                $rollout->status = 'running';
                $this->repo->saveRollout($rollout);
            }
        } elseif ($approvalStatus === 'rejected') {
            $rollout->status = 'failed'; $rollout->error = 'Approval rejected.'; $rollout->failureReason = 'approval_rejected';
            $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-rejected-' . $rollout->id . '-' . $rollout->currentBatch);
            $this->notify($rollout, 'failed');
        }
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    private function reconcilePlanResult(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout, string $planId): SkywriterRolloutDTO
    {
        $plan = $this->repo->findPlan($ctx->tenant->id, $planId);
        if ($plan === null) return $rollout;
        $planView = $this->planService()->showPlan($ctx, $planId);
        return $this->applyPlanOutcome($ctx, $rollout, $planView);
    }

    /** @return array<string, mixed> */
    private function applyPlanOutcome(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout, array $plan): SkywriterRolloutDTO
    {
        // Approval execution advances the plan inline; apply the same batch
        // outcome handling used by advanceRollout by temporarily rewinding.
        $batchIndex = $rollout->currentBatch;
        $status = (string) ($plan['status'] ?? 'failed');
        if ($status === 'succeeded' || $status === 'failed' || $status === 'cancelled') {
            $rollout->currentBatch = max(0, $batchIndex);
            // Reuse advanceRollout result reconciliation by marking plan status terminal via
            // an explicit small outcome application.
            $batchHostIds = [];
            foreach ($rollout->batches as $row) {
                if ((int) ($row['index'] ?? -1) === $batchIndex) { $batchHostIds = is_array($row['hostIds'] ?? null) ? $row['hostIds'] : []; break; }
            }
            $steps = [];
            foreach ((is_array($plan['steps'] ?? null) ? $plan['steps'] : []) as $step) $steps[(string) ($step['key'] ?? '')] = $step;
            if ($status === 'succeeded') {
                foreach ($rollout->hosts as $hi => $row) {
                    $hostId = (string) ($row['hostId'] ?? '');
                    if (!in_array($hostId, $batchHostIds, true)) continue;
                    $host = $this->repo->findHost($hostId);
                    if ($host !== null && $host->state === 'ready' && $host->observedState === 'ready' && strtolower((string) ($host->observed['health'] ?? 'healthy')) === 'healthy') {
                        $rollout->hosts[$hi]['status'] = 'healthy'; $rollout->successCount++;
                    } else {
                        $rollout->hosts[$hi]['status'] = 'failed'; $rollout->failedCount++;
                        $rollout->hosts[$hi]['error'] = 'health_gate_failed';
                    }
                }
                $rollout->currentBatch++;
                $rollout->status = 'running';
                $this->repo->saveRollout($rollout);
                return $this->advanceRollout($ctx, $rollout);
            }
            foreach ($rollout->hosts as $hi => $row) {
                $hostId = (string) ($row['hostId'] ?? '');
                if (!in_array($hostId, $batchHostIds, true)) continue;
                $key = 'h' . (string) array_search($hostId, $rollout->hostIds, true) . '-upgrade';
                $step = $steps[$key] ?? [];
                $rollout->hosts[$hi]['status'] = ($step['status'] ?? '') === 'failed' ? 'failed' : 'skipped';
                $rollout->hosts[$hi]['error'] = (string) ($step['error'] ?? ($plan['error'] ?? 'plan_failed'));
            }
            $rollout->failedCount++;
            $rollout->status = 'failed'; $rollout->error = (string) ($plan['error'] ?? 'plan_failed'); $rollout->failureReason = $rollout->error;
            $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
            $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.failed', $this->rolloutEventPayload($rollout), 'rollout-failed-' . $rollout->id);
            $this->notify($rollout, 'failed');
        }
        return $rollout;
    }

    /** @return array<string, mixed> */
    public function abortRollout(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'abort', $rollout);
        if ($rollout->status === 'aborted') return $this->rolloutView($ctx, $rollout) + ['idempotentReplay' => true];
        if (in_array($rollout->status, ['succeeded', 'failed', 'rolled_back'], true)) {
            throw HttpException::conflict('Completed Skywriter rollouts cannot be aborted.', 'invalid_rollout_status', ['status' => $rollout->status]);
        }
        if ($rollout->planId !== '') {
            $plan = $this->repo->findPlan($ctx->tenant->id, $rollout->planId);
            if ($plan !== null && in_array($plan->status, ['planned', 'awaiting_approval', 'leased', 'running', 'paused'], true)) {
                if ($plan->status === 'paused') $this->planService()->resumePlan($ctx, $plan->id);
                try { $this->planService()->cancelPlan($ctx, $plan->id); } catch (HttpException $e) { if (!in_array($e->errorCode, ['invalid_plan_status'], true)) throw $e; }
            }
        }
        foreach ($rollout->hosts as $hi => $row) {
            if (in_array($row['status'] ?? '', ['pending', 'upgrading', 'draining'], true)) {
                $rollout->hosts[$hi]['status'] = 'aborted';
                $rollout->hosts[$hi]['error'] = 'Rollout aborted by operator.';
                $rollout->hosts[$hi]['updatedAt'] = Dates::now();
            }
        }
        foreach ($rollout->batches as $bi => $row) {
            if (in_array($row['status'] ?? 'pending', ['pending', 'running', 'planned', 'awaiting_approval'], true)) {
                $rollout->batches[$bi]['status'] = 'aborted';
            }
        }
        $rollout->status = 'aborted'; $rollout->error = trim((string) ($input['reason'] ?? 'Rollout aborted by operator.')) ?: 'Rollout aborted by operator.';
        $rollout->failureReason = 'aborted';
        $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
        $this->repo->saveRollout($rollout);
        $this->publish($ctx, 'rollout.aborted', $this->rolloutEventPayload($rollout), 'rollout-aborted-' . $rollout->id . '-' . $rollout->completedAt);
        $this->notify($rollout, 'aborted');
        return $this->rolloutView($ctx, $rollout);
    }

    /** @return array<string, mixed> */
    public function rollbackRollout(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'rollback', $rollout);
        if ($rollout->status === 'rolled_back') return $this->rolloutView($ctx, $rollout) + ['idempotentReplay' => true];
        if (in_array($rollout->status, ['rolling_back', 'aborted', 'planned'], true)) {
            throw HttpException::conflict('This Skywriter rollout cannot be rolled back in its current state.', 'invalid_rollout_status', ['status' => $rollout->status]);
        }
        return $this->rolloutView($ctx, $this->rollbackInternal($ctx, $rollout, $input));
    }

    /** @return SkywriterRolloutDTO */
    private function rollbackInternal(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout, array $input = []): SkywriterRolloutDTO
    {
        $rollbackable = [];
        foreach ($rollout->hosts as $row) {
            if (in_array($row['status'] ?? '', ['healthy', 'failed', 'upgraded'], true)) $rollbackable[] = $row;
        }
        if ($rollbackable === []) {
            $rollout->status = 'failed'; $rollout->error = 'No upgraded hosts are available for rollback.'; $rollout->failureReason = 'rollback_not_supported';
            $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.rollback_failed', $this->rolloutEventPayload($rollout), 'rollout-rollback-failed-' . $rollout->id);
            return $rollout;
        }
        $rollout->status = 'rolling_back'; $rollout->updatedAt = Dates::now();
        $this->repo->saveRollout($rollout);
        $steps = [];
        $rollbackSimulate = $rollout->simulate === 'rollback_fail' ? 'rollback_fail' : '';
        foreach (array_reverse($rollbackable) as $row) {
            $hostId = (string) ($row['hostId'] ?? '');
            $hostIndex = array_search($hostId, $rollout->hostIds, true);
            $prefix = 'rb-h' . (string) ($hostIndex === false ? 0 : (int) $hostIndex);
            $host = $this->repo->findHost($hostId);
            if ($host === null) continue;
            $steps[] = [
                'key' => $prefix,
                'type' => 'rollback_host',
                'operationType' => 'host.rollback',
                'resourceType' => 'host',
                'resourceId' => $host->id,
                'siteId' => $host->siteId,
                'input' => array_filter([
                    'hostId' => $host->id,
                    'imageId' => (string) ($row['previousImageId'] ?? ''),
                    'hostConfigId' => (string) ($row['previousHostConfigId'] ?? ''),
                    'previousImageId' => (string) ($row['previousImageId'] ?? ''),
                    'previousHostConfigId' => (string) ($row['previousHostConfigId'] ?? ''),
                    'targetImageId' => $rollout->targetImageId,
                    'targetHostConfigId' => $rollout->targetHostConfigId,
                    'reason' => trim((string) ($input['reason'] ?? '')) ?: 'rollback',
                    'rolloutId' => $rollout->id,
                    'hostEpoch' => $host->hostEpoch,
                    'simulate' => $rollbackSimulate,
                ], static fn ($v): bool => $v !== '' && $v !== null),
            ];
        }
        if ($steps === []) {
            $rollout->status = 'failed'; $rollout->error = 'Rollback steps could not be built.'; $rollout->failureReason = 'rollback_not_supported';
            $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            return $rollout;
        }
        $firstSiteId = (string) ($rollout->siteId ?: ($this->findHostSite((string) ($rollout->hostIds[0] ?? ''))));
        $plan = $this->planService()->createPlan($ctx, [
            'type' => 'rolling_upgrade', 'resourceType' => 'site', 'resourceId' => $firstSiteId, 'siteId' => $firstSiteId,
            'desiredGeneration' => 1, 'input' => ['rolloutId' => $rollout->id, 'purpose' => 'rollback'],
            'rollbackOnFailure' => false, 'steps' => $steps,
        ], true);
        $planId = (string) ($plan['id'] ?? '');
        $rollout->planId = $planId;
        $planStatus = (string) ($plan['status'] ?? 'failed');
        if ($planStatus === 'awaiting_approval') {
            $rollout->status = 'awaiting_approval'; $rollout->pausedReason = 'rollback_plan_approval';
            $rollout->updatedAt = Dates::now(); $this->repo->saveRollout($rollout);
            $this->publish($ctx, 'rollout.approval_requested', $this->rolloutEventPayload($rollout), 'rollout-approval-requested-' . $rollout->id . '-rollback');
            return $rollout;
        }
        return $this->applyRollbackPlanOutcome($ctx, $rollout, $plan);
    }

    /** @param array<string, mixed> $plan @return SkywriterRolloutDTO */
    private function applyRollbackPlanOutcome(AuthContextDTO $ctx, SkywriterRolloutDTO $rollout, array $plan): SkywriterRolloutDTO
    {
        $planStatus = (string) ($plan['status'] ?? 'failed');
        $rollbackable = [];
        foreach ($rollout->hosts as $row) {
            if (in_array($row['status'] ?? '', ['healthy', 'failed', 'upgraded'], true)) $rollbackable[] = $row;
        }
        $stepResults = [];
        foreach ((is_array($plan['steps'] ?? null) ? $plan['steps'] : []) as $step) $stepResults[(string) ($step['key'] ?? '')] = $step;
        $rollout->rolledBackCount = 0;
        foreach ($rollout->hosts as $hi => $row) {
            $hostId = (string) ($row['hostId'] ?? '');
            if (!in_array($row['status'] ?? '', ['healthy', 'failed', 'upgraded'], true)) continue;
            $hostIndex = array_search($hostId, $rollout->hostIds, true);
            $key = 'rb-h' . (string) ($hostIndex === false ? 0 : (int) $hostIndex);
            $step = $stepResults[$key] ?? [];
            $stepStatus = (string) ($step['status'] ?? ($planStatus === 'succeeded' ? 'succeeded' : 'failed'));
            if ($planStatus === 'succeeded' && $stepStatus === 'succeeded') {
                $rollout->hosts[$hi]['status'] = 'rolled_back';
                $rollout->hosts[$hi]['error'] = '';
                $rollout->rolledBackCount++;
            } else {
                $rollout->hosts[$hi]['status'] = 'rollback_failed';
                $rollout->hosts[$hi]['error'] = (string) ($step['error'] ?? ($plan['error'] ?? 'Rollback failed.'));
            }
            $rollout->hosts[$hi]['updatedAt'] = Dates::now();
        }
        $allRolledBack = $rollbackable !== [] && $rollout->rolledBackCount === count($rollbackable);
        $rollout->status = $allRolledBack ? 'rolled_back' : 'failed';
        $rollout->error = $allRolledBack ? '' : 'One or more hosts failed to roll back.';
        $rollout->failureReason = $allRolledBack ? 'rolled_back' : 'rollback_failed';
        $rollout->completedAt = Dates::now(); $rollout->updatedAt = Dates::now();
        $this->repo->saveRollout($rollout);
        $this->publish($ctx, $allRolledBack ? 'rollout.rolled_back' : 'rollout.rollback_failed', $this->rolloutEventPayload($rollout), 'rollout-' . ($allRolledBack ? 'rolled-back' : 'rollback-failed') . '-' . $rollout->id);
        $this->notify($rollout, $rollout->status);
        return $rollout;
    }

    private function findRolloutOrFail(AuthContextDTO $ctx, string $id): SkywriterRolloutDTO
    {
        $rollout = $this->repo->findRollout($ctx->tenant->id, trim($id));
        if ($rollout === null) throw HttpException::notFound('Skywriter rollout not found.', 'skywriter_rollout_not_found');
        return $rollout;
    }

    /** @return array<string, mixed> */
    public function deleteRollout(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->skywriter->assertControlPlaneAvailable($ctx);
        $rollout = $this->findRolloutOrFail($ctx, $id);
        $this->assertCan($ctx, 'delete', $rollout);
        if (in_array($rollout->status, ['running', 'paused', 'awaiting_approval', 'rolling_back'], true)) {
            throw HttpException::conflict('Abort or complete the rollout before deleting it.', 'invalid_rollout_status', ['status' => $rollout->status]);
        }
        $this->repo->deleteRollout($ctx->tenant->id, $rollout->id);
        $this->publish($ctx, 'rollout.deleted', $this->rolloutEventPayload($rollout), 'rollout-deleted-' . $rollout->id . '-' . Dates::now());
        return ['id' => $rollout->id, 'deleted' => true];
    }
}
