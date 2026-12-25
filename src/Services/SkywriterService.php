<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterSiteDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Skywriter service facade: validation, authorization, desired-generation
 * writes, operation lifecycle, provider hand-off and observed projections.
 * External services own reconciliation; core stores intent, operations,
 * bounded observations and audit/event projections.
 */
final class SkywriterService
{
    public const SETTINGS_ID = 'skywriter_settings';

    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterProviderInterface $localProvider,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AppSettingsService $appSettings,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly DomainAuditService $audit,
        private readonly bool $readOnly = false,
        private readonly ?\Closure $httpProviderFactory = null,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function operationTypeIds(): array
    {
        $out = [];
        foreach (($this->config()['operationTypes'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') {
                $out[] = $row['id'];
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    private function operationTypeResourceTypes(): array
    {
        $out = [];
        foreach (($this->config()['operationTypes'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') {
                $out[$row['id']] = is_string($row['resourceType'] ?? null) && $row['resourceType'] !== '' ? $row['resourceType'] : 'site';
            }
        }
        return $out;
    }

    /** @return string[] */
    private function resourceTypeIds(): array
    {
        $out = [];
        foreach (($this->config()['resourceTypes'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') {
                $out[] = $row['id'];
            }
        }
        return $out === [] ? ['site'] : $out;
    }

    private function labelFor(string $listKey, string $id): string
    {
        foreach (($this->config()[$listKey] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row['label'] ?? $id);
            }
        }
        return $id;
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter records cannot be changed.', 'read_only');
        }
    }

    private function assertCanReadWorkspace(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter', 'read', SkywriterPolicies::workspaceObject($ctx->tenant->id))) {
            throw HttpException::forbidden('You do not have permission to view Skywriter.');
        }
    }

    private function assertCanReadSites(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_site', 'read', SkywriterPolicies::siteObject(['id' => 'sites']))) {
            throw HttpException::forbidden('You do not have permission to view Skywriter sites.');
        }
    }

    private function assertCanManageSites(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform']))) {
            throw HttpException::forbidden('Platform authority is required to manage Skywriter sites.');
        }
    }

    public function metadataOptions(AuthContextDTO $ctx): array
    {
        $options = [
            'providerModes' => $this->config()['providerModes'] ?? [],
            'siteStatuses' => $this->config()['siteStatuses'] ?? [],
            'operationTypes' => $this->config()['operationTypes'] ?? [],
            'operationStatuses' => $this->config()['operationStatuses'] ?? [],
            'resourceTypes' => $this->config()['resourceTypes'] ?? [],
            'observationStates' => $this->config()['observationStates'] ?? [],
            'hostStates' => $this->config()['hostStates'] ?? [],
            'vmStates' => $this->config()['vmStates'] ?? [],
            'metrics' => $this->config()['metrics'] ?? [],
            'billingModes' => $this->config()['billingModes'] ?? [],
            'sites' => [],
            'permissions' => [
                'accessMap' => $this->authorization->accessMap($ctx, 'skywriter', SkywriterPolicies::workspaceObject($ctx->tenant->id)),
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
            ],
        ];
        if ($this->authorization->can($ctx, 'skywriter_site', 'read', SkywriterPolicies::siteObject(['id' => 'sites']))) {
            foreach ($this->repo->sites() as $site) {
                $options['sites'][] = [
                    'id' => $site->id,
                    'name' => $site->name,
                    'label' => $site->name . ($site->location !== '' ? ' - ' . $site->location : ''),
                    'status' => $site->status,
                ];
            }
        }
        return $options;
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadWorkspace($ctx);
        $tenantId = $ctx->tenant->id;
        $sites = $this->repo->sites();
        $operations = $this->repo->operationsForTenant($tenantId);
        $observations = $this->repo->observationsForTenant($tenantId);
        $settings = $this->appSettings->read($tenantId, self::SETTINGS_ID);
        $provider = $this->providerFor($ctx);
        $health = $this->safeProviderCall(static fn (): array => $provider->health(), ['status' => 'error', 'message' => 'Provider health could not be read.']);
        $capabilities = $this->safeProviderCall(static fn (): array => $provider->capabilities(), ['provider' => (string) ($settings['providerMode'] ?? 'local'), 'available' => false]);
        $siteViews = [];
        foreach (array_slice($sites, 0, 10) as $site) {
            $siteViews[] = $this->siteView($ctx, $site);
        }
        $operationViews = [];
        foreach (array_slice($operations, 0, 10) as $operation) {
            $operationViews[] = $this->operationView($ctx, $operation);
        }
        return [
            'counts' => [
                'sites' => count($sites),
                'readySites' => count(array_filter($sites, static fn (SkywriterSiteDTO $site): bool => $site->status === 'ready')),
                'operations' => count($operations),
                'activeOperations' => count(array_filter($operations, static fn (SkywriterOperationDTO $op): bool => in_array($op->status, ['queued', 'running'], true))),
                'failedOperations' => count(array_filter($operations, static fn (SkywriterOperationDTO $op): bool => $op->status === 'failed')),
                'observations' => count($observations),
            ],
            'provider' => [
                'mode' => (string) ($settings['providerMode'] ?? 'local'),
                'billingMode' => (string) ($settings['billingMode'] ?? 'disabled'),
                'health' => $health,
                'capabilities' => $capabilities,
            ],
            'sites' => $siteViews,
            'recentOperations' => $operationViews,
            'recentObservations' => array_map(fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row), array_slice($observations, 0, 10)),
            'access' => $this->authorization->accessMap($ctx, 'skywriter', SkywriterPolicies::workspaceObject($tenantId)),
            'permissions' => [
                'canView' => true,
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
                'canOperate' => $this->authorization->can($ctx, 'skywriter_operation', 'create', ['id' => 'new', 'tenantId' => $tenantId]),
                'canManageSettings' => $this->authorization->can($ctx, 'skywriter_settings', 'manage', SkywriterPolicies::settingsObject($tenantId)),
                'canViewAudit' => $this->authorization->can($ctx, 'skywriter_audit_log', 'read', SkywriterPolicies::settingsObject($tenantId)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function listSites(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadSites($ctx);
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->sites() as $site) {
            if ($status !== '' && $site->status !== $status) {
                continue;
            }
            if ($search !== '' && !str_contains(strtolower($site->name . ' ' . $site->location . ' ' . $site->description), $search)) {
                continue;
            }
            $items[] = $this->siteView($ctx, $site);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['search' => $search, 'status' => $status],
            'permissions' => [
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showSite(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadSites($ctx);
        $site = $this->findSiteOrFail($id);
        $tenantId = $ctx->tenant->id;
        $view = $this->siteView($ctx, $site);
        $view['operations'] = array_map(
            fn (SkywriterOperationDTO $op): array => $this->operationView($ctx, $op),
            array_values(array_filter($this->repo->operationsForTenant($tenantId), static fn (SkywriterOperationDTO $op): bool => $op->siteId === $site->id))
        );
        $view['observations'] = array_map(
            fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row),
            $this->repo->observationsForTenant($tenantId, ['siteId' => $site->id])
        );
        $view['latestObservation'] = $this->repo->findLatestObservationForResource($tenantId, 'site', $site->id);
        $view['latestObservation'] = $view['latestObservation'] !== null ? $this->observationView($ctx, $view['latestObservation']) : null;
        return $view;
    }

    /** @return array<string, mixed> */
    public function createSite(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSites($ctx);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $location = trim((string) ($input['location'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Display name must be between 2 and 120 characters.';
        }
        if (mb_strlen($location) > 160) {
            $errors['location'] = 'Location must be 160 characters or fewer.';
        }
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        foreach ($this->repo->sites() as $existing) {
            if ($name !== '' && strcasecmp($existing->name, $name) === 0) {
                $errors['name'] = 'A site with this display name already exists.';
                break;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $actorId = $ctx->actorId();
        $site = new SkywriterSiteDTO(
            id: Ids::new('sws'),
            name: $name,
            location: $location,
            description: $description,
            status: 'requested',
            providerStatus: 'pending',
            desiredGeneration: 1,
            observedGeneration: 0,
            createdBy: $actorId,
            updatedBy: $actorId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveSite($site);
        $this->publish($ctx, 'site.created', [
            'siteId' => $site->id,
            'siteName' => $site->name,
            'status' => $site->status,
            'desiredGeneration' => $site->desiredGeneration,
            'observedGeneration' => $site->observedGeneration,
            'location' => $site->location,
        ], 'site-created-' . $site->id);
        $this->syncDesired($ctx, $site);
        $operation = $this->recordOperation($ctx, [
            'type' => 'site.provision',
            'siteId' => $site->id,
            'resourceType' => 'site',
            'resourceId' => $site->id,
            'desiredGeneration' => $site->desiredGeneration,
            'idempotencyKey' => 'site-provision-' . $site->id . '-g' . $site->desiredGeneration,
            'input' => ['siteName' => $site->name, 'location' => $site->location],
        ], false);
        $fresh = $this->repo->findSite($site->id) ?? $site;
        return $this->siteView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateSite(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSites($ctx);
        $site = $this->findSiteOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $site->name = trim((string) $input['name']);
            if (mb_strlen($site->name) < 2 || mb_strlen($site->name) > 120) {
                $errors['name'] = 'Display name must be between 2 and 120 characters.';
            }
            if ($site->name !== '') {
                foreach ($this->repo->sites() as $existing) {
                    if ($existing->id !== $site->id && strcasecmp($existing->name, $site->name) === 0) {
                        $errors['name'] = 'A site with this display name already exists.';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('location', $input)) {
            $site->location = trim((string) $input['location']);
            if (mb_strlen($site->location) > 160) {
                $errors['location'] = 'Location must be 160 characters or fewer.';
            }
        }
        if (array_key_exists('description', $input)) {
            $site->description = trim((string) $input['description']);
            if (mb_strlen($site->description) > 1000) {
                $errors['description'] = 'Description must be 1000 characters or fewer.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $site->desiredGeneration++;
        $site->status = 'provisioning';
        $site->providerStatus = 'pending';
        $site->lastError = null;
        $site->updatedBy = $ctx->actorId();
        $site->updatedAt = Dates::now();
        $this->repo->saveSite($site);
        $this->publish($ctx, 'site.updated', [
            'siteId' => $site->id,
            'siteName' => $site->name,
            'status' => $site->status,
            'desiredGeneration' => $site->desiredGeneration,
            'observedGeneration' => $site->observedGeneration,
            'location' => $site->location,
        ], 'site-updated-' . $site->id . '-g' . $site->desiredGeneration);
        $this->syncDesired($ctx, $site);
        $operation = $this->recordOperation($ctx, [
            'type' => 'site.update',
            'siteId' => $site->id,
            'resourceType' => 'site',
            'resourceId' => $site->id,
            'desiredGeneration' => $site->desiredGeneration,
            'idempotencyKey' => 'site-update-' . $site->id . '-g' . $site->desiredGeneration,
            'input' => ['siteName' => $site->name, 'location' => $site->location],
        ], false);
        $fresh = $this->repo->findSite($site->id) ?? $site;
        return $this->siteView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteSite(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSites($ctx);
        $site = $this->findSiteOrFail($id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'site.delete',
            'siteId' => $site->id,
            'resourceType' => 'site',
            'resourceId' => $site->id,
            'desiredGeneration' => $site->desiredGeneration,
            'idempotencyKey' => 'site-delete-' . $site->id,
            'input' => ['siteName' => $site->name],
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            $this->repo->deleteSite($site->id);
            $this->publish($ctx, 'site.deleted', [
                'siteId' => $site->id,
                'siteName' => $site->name,
                'status' => 'retired',
                'desiredGeneration' => $site->desiredGeneration,
                'observedGeneration' => $site->observedGeneration,
                'location' => $site->location,
            ], 'site-deleted-' . $site->id);
        }
        return ['id' => $site->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listOperations(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        if (!$this->authorization->can($ctx, 'skywriter_operation', 'read', ['id' => 'operations', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to view Skywriter operations.');
        }
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $type = trim((string) ($filters['type'] ?? ''));
        $items = [];
        foreach ($this->repo->operationsForTenant($ctx->tenant->id) as $operation) {
            if ($siteId !== '' && $operation->siteId !== $siteId) {
                continue;
            }
            if ($status !== '' && $operation->status !== $status) {
                continue;
            }
            if ($type !== '' && $operation->type !== $type) {
                continue;
            }
            $items[] = $this->operationView($ctx, $operation);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['siteId' => $siteId, 'status' => $status, 'type' => $type],
            'permissions' => [
                'canCreate' => $this->authorization->can($ctx, 'skywriter_operation', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showOperation(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $operation = $this->findOperationOrFail($ctx, $id);
        if (!$this->authorization->can($ctx, 'skywriter_operation', 'read', SkywriterPolicies::operationObject($operation->toArray()))) {
            throw HttpException::forbidden('You do not have permission to view this Skywriter operation.');
        }
        $view = $this->operationView($ctx, $operation);
        $observations = array_values(array_filter(
            $this->repo->observationsForTenant($ctx->tenant->id),
            static fn (SkywriterObservationDTO $row): bool => $row->operationId === $operation->id
        ));
        $view['observation'] = $observations !== [] ? $this->observationView($ctx, $observations[0]) : null;
        return $view;
    }

    /** @return array<string, mixed> */
    public function createOperation(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $tenantId = $ctx->tenant->id;
        if (!$this->authorization->can($ctx, 'skywriter_operation', 'create', ['id' => 'new', 'tenantId' => $tenantId])) {
            throw HttpException::forbidden('You do not have permission to create Skywriter operations.');
        }
        return $this->recordOperation($ctx, $input, true);
    }

    /** @return array<string, mixed> */
    public function cancelOperation(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $operation = $this->findOperationOrFail($ctx, $id);
        if (!$this->authorization->can($ctx, 'skywriter_operation', 'cancel', SkywriterPolicies::operationObject($operation->toArray()))) {
            throw HttpException::forbidden('You do not have permission to cancel this Skywriter operation.');
        }
        if (!in_array($operation->status, ['queued', 'running'], true)) {
            throw HttpException::conflict('Only queued or running Skywriter operations can be cancelled.');
        }
        $provider = $this->providerFor($ctx);
        $result = $this->safeProviderCall(
            fn (): array => $provider->cancelOperation($operation->providerOperationId !== '' ? $operation->providerOperationId : $operation->id),
            ['status' => 'cancelled', 'cancelled' => true]
        );
        $now = Dates::now();
        $providerCancelStatus = (string) ($result['status'] ?? 'cancelled');
        $operation->status = $providerCancelStatus === 'succeeded' ? 'succeeded' : 'cancelled';
        $operation->providerStatus = $operation->status === 'succeeded' ? 'succeeded' : 'cancelled';
        $operation->completedAt = $now;
        $operation->updatedAt = $now;
        $this->repo->saveOperation($operation);
        if ($operation->status === 'cancelled') {
            $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-cancelled-' . $operation->id);
        }
        return $this->operationView($ctx, $operation);
    }

    /** @return array<string, mixed> */
    public function retryOperation(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $operation = $this->findOperationOrFail($ctx, $id);
        if (!$this->authorization->can($ctx, 'skywriter_operation', 'retry', SkywriterPolicies::operationObject($operation->toArray()))) {
            throw HttpException::forbidden('You do not have permission to retry this Skywriter operation.');
        }
        if (!in_array($operation->status, ['failed', 'cancelled'], true)) {
            throw HttpException::conflict('Only failed or cancelled Skywriter operations can be retried.');
        }
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') {
            $idempotencyKey = 'retry-' . $operation->id . '-' . bin2hex(random_bytes(4));
        }
        $created = $this->recordOperation($ctx, [
            'type' => $operation->type,
            'siteId' => $operation->siteId,
            'resourceType' => $operation->resourceType,
            'resourceId' => $operation->resourceId,
            'desiredGeneration' => $operation->desiredGeneration,
            'idempotencyKey' => $idempotencyKey,
            'input' => $operation->input,
        ], true);
        $this->publish($ctx, 'operation.retried', [
            'operationId' => (string) ($created['id'] ?? ''),
            'previousOperationId' => $operation->id,
            'operationType' => $operation->type,
            'type' => $operation->type,
            'status' => (string) ($created['status'] ?? 'queued'),
            'siteId' => $operation->siteId,
            'desiredGeneration' => $operation->desiredGeneration,
            'observedGeneration' => (int) ($created['observedGeneration'] ?? 0),
            'resourceType' => $operation->resourceType,
            'resourceId' => $operation->resourceId,
        ], 'operation-retried-' . $operation->id . '-' . (string) ($created['id'] ?? ''));
        $created['previousOperationId'] = $operation->id;
        return $created;
    }

    /** @return array<string, mixed> */
    public function listObservations(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        if (!$this->authorization->can($ctx, 'skywriter_observation', 'read', ['id' => 'observations', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to view Skywriter observed state.');
        }
        $items = array_map(
            fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row),
            $this->repo->observationsForTenant($ctx->tenant->id, $filters)
        );
        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array<string, mixed> */
    public function showObservation(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $observation = $this->repo->findObservation($ctx->tenant->id, $id);
        if ($observation === null) {
            throw HttpException::notFound('Skywriter observation not found.');
        }
        if (!$this->authorization->can($ctx, 'skywriter_observation', 'read', SkywriterPolicies::observationObject($observation->toArray()))) {
            throw HttpException::forbidden('You do not have permission to view this Skywriter observation.');
        }
        return $this->observationView($ctx, $observation);
    }

    /** @return array<string, mixed> */
    public function auditLog(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        if (!$this->authorization->can($ctx, 'skywriter_audit_log', 'read', SkywriterPolicies::settingsObject($ctx->tenant->id))) {
            throw HttpException::forbidden('You do not have permission to view the Skywriter audit log.');
        }
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $action = trim((string) ($filters['action'] ?? ''));
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        $items = [];
        foreach ($this->audit->rowsForTenant($ctx->tenant->id) as $row) {
            if (($row['appId'] ?? '') !== 'skywriter') {
                continue;
            }
            if ($action !== '' && ($row['action'] ?? '') !== $action) {
                continue;
            }
            if ($search !== '') {
                $haystack = strtolower(json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }
            $items[] = $row;
            if (count($items) >= $limit) {
                break;
            }
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['search' => $search, 'action' => $action, 'limit' => $limit],
            'permissions' => ['canView' => true],
        ];
    }

    /** @return array<string, mixed> */
    public function providerHealth(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        if (!$this->authorization->can($ctx, 'skywriter_provider', 'health', SkywriterPolicies::providerObject($ctx->tenant->id))) {
            throw HttpException::forbidden('You do not have permission to read Skywriter provider health.');
        }
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $health = $this->safeProviderCall(fn (): array => $this->providerFor($ctx)->health(), ['status' => 'error', 'message' => 'Provider health could not be read.']);
        return ['mode' => (string) ($settings['providerMode'] ?? 'local'), 'health' => $health];
    }

    /** @return array<string, mixed> */
    public function providerCapabilities(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        if (!$this->authorization->can($ctx, 'skywriter_provider', 'capabilities', SkywriterPolicies::providerObject($ctx->tenant->id))) {
            throw HttpException::forbidden('You do not have permission to read Skywriter provider capabilities.');
        }
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $capabilities = $this->safeProviderCall(
            fn (): array => $this->providerFor($ctx)->capabilities(),
            ['provider' => (string) ($settings['providerMode'] ?? 'local'), 'available' => false]
        );
        return ['mode' => (string) ($settings['providerMode'] ?? 'local'), 'capabilities' => $capabilities];
    }

    /** @return array<string, mixed> */
    public function settings(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $result = $this->appSettings->get($ctx, self::SETTINGS_ID);
        $result['providerModes'] = $this->config()['providerModes'] ?? [];
        $result['billing'] = [
            'mode' => (string) ($result['settings']['billingMode'] ?? $this->config()['defaultBillingMode'] ?? 'disabled'),
            'enabled' => false,
            'metrics' => $this->config()['metrics'] ?? [],
            'unitCatalog' => $this->config()['units'] ?? [],
        ];
        $result['provider'] = $this->providerHealthSummary($ctx);
        return $result;
    }

    /** @return array<string, mixed> */
    public function saveSettings(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->appSettings->save($ctx, self::SETTINGS_ID, $input);
        return $this->settings($ctx);
    }

    /** @return array<string, mixed> */
    private function providerHealthSummary(AuthContextDTO $ctx): array
    {
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $health = $this->safeProviderCall(fn (): array => $this->providerFor($ctx)->health(), ['status' => 'error', 'message' => 'Provider health could not be read.']);
        return ['mode' => (string) ($settings['providerMode'] ?? 'local'), 'health' => $health];
    }

    /** @return array<string, mixed> */
    private function recordOperation(AuthContextDTO $ctx, array $input, bool $checkPermission): array
    {
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $type = trim((string) ($input['type'] ?? ''));
        $allowedTypes = $this->operationTypeIds();
        if ($type === '' || !in_array($type, $allowedTypes, true)) {
            $errors['type'] = 'Select a valid Skywriter operation type.';
        }
        $typeResources = $this->operationTypeResourceTypes();
        $resourceType = trim((string) ($input['resourceType'] ?? ''));
        if ($resourceType === '') {
            $resourceType = $typeResources[$type] ?? 'site';
        }
        if (!in_array($resourceType, $this->resourceTypeIds(), true)) {
            $errors['resourceType'] = 'Select a valid Skywriter resource type.';
        }
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $resourceId = trim((string) ($input['resourceId'] ?? ''));
        if ($siteId === '' && $resourceType === 'site') {
            $siteId = $resourceId;
        }
        if ($resourceId === '' && $siteId !== '') {
            $resourceId = $siteId;
        }
        if ($resourceType === 'site') {
            if ($siteId === '' || $this->repo->findSite($siteId) === null) {
                $errors['siteId'] = 'Choose an existing Skywriter site.';
            }
        } elseif ($resourceId === '') {
            $errors['resourceId'] = 'Enter the target resource identifier.';
        }
        if ($siteId !== '' && !isset($errors['siteId']) && $this->repo->findSite($siteId) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
        }
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if (mb_strlen($idempotencyKey) > 200) {
            $errors['idempotencyKey'] = 'Idempotency key must be 200 characters or fewer.';
        }
        $rawInput = is_array($input['input'] ?? null) ? $input['input'] : [];
        $safeInput = DomainEventSanitizer::sanitizePayload($rawInput);
        if (strlen((string) json_encode($safeInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) {
            $errors['input'] = 'Operation input is too large.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($idempotencyKey !== '') {
            $existing = $this->repo->findOperationByIdempotencyKey($tenantId, $idempotencyKey);
            if ($existing !== null) {
                $view = $this->operationView($ctx, $existing);
                $view['idempotentReplay'] = true;
                return $view;
            }
        }
        $site = $siteId !== '' ? $this->repo->findSite($siteId) : null;
        $desiredGeneration = max(1, (int) ($input['desiredGeneration'] ?? ($site?->desiredGeneration ?? 1)));
        $now = Dates::now();
        $operationId = Ids::new('swop');
        if ($idempotencyKey === '') {
            $idempotencyKey = 'auto-' . $operationId;
        }
        $operation = new SkywriterOperationDTO(
            id: $operationId,
            tenantId: $tenantId,
            type: $type,
            siteId: $siteId,
            resourceType: $resourceType,
            resourceId: $resourceId,
            status: 'queued',
            desiredGeneration: $desiredGeneration,
            observedGeneration: 0,
            providerStatus: 'queued',
            idempotencyKey: $idempotencyKey,
            requestedBy: $ctx->actorId(),
            requestedByName: $ctx->actorName(),
            input: $safeInput,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveOperation($operation);
        $this->publish($ctx, 'operation.created', $this->operationEventPayload($operation), 'operation-created-' . $operation->id);
        $provider = $this->providerFor($ctx);
        try {
            $result = $provider->createOperation([
                'operationId' => $operation->id,
                'tenantId' => $tenantId,
                'siteId' => $operation->siteId,
                'resourceType' => $operation->resourceType,
                'resourceId' => $operation->resourceId,
                'type' => $operation->type,
                'desiredGeneration' => $operation->desiredGeneration,
                'idempotencyKey' => $operation->idempotencyKey,
                'input' => $operation->input,
                'requestedBy' => $operation->requestedBy,
                'approvalRef' => trim((string) ($input['approvalRef'] ?? '')),
            ]);
        } catch (\Throwable $e) {
            $result = [
                'id' => '',
                'status' => 'failed',
                'providerStatus' => 'error',
                'error' => $e instanceof HttpException ? $e->getMessage() : 'The Skywriter provider request failed.',
                'observedGeneration' => 0,
            ];
        }
        $startedAt = $now;
        $completedAt = Dates::now();
        $providerStatus = trim((string) ($result['status'] ?? $result['providerStatus'] ?? 'succeeded'));
        if (!in_array($providerStatus, SkywriterOperationDTO::STATUSES, true)) {
            $providerStatus = ($result['error'] ?? '') !== '' ? 'failed' : 'succeeded';
        }
        $operation->status = $providerStatus;
        $operation->providerStatus = (string) ($result['providerStatus'] ?? $providerStatus);
        $operation->providerOperationId = (string) ($result['id'] ?? '');
        $operation->observedGeneration = max(0, (int) ($result['observedGeneration'] ?? 0));
        $operation->error = (string) ($result['error'] ?? '');
        $safeResult = $result;
        unset($safeResult['observed']);
        $operation->result = DomainEventSanitizer::sanitizePayload($safeResult);
        $operation->startedAt = $startedAt;
        $operation->completedAt = $completedAt;
        $operation->updatedAt = $completedAt;
        $this->repo->saveOperation($operation);

        $observedPayload = null;
        if ($operation->status === 'succeeded') {
            try {
                $observedResponse = $provider->getObserved([
                    'tenantId' => $tenantId,
                    'siteId' => $operation->siteId,
                    'resourceType' => $operation->resourceType,
                    'resourceId' => $operation->resourceId,
                    'operationId' => $operation->id,
                    'providerOperationId' => $operation->providerOperationId,
                ]);
                $items = is_array($observedResponse['items'] ?? null) ? $observedResponse['items'] : [];
                if (isset($items[0]) && is_array($items[0])) {
                    $observedPayload = $items[0];
                }
            } catch (\Throwable) {
                $observedPayload = null;
            }
            if ($observedPayload === null && is_array($result['observed'] ?? null)) {
                $observedPayload = $result['observed'];
            }
            if ($observedPayload === null) {
                $observedPayload = [
                    'resourceType' => $operation->resourceType,
                    'resourceId' => $operation->resourceId,
                    'siteId' => $operation->siteId,
                    'desiredGeneration' => $operation->desiredGeneration,
                    'observedGeneration' => $operation->desiredGeneration,
                    'state' => $operation->resourceType === 'site' ? 'ready' : 'ready',
                    'providerStatus' => $operation->status,
                    'observed' => ['provider' => $operation->providerStatus],
                    'observedAt' => $completedAt,
                ];
            }
        }
        if ($observedPayload !== null) {
            $observationNow = Dates::now();
            $observation = new SkywriterObservationDTO(
                id: Ids::new('swobs'),
                tenantId: $tenantId,
                siteId: (string) ($observedPayload['siteId'] ?? $operation->siteId),
                resourceType: (string) ($observedPayload['resourceType'] ?? $operation->resourceType),
                resourceId: (string) ($observedPayload['resourceId'] ?? $operation->resourceId),
                desiredGeneration: max(0, (int) ($observedPayload['desiredGeneration'] ?? $operation->desiredGeneration)),
                observedGeneration: max(0, (int) ($observedPayload['observedGeneration'] ?? $operation->observedGeneration)),
                state: (string) ($observedPayload['state'] ?? 'ready'),
                providerStatus: (string) ($observedPayload['providerStatus'] ?? $operation->status),
                observed: is_array($observedPayload['observed'] ?? null) ? DomainEventSanitizer::sanitizePayload($observedPayload['observed']) : [],
                lastError: isset($observedPayload['lastError']) && $observedPayload['lastError'] !== '' ? (string) $observedPayload['lastError'] : null,
                operationId: $operation->id,
                observedAt: (string) ($observedPayload['observedAt'] ?? $observationNow),
                createdAt: $observationNow,
                updatedAt: $observationNow,
            );
            $this->repo->saveObservation($observation);
            $this->publish($ctx, 'observation.recorded', [
                'observationId' => $observation->id,
                'resourceId' => $observation->resourceId,
                'resourceType' => $observation->resourceType,
                'siteId' => $observation->siteId,
                'state' => $observation->state,
                'desiredGeneration' => $observation->desiredGeneration,
                'observedGeneration' => $observation->observedGeneration,
                'operationId' => $observation->operationId ?? '',
            ], 'observation-recorded-' . $observation->id);
            if ($observation->resourceType === 'site') {
                $site = $this->repo->findSite($observation->resourceId);
                if ($site !== null) {
                    $site->providerStatus = $observation->providerStatus;
                    $site->observedGeneration = $observation->observedGeneration;
                    $site->lastObservedAt = $observation->observedAt;
                    $site->lastError = $observation->lastError;
                    $site->status = match ($observation->state) {
                        'ready', 'running' => 'ready',
                        'failed' => 'failed',
                        'retired' => 'retired',
                        'maintenance' => 'maintenance',
                        'provisioning', 'pending' => 'provisioning',
                        default => $site->status,
                    };
                    $site->updatedAt = $observationNow;
                    $this->repo->saveSite($site);
                }
            }
            $operation->observedGeneration = $observation->observedGeneration;
            $operation->updatedAt = $observationNow;
            $this->repo->saveOperation($operation);
        }
        if ($operation->status === 'failed') {
            $this->publish($ctx, 'operation.failed', $this->operationEventPayload($operation), 'operation-failed-' . $operation->id);
        } elseif ($operation->status === 'succeeded') {
            $this->publish($ctx, 'operation.succeeded', $this->operationEventPayload($operation), 'operation-succeeded-' . $operation->id);
        }
        return $this->operationView($ctx, $operation);
    }

    private function syncDesired(AuthContextDTO $ctx, SkywriterSiteDTO $site): void
    {
        try {
            $this->providerFor($ctx)->syncDesired([
                'tenantId' => $ctx->tenant->id,
                'siteId' => $site->id,
                'desiredGeneration' => $site->desiredGeneration,
                'site' => $site->toArray(),
            ]);
        } catch (\Throwable) {
            // Desired intent is already persisted in core; the operation record
            // and provider health/callback path surface reconciliation failures.
        }
    }

    private function providerFor(AuthContextDTO $ctx): SkywriterProviderInterface
    {
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $mode = (string) ($settings['providerMode'] ?? 'local');
        if ($mode !== 'http') {
            return $this->localProvider;
        }
        if ($this->httpProviderFactory === null) {
            throw new HttpException(502, 'provider_not_configured', 'The Skywriter HTTP provider is not configured.');
        }
        $provider = ($this->httpProviderFactory)($settings);
        if (!$provider instanceof SkywriterProviderInterface) {
            throw new HttpException(502, 'provider_not_configured', 'The Skywriter HTTP provider factory returned an invalid adapter.');
        }
        return $provider;
    }

    /** @return array<string, mixed> */
    private function safeProviderCall(\Closure $call, array $fallback): array
    {
        try {
            $result = $call();
            return is_array($result) ? $result : $fallback;
        } catch (\Throwable $e) {
            return $fallback + ['error' => $e instanceof HttpException ? $e->getMessage() : 'The Skywriter provider request failed.'];
        }
    }

    private function findSiteOrFail(string $id): SkywriterSiteDTO
    {
        $site = $this->repo->findSite(trim($id));
        if ($site === null) {
            throw HttpException::notFound('Skywriter site not found.');
        }
        return $site;
    }

    private function findOperationOrFail(AuthContextDTO $ctx, string $id): SkywriterOperationDTO
    {
        $operation = $this->repo->findOperation($ctx->tenant->id, trim($id));
        if ($operation === null) {
            throw HttpException::notFound('Skywriter operation not found.');
        }
        return $operation;
    }

    /** @return array<string, mixed> */
    private function siteView(AuthContextDTO $ctx, SkywriterSiteDTO $site): array
    {
        $raw = $site->toArray();
        $redacted = [];
        if (!SkywriterPolicies::siteMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $redacted = ['createdBy', 'updatedBy'];
        }
        $access = $this->authorization->accessMap($ctx, 'skywriter_site', SkywriterPolicies::siteObject($site->toArray()));
        $access['create'] = $this->authorization->can($ctx, 'skywriter_site', 'create', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform']));
        $raw['statusLabel'] = $this->labelFor('siteStatuses', $site->status);
        $raw['access'] = $access;
        if ($redacted !== []) {
            $raw['redactedFields'] = $redacted;
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function operationView(AuthContextDTO $ctx, SkywriterOperationDTO $operation): array
    {
        $raw = $operation->toArray();
        $raw['typeLabel'] = $this->labelFor('operationTypes', $operation->type);
        $raw['statusLabel'] = $this->labelFor('operationStatuses', $operation->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_operation', SkywriterPolicies::operationObject($operation->toArray()));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function observationView(AuthContextDTO $ctx, SkywriterObservationDTO $observation): array
    {
        $raw = $observation->toArray();
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_observation', SkywriterPolicies::observationObject($observation->toArray()));
        return $raw;
    }

    /** @return array<string, mixed> */
    private function operationEventPayload(SkywriterOperationDTO $operation): array
    {
        return [
            'operationId' => $operation->id,
            'operationType' => $operation->type,
            'type' => $operation->type,
            'status' => $operation->status,
            'siteId' => $operation->siteId,
            'resourceType' => $operation->resourceType,
            'resourceId' => $operation->resourceId,
            'desiredGeneration' => $operation->desiredGeneration,
            'observedGeneration' => $operation->observedGeneration,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
            // Projection failures must not roll back already persisted desired/operation state.
        }
    }
}
