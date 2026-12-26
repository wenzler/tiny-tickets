<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterClusterDTO;
use TinyTickets\Dto\SkywriterHostConfigDTO;
use TinyTickets\Dto\SkywriterHostImageDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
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
        private readonly ?AppGrantService $grants = null,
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

    private function assertCanReadFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_kvm_host'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'read', SkywriterPolicies::fleetObject(['id' => 'fleet']))) {
            throw HttpException::forbidden('You do not have permission to view the Skywriter fleet.');
        }
    }

    private function assertCanManageFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_kvm_host'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'manage', SkywriterPolicies::fleetObject(['id' => 'fleet']))) {
            throw HttpException::forbidden('Platform authority is required to manage the Skywriter fleet.');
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
            'hostTransitions' => $this->config()['hostTransitions'] ?? [],
            'clusterStatuses' => $this->config()['clusterStatuses'] ?? [],
            'hostImageFormats' => $this->config()['hostImageFormats'] ?? [],
            'hostBootModes' => $this->config()['hostBootModes'] ?? [],
            'ilaRefLimits' => $this->config()['ilaRef'] ?? [],
            'vmStates' => $this->config()['vmStates'] ?? [],
            'metrics' => $this->config()['metrics'] ?? [],
            'billingModes' => $this->config()['billingModes'] ?? [],
            'sites' => [],
            'clusters' => [],
            'hosts' => [],
            'hostImages' => [],
            'hostConfigs' => [],
            'permissions' => [
                'accessMap' => $this->authorization->accessMap($ctx, 'skywriter', SkywriterPolicies::workspaceObject($ctx->tenant->id)),
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
                'canManageHosts' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'manage', SkywriterPolicies::fleetObject(['id' => 'host', 'siteId' => ''])),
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
            foreach ($this->repo->clusters() as $cluster) {
                $options['clusters'][] = [
                    'id' => $cluster->id,
                    'name' => $cluster->name,
                    'siteId' => $cluster->siteId,
                    'status' => $cluster->status,
                    'label' => $cluster->name,
                ];
            }
            foreach ($this->repo->hosts() as $host) {
                $row = ['id' => $host->id, 'name' => $host->name, 'siteId' => $host->siteId, 'state' => $host->state, 'label' => $host->name . ($host->hostname !== '' ? ' - ' . $host->hostname : '')];
                if (SkywriterPolicies::fleetMutable($ctx)) {
                    $row['clusterId'] = $host->clusterId;
                    $row['observedState'] = $host->observedState;
                    $row['ilaRef'] = $host->ilaRef;
                }
                $options['hosts'][] = $row;
            }
            foreach ($this->repo->hostImages() as $image) {
                $options['hostImages'][] = ['id' => $image->id, 'name' => $image->name, 'version' => $image->version, 'format' => $image->format, 'label' => $image->name . ($image->version !== '' ? ' ' . $image->version : '')];
            }
            foreach ($this->repo->hostConfigs() as $config) {
                $options['hostConfigs'][] = ['id' => $config->id, 'name' => $config->name, 'siteId' => $config->siteId, 'clusterId' => $config->clusterId, 'hostId' => $config->hostId, 'label' => $config->name];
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
                'clusters' => count($this->repo->clusters()),
                'hosts' => count($this->repo->hosts()),
                'quarantinedHosts' => count(array_filter($this->repo->hosts(), static fn (SkywriterKvmHostDTO $host): bool => $host->state === 'quarantined')),
                'hostImages' => count($this->repo->hostImages()),
                'hostConfigs' => count($this->repo->hostConfigs()),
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
        $view['clusters'] = array_values(array_map(
            fn (SkywriterClusterDTO $cluster): array => $this->clusterView($ctx, $cluster),
            array_filter($this->repo->clusters(), static fn (SkywriterClusterDTO $cluster): bool => $cluster->siteId === $site->id)
        ));
        $view['hosts'] = array_values(array_map(
            fn (SkywriterKvmHostDTO $host): array => $this->hostView($ctx, $host),
            array_filter($this->repo->hosts(), static fn (SkywriterKvmHostDTO $host): bool => $host->siteId === $site->id)
        ));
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
        foreach ($this->repo->clusters() as $cluster) {
            if ($cluster->siteId === $site->id) {
                throw HttpException::conflict('Delete or move clusters before deleting this Skywriter site.', 'skywriter_site_in_use');
            }
        }
        foreach ($this->repo->hosts() as $host) {
            if ($host->siteId === $site->id) {
                throw HttpException::conflict('Delete or move hosts before deleting this Skywriter site.', 'skywriter_site_in_use');
            }
        }
        foreach ($this->repo->hostConfigs() as $config) {
            if ($config->siteId === $site->id) {
                throw HttpException::conflict('Update host configurations before deleting this Skywriter site.', 'skywriter_site_in_use');
            }
        }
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
    public function listClusters(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_cluster');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $status = trim((string) ($filters['status'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $siteNames = [];
        foreach ($this->repo->sites() as $site) {
            $siteNames[$site->id] = $site->name;
        }
        $items = [];
        foreach ($this->repo->clusters() as $cluster) {
            if ($siteId !== '' && $cluster->siteId !== $siteId) {
                continue;
            }
            if ($status !== '' && $cluster->status !== $status) {
                continue;
            }
            $haystack = strtolower($cluster->name . ' ' . $cluster->description . ' ' . ($siteNames[$cluster->siteId] ?? ''));
            if ($search !== '' && !str_contains($haystack, $search)) {
                continue;
            }
            $items[] = $this->clusterView($ctx, $cluster);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['search' => $search, 'status' => $status, 'siteId' => $siteId],
            'permissions' => ['canManageHosts' => SkywriterPolicies::fleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showCluster(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_cluster');
        $cluster = $this->findClusterOrFail($id);
        $view = $this->clusterView($ctx, $cluster);
        $hosts = array_values(array_map(
            fn (SkywriterKvmHostDTO $host): array => $this->hostView($ctx, $host),
            array_filter($this->repo->hosts(), static fn (SkywriterKvmHostDTO $host): bool => $host->clusterId === $cluster->id)
        ));
        $view['hosts'] = $hosts;
        return $view;
    }

    /** @return array<string, mixed> */
    public function createCluster(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_cluster');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $description = trim((string) ($input['description'] ?? ''));
        $this->validateFleetName($name, $errors, 'name');
        if ($siteId === '' || $this->repo->findSite($siteId) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
        }
        if (!in_array($status, SkywriterClusterDTO::STATUSES, true)) {
            $errors['status'] = 'Select a valid cluster status.';
        }
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($name !== '' && $siteId !== '') {
            foreach ($this->repo->clusters() as $existing) {
                if ($existing->siteId === $siteId && strcasecmp($existing->name, $name) === 0) {
                    $errors['name'] = 'A cluster with this display name already exists at this site.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $actorId = $ctx->actorId();
        $cluster = new SkywriterClusterDTO(
            id: Ids::new('swc'),
            siteId: $siteId,
            name: $name,
            description: $description,
            status: $status,
            providerStatus: 'pending',
            desiredGeneration: 1,
            observedGeneration: 0,
            createdBy: $actorId,
            updatedBy: $actorId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveCluster($cluster);
        $this->publish($ctx, 'cluster.created', [
            'clusterId' => $cluster->id,
            'clusterName' => $cluster->name,
            'siteId' => $cluster->siteId,
            'status' => $cluster->status,
            'desiredGeneration' => $cluster->desiredGeneration,
        ], 'cluster-created-' . $cluster->id);
        return $this->clusterView($ctx, $cluster);
    }

    /** @return array<string, mixed> */
    public function updateCluster(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_cluster');
        $cluster = $this->findClusterOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $cluster->name = trim((string) $input['name']);
            $this->validateFleetName($cluster->name, $errors, 'name');
            if ($cluster->name !== '') {
                foreach ($this->repo->clusters() as $existing) {
                    if ($existing->id !== $cluster->id && $existing->siteId === $cluster->siteId && strcasecmp($existing->name, $cluster->name) === 0) {
                        $errors['name'] = 'A cluster with this display name already exists at this site.';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) $input['siteId']);
            if ($siteId === '' || $this->repo->findSite($siteId) === null) {
                $errors['siteId'] = 'Choose an existing Skywriter site.';
            } elseif ($siteId !== $cluster->siteId) {
                foreach ($this->repo->hosts() as $host) {
                    if ($host->clusterId === $cluster->id && $host->siteId !== $siteId) {
                        $errors['siteId'] = 'Move the cluster hosts before moving the cluster to another site.';
                        break;
                    }
                }
                if (!isset($errors['siteId'])) {
                    foreach ($this->repo->hostConfigs() as $hostConfig) {
                        if ($hostConfig->clusterId === $cluster->id && $hostConfig->siteId !== null && $hostConfig->siteId !== $siteId) {
                            $errors['siteId'] = 'Update host configurations before moving the cluster to another site.';
                            break;
                        }
                    }
                }
            }
            if (!isset($errors['siteId'])) {
                $cluster->siteId = $siteId;
            }
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterClusterDTO::STATUSES, true)) {
                $errors['status'] = 'Select a valid cluster status.';
            } else {
                $cluster->status = $status;
            }
        }
        if (array_key_exists('description', $input)) {
            $cluster->description = trim((string) $input['description']);
            if (mb_strlen($cluster->description) > 1000) {
                $errors['description'] = 'Description must be 1000 characters or fewer.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $cluster->desiredGeneration++;
        $cluster->updatedBy = $ctx->actorId();
        $cluster->updatedAt = Dates::now();
        $this->repo->saveCluster($cluster);
        $this->publish($ctx, 'cluster.updated', [
            'clusterId' => $cluster->id,
            'clusterName' => $cluster->name,
            'siteId' => $cluster->siteId,
            'status' => $cluster->status,
            'desiredGeneration' => $cluster->desiredGeneration,
        ], 'cluster-updated-' . $cluster->id . '-g' . $cluster->desiredGeneration);
        return $this->clusterView($ctx, $cluster);
    }

    /** @return array<string, mixed> */
    public function deleteCluster(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_cluster');
        $cluster = $this->findClusterOrFail($id);
        foreach ($this->repo->hosts() as $host) {
            if ($host->clusterId === $cluster->id) {
                throw HttpException::conflict('Move or remove hosts before deleting this Skywriter cluster.', 'skywriter_cluster_in_use');
            }
        }
        foreach ($this->repo->hostConfigs() as $config) {
            if ($config->clusterId === $cluster->id) {
                throw HttpException::conflict('Update host configurations before deleting this Skywriter cluster.', 'skywriter_cluster_in_use');
            }
        }
        $this->repo->deleteCluster($cluster->id);
        $this->publish($ctx, 'cluster.deleted', [
            'clusterId' => $cluster->id,
            'clusterName' => $cluster->name,
            'siteId' => $cluster->siteId,
            'status' => 'deleted',
        ], 'cluster-deleted-' . $cluster->id);
        return ['id' => $cluster->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listHosts(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_kvm_host');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $clusterId = trim((string) ($filters['clusterId'] ?? ''));
        $state = trim((string) ($filters['state'] ?? ''));
        $observedState = trim((string) ($filters['observedState'] ?? ''));
        $ila = strtolower(trim((string) ($filters['ila'] ?? '')));
        if (!in_array($ila, ['', 'linked', 'unlinked'], true)) {
            $ila = '';
        }
        $siteNames = [];
        foreach ($this->repo->sites() as $site) {
            $siteNames[$site->id] = $site->name;
        }
        $clusterNames = [];
        foreach ($this->repo->clusters() as $cluster) {
            $clusterNames[$cluster->id] = $cluster->name;
        }
        $items = [];
        foreach ($this->repo->hosts() as $host) {
            if ($siteId !== '' && $host->siteId !== $siteId) {
                continue;
            }
            if ($clusterId !== '' && (string) $host->clusterId !== $clusterId) {
                continue;
            }
            if ($state !== '' && $host->state !== $state) {
                continue;
            }
            if ($observedState !== '' && $host->observedState !== $observedState) {
                continue;
            }
            $hasIla = is_array($host->ilaRef) && trim((string) ($host->ilaRef['id'] ?? '')) !== '';
            if ($ila === 'linked' && !$hasIla) {
                continue;
            }
            if ($ila === 'unlinked' && $hasIla) {
                continue;
            }
            $ilaHaystack = '';
            if (is_array($host->ilaRef)) {
                $ilaHaystack = implode(' ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $host->ilaRef));
            }
            $haystack = strtolower($host->name . ' ' . $host->hostname . ' ' . $host->description . ' ' . ($siteNames[$host->siteId] ?? '') . ' ' . ($clusterNames[(string) $host->clusterId] ?? '') . ' ' . $ilaHaystack);
            if ($search !== '' && !str_contains($haystack, $search)) {
                continue;
            }
            $items[] = $this->hostView($ctx, $host);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => [
                'search' => $search, 'siteId' => $siteId, 'clusterId' => $clusterId,
                'state' => $state, 'observedState' => $observedState, 'ila' => $ila,
            ],
            'permissions' => ['canManageHosts' => SkywriterPolicies::fleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showHost(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $tenantId = $ctx->tenant->id;
        $view = $this->hostView($ctx, $host);
        $view['operations'] = array_map(
            fn (SkywriterOperationDTO $op): array => $this->operationView($ctx, $op),
            array_values(array_filter(
                $this->repo->operationsForTenant($tenantId),
                static fn (SkywriterOperationDTO $op): bool => $op->resourceType === 'host' && $op->resourceId === $host->id
            ))
        );
        $view['observations'] = array_map(
            fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row),
            $this->repo->observationsForTenant($tenantId, ['resourceType' => 'host', 'resourceId' => $host->id])
        );
        $latest = $this->repo->findLatestObservationForResource($tenantId, 'host', $host->id);
        $view['latestObservation'] = $latest !== null ? $this->observationView($ctx, $latest) : null;
        return $view;
    }

    /** @return array<string, mixed> */
    public function createHost(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $clusterId = trim((string) ($input['clusterId'] ?? ''));
        $hostname = trim((string) ($input['hostname'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $cpuCores = max(0, (int) ($input['cpuCores'] ?? 0));
        $memoryGiB = max(0, (int) ($input['memoryGiB'] ?? 0));
        $initialState = strtolower(trim((string) ($input['state'] ?? 'quarantined')));
        $this->validateFleetName($name, $errors, 'name');
        if ($siteId === '' || $this->repo->findSite($siteId) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
        }
        if ($clusterId !== '') {
            $cluster = $this->repo->findCluster($clusterId);
            if ($cluster === null) {
                $errors['clusterId'] = 'Choose an existing Skywriter cluster.';
            } elseif ($siteId !== '' && $cluster->siteId !== $siteId) {
                $errors['clusterId'] = 'The cluster belongs to a different Skywriter site.';
            }
        }
        if ($hostname !== '' && (strlen($hostname) > 253 || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $hostname) !== 1)) {
            $errors['hostname'] = 'Enter a valid host name of 253 characters or fewer without spaces.';
        }
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($cpuCores < 0 || $cpuCores > 4096) {
            $errors['cpuCores'] = 'CPU cores must be between 0 and 4096.';
        }
        if ($memoryGiB < 0 || $memoryGiB > 1048576) {
            $errors['memoryGiB'] = 'Memory must be between 0 and 1048576 GiB.';
        }
        if (!in_array($initialState, ['discovered', 'quarantined'], true)) {
            $errors['state'] = 'New hosts start as discovered or quarantined until enrollment.';
        }
        $ilaRef = null;
        if (array_key_exists('ilaRef', $input)) {
            $ilaRef = $this->normalizeIlaRef($input['ilaRef'], $errors);
        }
        if ($name !== '' && $siteId !== '') {
            foreach ($this->repo->hosts() as $existing) {
                if ($existing->siteId === $siteId && strcasecmp($existing->name, $name) === 0) {
                    $errors['name'] = 'A host with this display name already exists at this site.';
                    break;
                }
            }
        }
        if ($hostname !== '') {
            foreach ($this->repo->hosts() as $existing) {
                if ($existing->hostname !== '' && strcasecmp($existing->hostname, $hostname) === 0) {
                    $errors['hostname'] = 'A host with this host name already exists.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $actorId = $ctx->actorId();
        $host = new SkywriterKvmHostDTO(
            id: Ids::new('swh'),
            name: $name,
            siteId: $siteId,
            clusterId: $clusterId !== '' ? $clusterId : null,
            hostname: $hostname,
            description: $description,
            cpuCores: $cpuCores,
            memoryGiB: $memoryGiB,
            state: $initialState,
            observedState: 'discovered',
            providerStatus: 'discovered',
            desiredGeneration: 1,
            observedGeneration: 0,
            lastObservedAt: null,
            lastError: null,
            observed: [],
            ilaRef: $ilaRef,
            createdBy: $actorId,
            updatedBy: $actorId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.created', $this->hostEventPayload($host), 'host-created-' . $host->id);
        $this->syncHostDesired($ctx, $host);
        return $this->hostView($ctx, $host);
    }

    /** @return array<string, mixed> */
    public function updateHost(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $host->name = trim((string) $input['name']);
            $this->validateFleetName($host->name, $errors, 'name');
            if ($host->name !== '') {
                foreach ($this->repo->hosts() as $existing) {
                    if ($existing->id !== $host->id && $existing->siteId === $host->siteId && strcasecmp($existing->name, $host->name) === 0) {
                        $errors['name'] = 'A host with this display name already exists at this site.';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) $input['siteId']);
            if ($siteId === '' || $this->repo->findSite($siteId) === null) {
                $errors['siteId'] = 'Choose an existing Skywriter site.';
            } else {
                $host->siteId = $siteId;
            }
            if ($host->clusterId !== null) {
                $cluster = $this->repo->findCluster((string) $host->clusterId);
                if ($cluster === null || $cluster->siteId !== $host->siteId) {
                    $errors['clusterId'] = 'The host cluster must belong to the selected Skywriter site.';
                }
            }
        }
        if (array_key_exists('clusterId', $input)) {
            $clusterId = trim((string) ($input['clusterId'] ?? ''));
            if ($clusterId === '') {
                $host->clusterId = null;
            } else {
                $cluster = $this->repo->findCluster($clusterId);
                if ($cluster === null) {
                    $errors['clusterId'] = 'Choose an existing Skywriter cluster.';
                } elseif ($cluster->siteId !== $host->siteId) {
                    $errors['clusterId'] = 'The cluster belongs to a different Skywriter site.';
                } else {
                    $host->clusterId = $cluster->id;
                }
            }
        }
        if (array_key_exists('hostname', $input)) {
            $host->hostname = trim((string) ($input['hostname'] ?? ''));
            if ($host->hostname !== '' && (strlen($host->hostname) > 253 || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host->hostname) !== 1)) {
                $errors['hostname'] = 'Enter a valid host name of 253 characters or fewer without spaces.';
            } elseif ($host->hostname !== '') {
                foreach ($this->repo->hosts() as $existing) {
                    if ($existing->id !== $host->id && $existing->hostname !== '' && strcasecmp($existing->hostname, $host->hostname) === 0) {
                        $errors['hostname'] = 'A host with this host name already exists.';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('description', $input)) {
            $host->description = trim((string) ($input['description'] ?? ''));
            if (mb_strlen($host->description) > 1000) {
                $errors['description'] = 'Description must be 1000 characters or fewer.';
            }
        }
        if (array_key_exists('cpuCores', $input)) {
            $cpu = (int) $input['cpuCores'];
            if ($cpu < 0 || $cpu > 4096) {
                $errors['cpuCores'] = 'CPU cores must be between 0 and 4096.';
            } else {
                $host->cpuCores = $cpu;
            }
        }
        if (array_key_exists('memoryGiB', $input)) {
            $memory = (int) $input['memoryGiB'];
            if ($memory < 0 || $memory > 1048576) {
                $errors['memoryGiB'] = 'Memory must be between 0 and 1048576 GiB.';
            } else {
                $host->memoryGiB = $memory;
            }
        }
        if (array_key_exists('ilaRef', $input)) {
            $host->ilaRef = $this->normalizeIlaRef($input['ilaRef'], $errors);
        }
        if (array_key_exists('state', $input)) {
            $errors['state'] = 'Use a host lifecycle transition to change the desired state.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $host->desiredGeneration++;
        $host->providerStatus = 'pending';
        $host->lastError = null;
        $host->updatedBy = $ctx->actorId();
        $host->updatedAt = Dates::now();
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.updated', $this->hostEventPayload($host), 'host-updated-' . $host->id . '-g' . $host->desiredGeneration);
        $this->syncHostDesired($ctx, $host);
        $operation = $this->recordOperation($ctx, [
            'type' => 'host.sync',
            'siteId' => $host->siteId,
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration,
            'idempotencyKey' => 'host-update-' . $host->id . '-g' . $host->desiredGeneration,
            'input' => $this->hostOperationInput($host),
        ], false);
        $fresh = $this->repo->findHost($host->id) ?? $host;
        return $this->hostView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteHost(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        foreach ($this->repo->hostConfigs() as $config) {
            if ($config->hostId === $host->id) {
                $config->hostId = null;
                $config->updatedBy = $ctx->actorId();
                $config->updatedAt = Dates::now();
                $this->repo->saveHostConfig($config);
            }
        }
        $this->repo->deleteHost($host->id);
        $this->publish($ctx, 'host.deleted', [
            'hostId' => $host->id,
            'hostName' => $host->name,
            'siteId' => $host->siteId,
            'state' => 'deleted',
            'observedState' => $host->observedState,
            'desiredGeneration' => $host->desiredGeneration,
            'observedGeneration' => $host->observedGeneration,
        ], 'host-deleted-' . $host->id);
        return ['id' => $host->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function transitionHost(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $target = strtolower(trim((string) ($input['state'] ?? '')));
        $transitions = $this->config()['hostTransitions'] ?? [];
        $allowed = is_array($transitions[$host->state] ?? null) ? $transitions[$host->state] : [];
        if ($target === '' || !in_array($target, $allowed, true)) {
            throw HttpException::conflict('This Skywriter host lifecycle transition is not allowed.', 'invalid_host_transition', [
                'hostId' => $host->id,
                'from' => $host->state,
                'to' => $target,
                'allowed' => array_values($allowed),
            ]);
        }
        $type = match ($target) {
            'quarantined' => 'host.discover',
            'enrolled' => 'host.enroll',
            'ready' => 'host.provision',
            'retired' => 'host.retire',
            default => 'host.sync',
        };
        $gateKey = match ($target) {
            'enrolled' => 'enrollment',
            'retired' => 'retire',
            default => null,
        };
        return $this->performHostAction($ctx, $host, $type, $target, $input, $gateKey);
    }

    /** @return array<string, mixed> */
    public function enrollHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $transitions = $this->config()['hostTransitions'] ?? [];
        $allowed = is_array($transitions[$host->state] ?? null) ? $transitions[$host->state] : [];
        if (!in_array('enrolled', $allowed, true)) {
            throw HttpException::conflict('Only a quarantined Skywriter host can be enrolled.', 'invalid_host_transition', [
                'hostId' => $host->id, 'from' => $host->state, 'to' => 'enrolled', 'allowed' => array_values($allowed),
            ]);
        }
        return $this->performHostAction($ctx, $host, 'host.enroll', 'enrolled', $input, 'enrollment');
    }

    /** @return array<string, mixed> */
    public function reimageHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if (!in_array($host->state, ['available', 'ready', 'maintenance'], true)) {
            throw HttpException::conflict('Only an available, ready or maintenance Skywriter host can be reimaged.', 'invalid_host_transition', [
                'hostId' => $host->id, 'from' => $host->state, 'to' => 'ready',
            ]);
        }
        if (array_key_exists('imageId', $input) && trim((string) $input['imageId']) !== '' && $this->repo->findHostImage(trim((string) $input['imageId'])) === null) {
            throw HttpException::validation(['imageId' => 'Choose an existing Skywriter host image.']);
        }
        return $this->performHostAction($ctx, $host, 'host.reimage', 'ready', $input, 'reimage');
    }

    /** @return array<string, mixed> */
    public function retireHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $transitions = $this->config()['hostTransitions'] ?? [];
        $allowed = is_array($transitions[$host->state] ?? null) ? $transitions[$host->state] : [];
        if (!in_array('retired', $allowed, true)) {
            throw HttpException::conflict('This Skywriter host cannot be retired from its current state.', 'invalid_host_transition', [
                'hostId' => $host->id, 'from' => $host->state, 'to' => 'retired', 'allowed' => array_values($allowed),
            ]);
        }
        return $this->performHostAction($ctx, $host, 'host.retire', 'retired', $input, 'retire');
    }

    /** @return array<string, mixed> */
    public function listHostImages(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_host_image');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $format = strtolower(trim((string) ($filters['format'] ?? '')));
        $active = (string) ($filters['active'] ?? '');
        $items = [];
        foreach ($this->repo->hostImages() as $image) {
            if ($format !== '' && $image->format !== $format) {
                continue;
            }
            if ($active === '1' || strtolower($active) === 'true') {
                if (!$image->active) continue;
            } elseif ($active === '0' || strtolower($active) === 'false') {
                if ($image->active) continue;
            }
            if ($search !== '' && !str_contains(strtolower($image->name . ' ' . $image->version . ' ' . $image->description . ' ' . $image->checksum), $search)) {
                continue;
            }
            $items[] = $this->hostImageView($ctx, $image);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['search' => $search, 'format' => $format, 'active' => $active],
            'permissions' => ['canManageHosts' => SkywriterPolicies::fleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showHostImage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_host_image');
        return $this->hostImageView($ctx, $this->findHostImageOrFail($id));
    }

    /** @return array<string, mixed> */
    public function createHostImage(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_image');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $version = trim((string) ($input['version'] ?? ''));
        $format = strtolower(trim((string) ($input['format'] ?? 'iso')));
        $sourceUrl = trim((string) ($input['sourceUrl'] ?? ''));
        $checksum = trim((string) ($input['checksum'] ?? ''));
        $sizeGiB = max(0, (int) ($input['sizeGiB'] ?? 0));
        $description = trim((string) ($input['description'] ?? ''));
        $active = ($input['active'] ?? true) !== false;
        $this->validateFleetName($name, $errors, 'name');
        if (mb_strlen($version) > 60) {
            $errors['version'] = 'Version must be 60 characters or fewer.';
        }
        if (!in_array($format, SkywriterHostImageDTO::FORMATS, true)) {
            $errors['format'] = 'Select a valid host image format.';
        }
        if ($sourceUrl !== '') {
            $this->validateHttpUrl($sourceUrl, $errors, 'sourceUrl', 'Enter a valid HTTP or HTTPS image source URL without credentials, query strings or fragments.');
        }
        if ($checksum !== '' && (strlen($checksum) > 160 || preg_match('/^[A-Za-z0-9._:+-]+$/', $checksum) !== 1)) {
            $errors['checksum'] = 'Checksum must be 160 safe characters or fewer.';
        }
        if ($sizeGiB < 0 || $sizeGiB > 1048576) {
            $errors['sizeGiB'] = 'Image size must be between 0 and 1048576 GiB.';
        }
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($name !== '') {
            foreach ($this->repo->hostImages() as $existing) {
                if (strcasecmp($existing->name, $name) === 0 && strcasecmp($existing->version, $version) === 0) {
                    $errors['name'] = 'A host image with this name and version already exists.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $actorId = $ctx->actorId();
        $image = new SkywriterHostImageDTO(
            id: Ids::new('swi'),
            name: $name,
            version: $version,
            format: $format,
            sourceUrl: $sourceUrl,
            checksum: $checksum,
            sizeGiB: $sizeGiB,
            description: $description,
            active: $active,
            createdBy: $actorId,
            updatedBy: $actorId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveHostImage($image);
        $this->publish($ctx, 'host_image.created', [
            'imageId' => $image->id,
            'imageName' => $image->name,
            'version' => $image->version,
            'format' => $image->format,
            'active' => $image->active,
        ], 'host-image-created-' . $image->id);
        return $this->hostImageView($ctx, $image);
    }

    /** @return array<string, mixed> */
    public function updateHostImage(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_image');
        $image = $this->findHostImageOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $image->name = trim((string) $input['name']);
            $this->validateFleetName($image->name, $errors, 'name');
        }
        if (array_key_exists('version', $input)) {
            $image->version = trim((string) $input['version']);
            if (mb_strlen($image->version) > 60) {
                $errors['version'] = 'Version must be 60 characters or fewer.';
            }
        }
        if (array_key_exists('format', $input)) {
            $format = strtolower(trim((string) $input['format']));
            if (!in_array($format, SkywriterHostImageDTO::FORMATS, true)) {
                $errors['format'] = 'Select a valid host image format.';
            } else {
                $image->format = $format;
            }
        }
        if (array_key_exists('sourceUrl', $input)) {
            $image->sourceUrl = trim((string) $input['sourceUrl']);
            if ($image->sourceUrl !== '') {
                $this->validateHttpUrl($image->sourceUrl, $errors, 'sourceUrl', 'Enter a valid HTTP or HTTPS image source URL without credentials, query strings or fragments.');
            }
        }
        if (array_key_exists('checksum', $input)) {
            $image->checksum = trim((string) $input['checksum']);
            if ($image->checksum !== '' && (strlen($image->checksum) > 160 || preg_match('/^[A-Za-z0-9._:+-]+$/', $image->checksum) !== 1)) {
                $errors['checksum'] = 'Checksum must be 160 safe characters or fewer.';
            }
        }
        if (array_key_exists('sizeGiB', $input)) {
            $size = (int) $input['sizeGiB'];
            if ($size < 0 || $size > 1048576) {
                $errors['sizeGiB'] = 'Image size must be between 0 and 1048576 GiB.';
            } else {
                $image->sizeGiB = $size;
            }
        }
        if (array_key_exists('description', $input)) {
            $image->description = trim((string) $input['description']);
            if (mb_strlen($image->description) > 1000) {
                $errors['description'] = 'Description must be 1000 characters or fewer.';
            }
        }
        if (array_key_exists('active', $input)) {
            $image->active = (bool) $input['active'];
        }
        if ($image->name !== '') {
            foreach ($this->repo->hostImages() as $existing) {
                if ($existing->id !== $image->id && strcasecmp($existing->name, $image->name) === 0 && strcasecmp($existing->version, $image->version) === 0) {
                    $errors['name'] = 'A host image with this name and version already exists.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $image->updatedBy = $ctx->actorId();
        $image->updatedAt = Dates::now();
        $this->repo->saveHostImage($image);
        $this->publish($ctx, 'host_image.updated', [
            'imageId' => $image->id,
            'imageName' => $image->name,
            'version' => $image->version,
            'format' => $image->format,
            'active' => $image->active,
        ], 'host-image-updated-' . $image->id);
        return $this->hostImageView($ctx, $image);
    }

    /** @return array<string, mixed> */
    public function deleteHostImage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_image');
        $image = $this->findHostImageOrFail($id);
        foreach ($this->repo->hostConfigs() as $config) {
            if ($config->imageId === $image->id) {
                throw HttpException::conflict('Update host configurations before deleting this Skywriter host image.', 'skywriter_host_image_in_use');
            }
        }
        $this->repo->deleteHostImage($image->id);
        $this->publish($ctx, 'host_image.deleted', [
            'imageId' => $image->id,
            'imageName' => $image->name,
            'version' => $image->version,
            'format' => $image->format,
            'active' => false,
        ], 'host-image-deleted-' . $image->id);
        return ['id' => $image->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listHostConfigs(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_host_config');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $clusterId = trim((string) ($filters['clusterId'] ?? ''));
        $hostId = trim((string) ($filters['hostId'] ?? ''));
        $items = [];
        foreach ($this->repo->hostConfigs() as $config) {
            if ($siteId !== '' && (string) $config->siteId !== $siteId) continue;
            if ($clusterId !== '' && (string) $config->clusterId !== $clusterId) continue;
            if ($hostId !== '' && (string) $config->hostId !== $hostId) continue;
            $haystack = strtolower($config->name . ' ' . $config->description . ' ' . $config->networkProfile . ' ' . $config->storageProfile);
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->hostConfigView($ctx, $config);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['search' => $search, 'siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $hostId],
            'permissions' => ['canManageHosts' => SkywriterPolicies::fleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showHostConfig(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadFleet($ctx, 'skywriter_host_config');
        return $this->hostConfigView($ctx, $this->findHostConfigOrFail($id));
    }

    /** @return array<string, mixed> */
    public function createHostConfig(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_config');
        $errors = [];
        $data = [
            'name' => trim((string) ($input['name'] ?? '')),
            'siteId' => trim((string) ($input['siteId'] ?? '')),
            'clusterId' => trim((string) ($input['clusterId'] ?? '')),
            'hostId' => trim((string) ($input['hostId'] ?? '')),
            'imageId' => trim((string) ($input['imageId'] ?? '')),
            'bootMode' => strtolower(trim((string) ($input['bootMode'] ?? 'pxe'))),
            'cpuCores' => max(0, (int) ($input['cpuCores'] ?? 0)),
            'memoryGiB' => max(0, (int) ($input['memoryGiB'] ?? 0)),
            'numaEnabled' => ($input['numaEnabled'] ?? false) === true,
            'networkProfile' => trim((string) ($input['networkProfile'] ?? '')),
            'storageProfile' => trim((string) ($input['storageProfile'] ?? '')),
            'description' => trim((string) ($input['description'] ?? '')),
        ];
        $resolved = $this->validateHostConfigReferences($data, $errors);
        if ($data['name'] !== '') {
            foreach ($this->repo->hostConfigs() as $existing) {
                if (strcasecmp($existing->name, $data['name']) === 0) {
                    $errors['name'] = 'A host configuration with this name already exists.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $actorId = $ctx->actorId();
        $config = new SkywriterHostConfigDTO(
            id: Ids::new('swhc'),
            name: $data['name'],
            siteId: $resolved['siteId'],
            clusterId: $resolved['clusterId'],
            hostId: $resolved['hostId'],
            imageId: $resolved['imageId'],
            bootMode: $data['bootMode'],
            cpuCores: $data['cpuCores'],
            memoryGiB: $data['memoryGiB'],
            numaEnabled: $data['numaEnabled'],
            networkProfile: $data['networkProfile'],
            storageProfile: $data['storageProfile'],
            description: $data['description'],
            createdBy: $actorId,
            updatedBy: $actorId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveHostConfig($config);
        $this->publish($ctx, 'host_config.created', [
            'configId' => $config->id,
            'configName' => $config->name,
            'siteId' => (string) $config->siteId,
            'bootMode' => $config->bootMode,
        ], 'host-config-created-' . $config->id);
        return $this->hostConfigView($ctx, $config);
    }

    /** @return array<string, mixed> */
    public function updateHostConfig(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_config');
        $config = $this->findHostConfigOrFail($id);
        $errors = [];
        $data = [
            'name' => array_key_exists('name', $input) ? trim((string) ($input['name'] ?? '')) : $config->name,
            'siteId' => array_key_exists('siteId', $input) ? trim((string) ($input['siteId'] ?? '')) : (string) ($config->siteId ?? ''),
            'clusterId' => array_key_exists('clusterId', $input) ? trim((string) ($input['clusterId'] ?? '')) : (string) ($config->clusterId ?? ''),
            'hostId' => array_key_exists('hostId', $input) ? trim((string) ($input['hostId'] ?? '')) : (string) ($config->hostId ?? ''),
            'imageId' => array_key_exists('imageId', $input) ? trim((string) ($input['imageId'] ?? '')) : (string) ($config->imageId ?? ''),
            'bootMode' => array_key_exists('bootMode', $input) ? strtolower(trim((string) $input['bootMode'])) : $config->bootMode,
            'cpuCores' => array_key_exists('cpuCores', $input) ? max(0, (int) $input['cpuCores']) : $config->cpuCores,
            'memoryGiB' => array_key_exists('memoryGiB', $input) ? max(0, (int) $input['memoryGiB']) : $config->memoryGiB,
            'numaEnabled' => array_key_exists('numaEnabled', $input) ? $input['numaEnabled'] === true : $config->numaEnabled,
            'networkProfile' => array_key_exists('networkProfile', $input) ? trim((string) $input['networkProfile']) : $config->networkProfile,
            'storageProfile' => array_key_exists('storageProfile', $input) ? trim((string) $input['storageProfile']) : $config->storageProfile,
            'description' => array_key_exists('description', $input) ? trim((string) $input['description']) : $config->description,
        ];
        $resolved = $this->validateHostConfigReferences($data, $errors);
        if ($data['name'] !== '') {
            foreach ($this->repo->hostConfigs() as $existing) {
                if ($existing->id !== $config->id && strcasecmp($existing->name, $data['name']) === 0) {
                    $errors['name'] = 'A host configuration with this name already exists.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $config->name = $data['name'];
        $config->siteId = $resolved['siteId'];
        $config->clusterId = $resolved['clusterId'];
        $config->hostId = $resolved['hostId'];
        $config->imageId = $resolved['imageId'];
        $config->bootMode = $data['bootMode'];
        $config->cpuCores = $data['cpuCores'];
        $config->memoryGiB = $data['memoryGiB'];
        $config->numaEnabled = $data['numaEnabled'];
        $config->networkProfile = $data['networkProfile'];
        $config->storageProfile = $data['storageProfile'];
        $config->description = $data['description'];
        $config->updatedBy = $ctx->actorId();
        $config->updatedAt = Dates::now();
        $this->repo->saveHostConfig($config);
        $this->publish($ctx, 'host_config.updated', [
            'configId' => $config->id,
            'configName' => $config->name,
            'siteId' => (string) $config->siteId,
            'bootMode' => $config->bootMode,
        ], 'host-config-updated-' . $config->id);
        return $this->hostConfigView($ctx, $config);
    }

    /** @return array<string, mixed> */
    public function deleteHostConfig(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_host_config');
        $config = $this->findHostConfigOrFail($id);
        $this->repo->deleteHostConfig($config->id);
        $this->publish($ctx, 'host_config.deleted', [
            'configId' => $config->id,
            'configName' => $config->name,
            'siteId' => (string) $config->siteId,
            'bootMode' => $config->bootMode,
        ], 'host-config-deleted-' . $config->id);
        return ['id' => $config->id, 'deleted' => true];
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
        $host = null;
        if ($resourceType === 'site') {
            if ($siteId === '' || $this->repo->findSite($siteId) === null) {
                $errors['siteId'] = 'Choose an existing Skywriter site.';
            }
        } elseif ($resourceType === 'host') {
            $host = $resourceId !== '' ? $this->repo->findHost($resourceId) : null;
            if ($host === null) {
                $errors['resourceId'] = 'Choose an existing Skywriter host.';
            } elseif ($siteId === '') {
                $siteId = $host->siteId;
            } elseif ($siteId !== $host->siteId) {
                $errors['siteId'] = 'The host belongs to a different Skywriter site.';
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
        $desiredGeneration = max(1, (int) ($input['desiredGeneration'] ?? ($host?->desiredGeneration ?? ($site?->desiredGeneration ?? 1))));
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
            $this->recordObservationProjection($ctx, $observation);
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

    /** @return array<string, mixed> */
    public function ingestProviderCallback(
        string $kind,
        AuthContextDTO $ctx,
        array $payload,
        string $idempotencyKey = '',
        string $correlationId = '',
    ): array {
        $kind = strtolower(trim($kind));
        if (!in_array($kind, ['observed', 'operations', 'usage', 'heartbeat'], true)) {
            throw HttpException::notFound('Unknown Skywriter provider callback.');
        }
        $this->requireEnabled($ctx);
        $action = 'provider.' . $kind;
        if (!$ctx->isAppToken()) {
            throw HttpException::forbidden('A scoped Skywriter provider service token is required for provider callbacks.', 'app_token_required');
        }
        if (!$ctx->isActorless()) {
            throw HttpException::forbidden('Skywriter provider callbacks require an actorless service token.', 'actorless_forbidden');
        }
        if ($ctx->appProvider !== 'skywriter' || $ctx->callingApp !== 'skywriter') {
            throw HttpException::forbidden('The provider callback token audience does not match the Skywriter callback API.', 'app_token_audience', [
                'app' => $ctx->callingApp,
                'provider' => $ctx->appProvider,
                'requiredApp' => 'skywriter',
                'requiredProvider' => 'skywriter',
            ]);
        }
        if ($this->grants !== null) {
            $this->grants->authorize($ctx, 'skywriter', 'skywriter', [$action], $action);
        } elseif (!$ctx->tokenAllows($action)) {
            throw HttpException::forbidden('The provider callback token does not include the required scope.', 'app_token_scope_missing', [
                'app' => 'skywriter',
                'provider' => 'skywriter',
                'missingScopes' => [$action],
            ]);
        }
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw HttpException::validation(['idempotencyKey' => 'Send an X-Idempotency-Key header for Skywriter provider callbacks.']);
        }
        if (strlen($idempotencyKey) > 200 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1) {
            throw HttpException::validation(['idempotencyKey' => 'Idempotency key must be a single line of 200 characters or fewer.']);
        }
        $correlationId = trim($correlationId);
        if ($correlationId === '' || strlen($correlationId) > 120 || preg_match('/[\x00-\x1F\x7F]/', $correlationId) === 1) {
            $correlationId = 'corr_' . bin2hex(random_bytes(8));
        }
        $callbackConfig = is_array($this->config()['callbacks'] ?? null) ? $this->config()['callbacks'] : [];
        $maxPayload = max(1024, min(1_048_576, (int) ($callbackConfig['maxPayloadBytes'] ?? 65536)));
        try {
            $rawJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw HttpException::validation(['payload' => 'The provider callback payload must be valid JSON data.']);
        }
        if (strlen($rawJson) > $maxPayload) {
            throw new HttpException(413, 'payload_too_large', 'The Skywriter provider callback payload exceeds the configured limit.', ['maxBytes' => $maxPayload]);
        }
        $tenantId = $ctx->tenant->id;
        $safePayload = $this->sanitizeCallbackData($payload);
        try {
            $payloadHash = hash('sha256', json_encode($safePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            $payloadHash = hash('sha256', serialize($safePayload));
        }
        $scope = $action;
        $existing = $this->repo->findCallbackReceipt($tenantId, $scope, $idempotencyKey);
        if ($existing !== null) {
            if (!hash_equals((string) ($existing['payloadHash'] ?? ''), $payloadHash)) {
                throw HttpException::conflict('This idempotency key was already used with a different Skywriter provider payload.', 'idempotency_conflict');
            }
            $result = is_array($existing['result'] ?? null) ? $existing['result'] : [];
            $result['idempotentReplay'] = true;
            $result['receiptId'] = (string) ($existing['id'] ?? ($result['receiptId'] ?? ''));
            $result['correlationId'] = $correlationId;
            return $result;
        }
        $now = Dates::now();
        $receiptId = Ids::new('swcb');
        $result = match ($kind) {
            'observed' => $this->applyProviderObservedCallback($ctx, $safePayload),
            'operations' => $this->applyProviderOperationCallback($ctx, $safePayload),
            'usage' => $this->applyProviderUsageCallback($safePayload, $callbackConfig),
            'heartbeat' => $this->applyProviderHeartbeatCallback($safePayload),
            default => throw HttpException::notFound('Unknown Skywriter provider callback.'),
        };
        $result['receiptId'] = $receiptId;
        $result['idempotentReplay'] = false;
        $result['correlationId'] = $correlationId;
        $this->repo->saveCallbackReceipt($tenantId, [
            'id' => $receiptId,
            'scope' => $scope,
            'idempotencyKey' => $idempotencyKey,
            'correlationId' => $correlationId,
            'payloadHash' => $payloadHash,
            'result' => $result,
            'receivedAt' => $now,
            'actorName' => $ctx->actorName(),
            'actorType' => $ctx->actorKind(),
        ], (int) ($callbackConfig['maxReceipts'] ?? 500));
        if ($kind === 'usage') {
            $this->publish($ctx, 'provider.usage_received', [
                'receiptId' => $receiptId,
                'scope' => $scope,
                'recordCount' => (int) ($result['recordCount'] ?? 0),
                'periodStart' => (string) ($result['periodStart'] ?? ''),
                'periodEnd' => (string) ($result['periodEnd'] ?? ''),
            ], 'skywriter-usage-callback-' . $receiptId);
        } elseif ($kind === 'heartbeat') {
            $this->publish($ctx, 'provider.heartbeat', [
                'receiptId' => $receiptId,
                'siteId' => (string) ($result['siteId'] ?? ''),
                'status' => (string) ($result['status'] ?? 'ok'),
                'observedAt' => (string) ($result['observedAt'] ?? $now),
            ], 'skywriter-heartbeat-callback-' . $receiptId);
        }
        return $result;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProviderObservedCallback(AuthContextDTO $ctx, array $payload): array
    {
        $resourceType = $this->optionalString($payload, 'resourceType', 'site');
        if (!in_array($resourceType, $this->resourceTypeIds(), true)) {
            throw HttpException::validation(['resourceType' => 'Select a valid Skywriter resource type.']);
        }
        $resourceId = $this->optionalString($payload, 'resourceId', '');
        if ($resourceType === 'site' && $resourceId === '') {
            $resourceId = $this->optionalString($payload, 'siteId', '');
        }
        if ($resourceId === '' || strlen($resourceId) > 160) {
            throw HttpException::validation(['resourceId' => 'Enter the observed resource identifier.']);
        }
        $siteId = $this->optionalString($payload, 'siteId', $resourceType === 'site' ? $resourceId : '');
        if ($resourceType === 'site' && $this->repo->findSite($resourceId) === null) {
            throw HttpException::validation(['siteId' => 'Choose an existing Skywriter site.']);
        }
        if ($resourceType === 'host') {
            $host = $this->repo->findHost($resourceId);
            if ($host === null) {
                throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter host.']);
            }
            if ($siteId === '') {
                $siteId = $host->siteId;
            } elseif ($siteId !== $host->siteId) {
                throw HttpException::validation(['siteId' => 'The host belongs to a different Skywriter site.']);
            }
        }
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) {
            throw HttpException::validation(['siteId' => 'Choose an existing Skywriter site.']);
        }
        $desiredGeneration = max(0, (int) ($payload['desiredGeneration'] ?? 0));
        $observedGeneration = max(0, (int) ($payload['observedGeneration'] ?? 0));
        $state = $this->optionalString($payload, 'state', 'unknown');
        if (!in_array($state, SkywriterObservationDTO::STATES, true)) {
            throw HttpException::validation(['state' => 'Select a valid observed state.']);
        }
        $providerStatus = $this->optionalString($payload, 'providerStatus', '');
        if (strlen($providerStatus) > 80) {
            throw HttpException::validation(['providerStatus' => 'Provider status must be 80 characters or fewer.']);
        }
        $observed = is_array($payload['observed'] ?? null) ? $this->sanitizeCallbackData($payload['observed']) : [];
        if (strlen((string) json_encode($observed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) {
            throw HttpException::validation(['observed' => 'Observed facts are too large.']);
        }
        $operationId = $this->optionalString($payload, 'operationId', '');
        if ($operationId !== '' && $this->repo->findOperation($ctx->tenant->id, $operationId) === null) {
            throw HttpException::validation(['operationId' => 'Choose an existing Skywriter operation.']);
        }
        $latest = $this->repo->findLatestObservationForResource($ctx->tenant->id, $resourceType, $resourceId);
        if ($latest !== null && $observedGeneration > 0 && $latest->observedGeneration > $observedGeneration) {
            throw HttpException::conflict('The observed projection is older than the latest recorded generation.', 'stale_generation', [
                'latestObservedGeneration' => $latest->observedGeneration,
                'receivedObservedGeneration' => $observedGeneration,
            ]);
        }
        $lastError = $this->optionalString($payload, 'lastError', '');
        if (strlen($lastError) > 500) {
            throw HttpException::validation(['lastError' => 'Last error must be 500 characters or fewer.']);
        }
        $now = Dates::now();
        $expectedObservedAt = $this->optionalString($payload, 'observedAt', $now);
        if (strlen($expectedObservedAt) > 60) {
            $expectedObservedAt = $now;
        }
        $observation = new SkywriterObservationDTO(
            id: Ids::new('swobs'),
            tenantId: $ctx->tenant->id,
            siteId: $siteId,
            resourceType: $resourceType,
            resourceId: $resourceId,
            desiredGeneration: $desiredGeneration,
            observedGeneration: $observedGeneration,
            state: $state,
            providerStatus: $providerStatus,
            observed: $observed,
            lastError: $lastError !== '' ? $lastError : null,
            operationId: $operationId !== '' ? $operationId : null,
            observedAt: $expectedObservedAt,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->recordObservationProjection($ctx, $observation);
        return [
            'accepted' => true,
            'observationId' => $observation->id,
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'siteId' => $siteId,
            'state' => $state,
            'observedGeneration' => $observedGeneration,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProviderOperationCallback(AuthContextDTO $ctx, array $payload): array
    {
        $operationId = $this->optionalString($payload, 'operationId', '');
        if ($operationId === '') {
            throw HttpException::validation(['operationId' => 'Enter the Skywriter operation identifier.']);
        }
        $operation = $this->repo->findOperation($ctx->tenant->id, $operationId);
        if ($operation === null) {
            throw HttpException::notFound('Skywriter operation not found.');
        }
        $status = $this->optionalString($payload, 'status', $this->optionalString($payload, 'providerStatus', ''));
        if (!in_array($status, SkywriterOperationDTO::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Select a valid Skywriter operation status.']);
        }
        $transitions = [
            'queued' => ['queued', 'running', 'succeeded', 'failed', 'cancelled'],
            'running' => ['running', 'succeeded', 'failed', 'cancelled'],
            'succeeded' => ['succeeded'],
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
        ];
        if (!in_array($status, $transitions[$operation->status] ?? [], true)) {
            throw HttpException::conflict('Invalid Skywriter operation status transition.', 'invalid_operation_transition', [
                'from' => $operation->status,
                'to' => $status,
            ]);
        }
        $observedGeneration = $operation->observedGeneration;
        if (array_key_exists('observedGeneration', $payload)) {
            if (!is_int($payload['observedGeneration']) && !(is_string($payload['observedGeneration']) && preg_match('/^\d+$/', $payload['observedGeneration']) === 1)) {
                throw HttpException::validation(['observedGeneration' => 'Observed generation must be a whole number.']);
            }
            $observedGeneration = max(0, (int) $payload['observedGeneration']);
        }
        $resultData = is_array($payload['result'] ?? null) ? $this->sanitizeCallbackData($payload['result']) : [];
        if (strlen((string) json_encode($resultData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) {
            throw HttpException::validation(['result' => 'Operation result is too large.']);
        }
        $error = $this->optionalString($payload, 'error', '');
        if (strlen($error) > 500) {
            throw HttpException::validation(['error' => 'Operation error must be 500 characters or fewer.']);
        }
        $now = Dates::now();
        $operation->status = $status;
        $operation->providerStatus = $this->optionalString($payload, 'providerStatus', $status);
        $operation->observedGeneration = $observedGeneration;
        $operation->result = $resultData;
        $operation->error = $error;
        if ($operation->providerOperationId === '') {
            $operation->providerOperationId = $this->optionalString($payload, 'providerOperationId', '');
        }
        if (in_array($status, ['running', 'succeeded', 'failed', 'cancelled'], true) && ($operation->startedAt === null || $operation->startedAt === '')) {
            $operation->startedAt = $now;
        }
        if (in_array($status, ['succeeded', 'failed', 'cancelled'], true)) {
            $operation->completedAt = $now;
        }
        $operation->updatedAt = $now;
        $this->repo->saveOperation($operation);
        if ($status === 'failed') {
            $this->publish($ctx, 'operation.failed', $this->operationEventPayload($operation), 'operation-failed-' . $operation->id);
        } elseif ($status === 'succeeded') {
            $this->publish($ctx, 'operation.succeeded', $this->operationEventPayload($operation), 'operation-succeeded-' . $operation->id);
        } elseif ($status === 'cancelled') {
            $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-cancelled-' . $operation->id);
        }
        return [
            'accepted' => true,
            'operationId' => $operation->id,
            'status' => $operation->status,
            'observedGeneration' => $operation->observedGeneration,
        ];
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $callbackConfig @return array<string, mixed> */
    private function applyProviderUsageCallback(array $payload, array $callbackConfig): array
    {
        if (!array_key_exists('records', $payload) || !is_array($payload['records'])) {
            throw HttpException::validation(['records' => 'Provide a records list from the Skywriter usage worker.']);
        }
        $records = array_values($payload['records']);
        $maxRecords = max(1, min(500, (int) ($callbackConfig['usageMaxRecords'] ?? 200)));
        if (count($records) > $maxRecords) {
            throw HttpException::validation(['records' => 'At most ' . $maxRecords . ' usage records are accepted per callback.']);
        }
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw HttpException::validation(['records' => 'Usage record at index ' . $index . ' must be an object.']);
            }
        }
        $periodStart = $this->optionalString($payload, 'periodStart', '');
        $periodEnd = $this->optionalString($payload, 'periodEnd', '');
        foreach (['periodStart' => $periodStart, 'periodEnd' => $periodEnd] as $field => $value) {
            if (strlen($value) > 60) {
                throw HttpException::validation([$field => 'Period timestamp must be 60 characters or fewer.']);
            }
        }
        $safeRecords = array_map(fn (array $record): array => $this->sanitizeCallbackData($record), $records);
        if (strlen((string) json_encode($safeRecords, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 32768) {
            throw HttpException::validation(['records' => 'Usage records payload is too large.']);
        }
        return [
            'accepted' => true,
            'recordCount' => count($records),
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProviderHeartbeatCallback(array $payload): array
    {
        $siteId = $this->optionalString($payload, 'siteId', '');
        if (strlen($siteId) > 160) {
            throw HttpException::validation(['siteId' => 'Site identifier must be 160 characters or fewer.']);
        }
        $status = $this->optionalString($payload, 'status', 'ok');
        if (strlen($status) > 80) {
            throw HttpException::validation(['status' => 'Heartbeat status must be 80 characters or fewer.']);
        }
        $observedAt = $this->optionalString($payload, 'observedAt', Dates::now());
        if (strlen($observedAt) > 60) {
            throw HttpException::validation(['observedAt' => 'Heartbeat timestamp must be 60 characters or fewer.']);
        }
        $details = is_array($payload['details'] ?? null) ? $this->sanitizeCallbackData($payload['details']) : [];
        if (strlen((string) json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 8192) {
            throw HttpException::validation(['details' => 'Heartbeat details are too large.']);
        }
        return [
            'accepted' => true,
            'siteId' => $siteId,
            'status' => $status,
            'observedAt' => $observedAt,
            'serverTime' => Dates::now(),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function optionalString(array $payload, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return $default;
        }
        if (!is_scalar($payload[$key])) {
            throw HttpException::validation([$key => 'Value must be a string.']);
        }
        return trim((string) $payload[$key]);
    }

    /**
     * Sanitize provider callback data while preserving list shapes (usage
     * records, observed arrays). Secret/internal keys are dropped with the
     * same rules as domain-event payloads; bounded depth and string length.
     *
     * @param array<string|int, mixed> $value
     * @return array<string|int, mixed>
     */
    private function sanitizeCallbackData(array $value, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $probe = DomainEventSanitizer::sanitizePayload([$key => 'x']);
                if (!array_key_exists($key, $probe)) {
                    continue;
                }
            }
            if (is_array($entry)) {
                $clean = $this->sanitizeCallbackData($entry, $depth + 1);
            } elseif (is_string($entry)) {
                $clean = mb_strlen($entry) > 500 ? mb_substr($entry, 0, 500) : $entry;
            } elseif (is_bool($entry) || is_int($entry) || is_float($entry) || $entry === null) {
                $clean = $entry;
            } else {
                $clean = null;
            }
            $out[$key] = $clean;
        }
        return array_is_list($value) ? array_values($out) : $out;
    }

    private function recordObservationProjection(AuthContextDTO $ctx, SkywriterObservationDTO $observation): void
    {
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
                $site->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveSite($site);
            }
        } elseif ($observation->resourceType === 'host') {
            $host = $this->repo->findHost($observation->resourceId);
            if ($host !== null) {
                if (in_array($observation->state, SkywriterKvmHostDTO::OBSERVED_STATES, true)) {
                    $host->observedState = $observation->state;
                }
                $host->providerStatus = $observation->providerStatus;
                $host->observedGeneration = $observation->observedGeneration;
                $host->lastObservedAt = $observation->observedAt;
                $host->lastError = $observation->lastError;
                $host->observed = $observation->observed;
                $host->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveHost($host);
            }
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

    /** @return array<string, mixed> */
    private function performHostAction(AuthContextDTO $ctx, SkywriterKvmHostDTO $host, string $operationType, string $targetState, array $input, ?string $gateKey): array
    {
        $approvalRef = trim((string) ($input['approvalRef'] ?? ''));
        if ($gateKey !== null) {
            $gates = $this->config()['hostGates'] ?? [];
            $gate = is_array($gates[$gateKey] ?? null) ? $gates[$gateKey] : [];
            if (($gate['requireApproval'] ?? false) === true && $approvalRef === '') {
                throw HttpException::conflict('Approval is required before this Skywriter host action.', 'approval_required', [
                    'gate' => $gateKey,
                    'hostId' => $host->id,
                    'operationType' => $operationType,
                ]);
            }
        }
        $previousState = $host->state;
        $host->state = $targetState;
        $host->desiredGeneration++;
        $host->providerStatus = 'pending';
        $host->lastError = null;
        $host->updatedBy = $ctx->actorId();
        $host->updatedAt = Dates::now();
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.transitioned', [
            'hostId' => $host->id,
            'hostName' => $host->name,
            'siteId' => $host->siteId,
            'previousState' => $previousState,
            'state' => $host->state,
            'operationType' => $operationType,
            'approvalRef' => $approvalRef,
            'desiredGeneration' => $host->desiredGeneration,
            'observedGeneration' => $host->observedGeneration,
        ], 'host-transitioned-' . $host->id . '-g' . $host->desiredGeneration);
        $this->syncHostDesired($ctx, $host);
        $operationInput = $this->hostOperationInput($host);
        if ($operationType === 'host.reimage') {
            $imageId = trim((string) ($input['imageId'] ?? ''));
            if ($imageId !== '') {
                $operationInput['imageId'] = $imageId;
            }
            $operationInput['desiredState'] = $targetState;
        }
        if ($approvalRef !== '') {
            $operationInput['approvalRef'] = $approvalRef;
        }
        $operation = $this->recordOperation($ctx, [
            'type' => $operationType,
            'siteId' => $host->siteId,
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration,
            'idempotencyKey' => $operationType . '-' . $host->id . '-g' . $host->desiredGeneration,
            'input' => $operationInput,
            'approvalRef' => $approvalRef,
        ], false);
        $fresh = $this->repo->findHost($host->id) ?? $host;
        return $this->hostView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    private function hostOperationInput(SkywriterKvmHostDTO $host): array
    {
        $input = [
            'hostName' => $host->name,
            'hostname' => $host->hostname,
            'siteId' => $host->siteId,
            'desiredState' => $host->state,
            'cpuCores' => $host->cpuCores,
            'memoryGiB' => $host->memoryGiB,
        ];
        if ($host->ilaRef !== null) {
            $input['ilaRefId'] = (string) ($host->ilaRef['id'] ?? '');
        }
        return $input;
    }

    private function syncHostDesired(AuthContextDTO $ctx, SkywriterKvmHostDTO $host): void
    {
        try {
            $this->providerFor($ctx)->syncDesired([
                'tenantId' => $ctx->tenant->id,
                'siteId' => $host->siteId,
                'hostId' => $host->id,
                'desiredGeneration' => $host->desiredGeneration,
                'host' => $host->toArray(),
            ]);
        } catch (\Throwable) {
            // Desired intent is already persisted; provider callbacks surface reconciliation errors.
        }
    }

    /** @return array<string, mixed> */
    private function hostEventPayload(SkywriterKvmHostDTO $host): array
    {
        return [
            'hostId' => $host->id,
            'hostName' => $host->name,
            'siteId' => $host->siteId,
            'clusterId' => $host->clusterId ?? '',
            'state' => $host->state,
            'observedState' => $host->observedState,
            'desiredGeneration' => $host->desiredGeneration,
            'observedGeneration' => $host->observedGeneration,
        ];
    }

    /** @param array<string, mixed> $errors */
    private function validateFleetName(string $name, array &$errors, string $field): void
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors[$field] = 'Display name must be between 2 and 120 characters.';
        }
    }

    /** @param array<string, mixed> $errors */
    private function validateHttpUrl(string $url, array &$errors, string $field, string $message): void
    {
        if (strlen($url) > 500) {
            $errors[$field] = $message;
            return;
        }
        $parts = @parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            $errors[$field] = $message;
            return;
        }
        if (!in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            $errors[$field] = $message;
            return;
        }
        if (preg_match('/[\x00-\x1F\x7F\s]/', $url) === 1) {
            $errors[$field] = $message;
        }
    }

    /**
     * Validate and normalize the nullable KVM host ILA pointer. The pointer
     * only stores the external record id and optional display/deep-link cache;
     * credentials, extra fields and secret-bearing URLs are rejected.
     *
     * @param array<string, mixed> $errors
     * @return array<string, string>|null
     */
    private function normalizeIlaRef(mixed $raw, array &$errors): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_array($raw)) {
            $errors['ilaRef'] = 'ILA pointer must be an object with an id and optional url and label.';
            return null;
        }
        $allowed = ['id', 'url', 'label', 'lastResolvedAt'];
        foreach (array_keys($raw) as $key) {
            if (!in_array((string) $key, $allowed, true)) {
                $errors['ilaRef'] = 'ILA pointer supports only id, url, label and lastResolvedAt.';
                return null;
            }
        }
        $id = isset($raw['id']) && is_scalar($raw['id']) ? trim((string) $raw['id']) : '';
        $url = isset($raw['url']) && is_scalar($raw['url']) ? trim((string) $raw['url']) : '';
        $label = isset($raw['label']) && is_scalar($raw['label']) ? trim((string) $raw['label']) : '';
        $lastResolvedAt = isset($raw['lastResolvedAt']) && is_scalar($raw['lastResolvedAt']) ? trim((string) $raw['lastResolvedAt']) : '';
        if ($id === '' && $url === '' && $label === '' && $lastResolvedAt === '') {
            return null;
        }
        if ($id === '') {
            $errors['ilaRef'] = 'Enter the external ILA record ID or clear the ILA pointer.';
            return null;
        }
        if (strlen($id) > 160 || preg_match('/^[A-Za-z0-9._:\/-]+$/', $id) !== 1) {
            $errors['ilaRef'] = 'ILA pointer ID must be 1 to 160 safe characters (letters, numbers, ., _, :, / or -).';
        }
        if ($url !== '') {
            $this->validateHttpUrl($url, $errors, 'ilaRefUrl', 'ILA pointer URL must be an HTTP or HTTPS link of 500 characters or fewer without credentials, query strings or fragments.');
        }
        if (mb_strlen($label) > 160) {
            $errors['ilaRefLabel'] = 'ILA pointer label must be 160 characters or fewer.';
        }
        if ($lastResolvedAt !== '') {
            $iso = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})?)?$/';
            if (strlen($lastResolvedAt) > 60 || preg_match($iso, $lastResolvedAt) !== 1 || strtotime($lastResolvedAt) === false) {
                $errors['ilaRefLastResolvedAt'] = 'ILA pointer resolution time must be a valid ISO timestamp.';
            }
        }
        if ($errors !== []) {
            return null;
        }
        $out = ['id' => $id];
        if ($url !== '') $out['url'] = $url;
        if ($label !== '') $out['label'] = $label;
        if ($lastResolvedAt !== '') $out['lastResolvedAt'] = $lastResolvedAt;
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $errors
     * @return array{siteId:?string,clusterId:?string,hostId:?string,imageId:?string}
     */
    private function validateHostConfigReferences(array $data, array &$errors): array
    {
        $name = (string) $data['name'];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Display name must be between 2 and 120 characters.';
        }
        if (!in_array((string) $data['bootMode'], SkywriterHostConfigDTO::BOOT_MODES, true)) {
            $errors['bootMode'] = 'Select a valid host boot mode.';
        }
        if ((int) $data['cpuCores'] < 0 || (int) $data['cpuCores'] > 4096) {
            $errors['cpuCores'] = 'CPU cores must be between 0 and 4096.';
        }
        if ((int) $data['memoryGiB'] < 0 || (int) $data['memoryGiB'] > 1048576) {
            $errors['memoryGiB'] = 'Memory must be between 0 and 1048576 GiB.';
        }
        if (mb_strlen((string) $data['networkProfile']) > 120) {
            $errors['networkProfile'] = 'Network profile must be 120 characters or fewer.';
        }
        if (mb_strlen((string) $data['storageProfile']) > 120) {
            $errors['storageProfile'] = 'Storage profile must be 120 characters or fewer.';
        }
        if (mb_strlen((string) $data['description']) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        $siteId = (string) $data['siteId'] !== '' ? (string) $data['siteId'] : null;
        $clusterId = (string) $data['clusterId'] !== '' ? (string) $data['clusterId'] : null;
        $hostId = (string) $data['hostId'] !== '' ? (string) $data['hostId'] : null;
        $imageId = (string) $data['imageId'] !== '' ? (string) $data['imageId'] : null;
        if ($imageId !== null && $this->repo->findHostImage($imageId) === null) {
            $errors['imageId'] = 'Choose an existing Skywriter host image.';
            $imageId = null;
        }
        $host = null;
        if ($hostId !== null) {
            $host = $this->repo->findHost($hostId);
            if ($host === null) {
                $errors['hostId'] = 'Choose an existing Skywriter host.';
                $hostId = null;
            } else {
                if ($siteId === null) $siteId = $host->siteId;
                elseif ($siteId !== $host->siteId) $errors['siteId'] = 'The host belongs to a different Skywriter site.';
                if ($clusterId === null && $host->clusterId !== null) $clusterId = $host->clusterId;
            }
        }
        $cluster = null;
        if ($clusterId !== null) {
            $cluster = $this->repo->findCluster($clusterId);
            if ($cluster === null) {
                $errors['clusterId'] = 'Choose an existing Skywriter cluster.';
                $clusterId = null;
            } else {
                if ($siteId === null) $siteId = $cluster->siteId;
                elseif ($siteId !== $cluster->siteId) $errors['clusterId'] = 'The cluster belongs to a different Skywriter site.';
            }
        }
        if ($host !== null && $cluster !== null && $host->clusterId !== null && $host->clusterId !== $cluster->id) {
            $errors['clusterId'] = 'The selected host belongs to a different Skywriter cluster.';
        }
        if ($siteId !== null && $this->repo->findSite($siteId) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
            $siteId = null;
        }
        return ['siteId' => $siteId, 'clusterId' => $clusterId, 'hostId' => $hostId, 'imageId' => $imageId];
    }

    private function findClusterOrFail(string $id): SkywriterClusterDTO
    {
        $cluster = $this->repo->findCluster(trim($id));
        if ($cluster === null) {
            throw HttpException::notFound('Skywriter cluster not found.');
        }
        return $cluster;
    }

    private function findHostOrFail(string $id): SkywriterKvmHostDTO
    {
        $host = $this->repo->findHost(trim($id));
        if ($host === null) {
            throw HttpException::notFound('Skywriter host not found.');
        }
        return $host;
    }

    private function findHostImageOrFail(string $id): SkywriterHostImageDTO
    {
        $image = $this->repo->findHostImage(trim($id));
        if ($image === null) {
            throw HttpException::notFound('Skywriter host image not found.');
        }
        return $image;
    }

    private function findHostConfigOrFail(string $id): SkywriterHostConfigDTO
    {
        $config = $this->repo->findHostConfig(trim($id));
        if ($config === null) {
            throw HttpException::notFound('Skywriter host configuration not found.');
        }
        return $config;
    }

    /** @return array<string, mixed> */
    private function clusterView(AuthContextDTO $ctx, SkywriterClusterDTO $cluster): array
    {
        $raw = $cluster->toArray();
        $raw['siteName'] = $this->repo->findSite($cluster->siteId)?->name ?? '';
        $raw['statusLabel'] = $this->labelFor('clusterStatuses', $cluster->status);
        $raw['hostCount'] = count(array_filter($this->repo->hosts(), static fn (SkywriterKvmHostDTO $host): bool => $host->clusterId === $cluster->id));
        $access = $this->authorization->accessMap($ctx, 'skywriter_cluster', SkywriterPolicies::fleetObject($cluster->toArray()));
        $raw['access'] = $access;
        if (!SkywriterPolicies::fleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function hostView(AuthContextDTO $ctx, SkywriterKvmHostDTO $host): array
    {
        $raw = $host->toArray();
        $raw['siteName'] = $this->repo->findSite($host->siteId)?->name ?? '';
        $raw['clusterName'] = $host->clusterId !== null ? ($this->repo->findCluster($host->clusterId)?->name ?? '') : '';
        $raw['stateLabel'] = $this->labelFor('hostStates', $host->state);
        $raw['observedStateLabel'] = $this->labelFor('hostStates', $host->observedState);
        $raw['hasDrift'] = $host->state !== $host->observedState || $host->observedGeneration < $host->desiredGeneration;
        $mutable = SkywriterPolicies::fleetMutable($ctx);
        $transitions = $this->config()['hostTransitions'] ?? [];
        $raw['availableTransitions'] = $mutable && is_array($transitions[$host->state] ?? null) ? array_values($transitions[$host->state]) : [];
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_kvm_host', SkywriterPolicies::fleetObject($host->toArray()));
        if (!$mutable) {
            unset($raw['ilaRef'], $raw['observed'], $raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['ilaRef', 'observed', 'createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function hostImageView(AuthContextDTO $ctx, SkywriterHostImageDTO $image): array
    {
        $raw = $image->toArray();
        $raw['formatLabel'] = $this->labelFor('hostImageFormats', $image->format);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_host_image', [
            'id' => $image->id, 'scope' => 'platform', 'state' => $image->active ? 'active' : 'inactive',
        ]);
        if (!SkywriterPolicies::fleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function hostConfigView(AuthContextDTO $ctx, SkywriterHostConfigDTO $config): array
    {
        $raw = $config->toArray();
        $raw['siteName'] = $config->siteId !== null ? ($this->repo->findSite($config->siteId)?->name ?? '') : '';
        $raw['clusterName'] = $config->clusterId !== null ? ($this->repo->findCluster($config->clusterId)?->name ?? '') : '';
        $raw['hostName'] = $config->hostId !== null ? ($this->repo->findHost($config->hostId)?->name ?? '') : '';
        $raw['imageName'] = $config->imageId !== null ? ($this->repo->findHostImage($config->imageId)?->name ?? '') : '';
        $raw['bootModeLabel'] = $this->labelFor('hostBootModes', $config->bootMode);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_host_config', SkywriterPolicies::fleetObject([
            'id' => $config->id, 'siteId' => (string) ($config->siteId ?? ''), 'state' => $config->bootMode,
        ]));
        if (!SkywriterPolicies::fleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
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
