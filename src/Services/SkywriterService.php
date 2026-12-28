<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterClusterDTO;
use TinyTickets\Dto\SkywriterConsoleSessionDTO;
use TinyTickets\Dto\SkywriterControlPlaneDTO;
use TinyTickets\Dto\SkywriterFabricProfileDTO;
use TinyTickets\Dto\SkywriterHostConfigDTO;
use TinyTickets\Dto\SkywriterHostImageDTO;
use TinyTickets\Dto\SkywriterIpAllocationDTO;
use TinyTickets\Dto\SkywriterIsoDTO;
use TinyTickets\Dto\SkywriterGuestImageDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
use TinyTickets\Dto\SkywriterLeaseDTO;
use TinyTickets\Dto\SkywriterNetworkAclDTO;
use TinyTickets\Dto\SkywriterNetworkDTO;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterPlanDTO;
use TinyTickets\Dto\SkywriterPlanStepDTO;
use TinyTickets\Dto\SkywriterQuotaDTO;
use TinyTickets\Dto\SkywriterSecretRefDTO;
use TinyTickets\Dto\SkywriterSiteDTO;
use TinyTickets\Dto\SkywriterSnapshotDTO;
use TinyTickets\Dto\SkywriterStorageClusterDTO;
use TinyTickets\Dto\SkywriterStoragePoolDTO;
use TinyTickets\Dto\SkywriterSubnetDTO;
use TinyTickets\Dto\SkywriterTemplateDTO;
use TinyTickets\Dto\SkywriterUsageRecordDTO;
use TinyTickets\Dto\SkywriterUsageRollupDTO;
use TinyTickets\Dto\SkywriterVirtualMachineDTO;
use TinyTickets\Dto\SkywriterVmPoolDTO;
use TinyTickets\Dto\SkywriterVmSpecDTO;
use TinyTickets\Dto\SkywriterVolumeDTO;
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
        private readonly ?ApprovalService $approvals = null,
        private readonly ?\Closure $projectExists = null,
        private readonly ?\Closure $assetRepositoryProvider = null,
    ) {
    }

    private ?SkywriterPlanService $plans = null;
    private ?SkywriterSiteCellService $siteCells = null;
    private ?SkywriterControlPlaneService $controlPlaneService = null;
    private ?SkywriterHealingService $healing = null;
    private ?SkywriterObservabilityService $observability = null;
    private ?SkywriterIdentityService $identity = null;
    private ?SkywriterCmdbCorrelationService $cmdb = null;

    public function setPlanService(SkywriterPlanService $plans): void
    {
        $this->plans = $plans;
    }

    public function planService(): ?SkywriterPlanService
    {
        return $this->plans;
    }

    public function setSiteCellService(SkywriterSiteCellService $siteCells): void
    {
        $this->siteCells = $siteCells;
    }

    public function setControlPlaneService(SkywriterControlPlaneService $controlPlaneService): void
    {
        $this->controlPlaneService = $controlPlaneService;
    }

    public function setHealingService(SkywriterHealingService $healing): void
    {
        $this->healing = $healing;
    }

    public function setObservabilityService(SkywriterObservabilityService $observability): void
    {
        $this->observability = $observability;
    }

    public function setIdentityService(SkywriterIdentityService $identity): void
    {
        $this->identity = $identity;
    }

    public function setCmdbCorrelationService(SkywriterCmdbCorrelationService $cmdb): void
    {
        $this->cmdb = $cmdb;
    }

    public function providerClient(AuthContextDTO $ctx): SkywriterProviderInterface
    {
        return $this->providerFor($ctx);
    }

    /** @return array<string, mixed> */
    public function settingsValues(AuthContextDTO $ctx): array
    {
        return $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
    }

    public function controlPlaneSnapshot(AuthContextDTO $ctx): SkywriterControlPlaneDTO
    {
        $settings = $this->settingsValues($ctx);
        $record = $this->repo->controlPlane();
        if ($record !== null) {
            return $record;
        }
        return SkywriterControlPlaneService::defaultRecord($settings);
    }

    /** @return array{leaderEpoch:int,fencingToken:string} */
    public function leaderContext(AuthContextDTO $ctx): array
    {
        $controlPlane = $this->controlPlaneSnapshot($ctx);
        return ['leaderEpoch' => $controlPlane->leaderEpoch, 'fencingToken' => $controlPlane->fencingToken];
    }

    public function assertControlPlaneAvailable(AuthContextDTO $ctx): void
    {
        $controlPlane = $this->controlPlaneSnapshot($ctx);
        $reason = SkywriterControlPlaneService::writeBlockReason($controlPlane);
        if ($reason === '') {
            return;
        }
        if ($reason === 'fenced') {
            throw HttpException::conflict('The Skywriter control plane is fenced; writes, leases and callbacks are blocked.', 'control_plane_fenced', [
                'readiness' => $controlPlane->readiness,
                'leaderEpoch' => $controlPlane->leaderEpoch,
                'fencingReason' => $controlPlane->fencingReason,
            ]);
        }
        throw HttpException::conflict('The Skywriter control plane is not ready for writes, leases or callbacks.', 'control_plane_not_ready', [
            'readiness' => $controlPlane->readiness,
            'quorumStatus' => $controlPlane->quorumStatus,
            'leaderEpoch' => $controlPlane->leaderEpoch,
        ]);
    }

    /** @return array<string, mixed> */
    public function controlPlaneView(AuthContextDTO $ctx): array
    {
        if ($this->controlPlaneService === null) {
            $this->controlPlaneService = new SkywriterControlPlaneService(
                $this->repo,
                $this,
                $this->config,
                $this->plugins,
                $this->authorization,
                $this->domainEvents,
                $this->readOnly
            );
        }
        return $this->controlPlaneService->view($ctx);
    }

    private function assetRepository(): ?object
    {
        if ($this->assetRepositoryProvider === null) {
            return null;
        }
        $repo = ($this->assetRepositoryProvider)();
        return is_object($repo) && method_exists($repo, 'find') && method_exists($repo, 'save') ? $repo : null;
    }

    /** @param array<string, string> $errors */
    private function validateCiReference(AuthContextDTO $ctx, string $ciId, array &$errors, string $field = 'ciId'): void
    {
        if ($ciId === '') {
            return;
        }
        if (strlen($ciId) > 80 || preg_match('/^[A-Za-z0-9._:-]+$/', $ciId) !== 1) {
            $errors[$field] = 'Enter a valid Skywriter-linked configuration item identifier.';
            return;
        }
        $repo = $this->assetRepository();
        if ($repo !== null && $repo->find($ctx->tenant->id, $ciId) === null) {
            $errors[$field] = 'Choose an existing configuration item in this tenant.';
        }
    }

    /** @param array<string, mixed> $placement */
    private function syncLinkedCiPlacement(AuthContextDTO $ctx, ?string $ciId, string $resourceType, string $resourceId, array $placement): void
    {
        if ($this->cmdb !== null) {
            try {
                $this->cmdb->syncResource($ctx, $resourceType, $resourceId, (string) ($placement['provenance'] ?? 'skywriter'), $ciId, $placement);
            } catch (\Throwable) {
                // CMDB correlation is a projection; lifecycle operations stay authoritative.
            }
            return;
        }
        if ($ciId === null || trim($ciId) === '') {
            return;
        }
        $repo = $this->assetRepository();
        if ($repo === null) {
            return;
        }
        $asset = $repo->find($ctx->tenant->id, trim($ciId));
        if ($asset === null) {
            return;
        }
        $customFields = is_array($asset->customFields ?? null) ? $asset->customFields : [];
        $existing = is_array($customFields['skywriter'] ?? null) ? $customFields['skywriter'] : [];
        $customFields['skywriter'] = array_replace($existing, [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'tenantId' => $ctx->tenant->id,
            'siteId' => (string) ($placement['siteId'] ?? ''),
            'clusterId' => (string) ($placement['clusterId'] ?? ''),
            'hostId' => (string) ($placement['hostId'] ?? ''),
            'status' => (string) ($placement['status'] ?? 'observed'),
            'provenance' => (string) ($placement['provenance'] ?? 'skywriter'),
            'observedAt' => Dates::now(),
        ]);
        $asset->customFields = $customFields;
        $asset->updatedAt = Dates::now();
        $repo->save($asset);
    }

    private function syncCmdbVm(AuthContextDTO $ctx, SkywriterVirtualMachineDTO $vm, string $provenance, bool $allowAutoCreate = false, array $placement = []): void
    {
        if ($this->cmdb === null || $this->readOnly) return;
        try {
            $this->cmdb->syncVirtualMachine($ctx, $vm, $provenance, $allowAutoCreate, null, $placement);
        } catch (\Throwable) {
            // CMDB projection failures never break VM lifecycle/API responses.
        }
    }

    private function syncCmdbHost(AuthContextDTO $ctx, SkywriterKvmHostDTO $host, string $provenance, array $placement = []): void
    {
        if ($this->cmdb === null || $this->readOnly) return;
        try {
            $this->cmdb->syncHost($ctx, $host, $provenance, null, $placement);
        } catch (\Throwable) {
            // CMDB projection failures never break host lifecycle/API responses.
        }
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
            'guestImageScopes' => $this->config()['guestImageScopes'] ?? [],
            'guestImageDistros' => $this->config()['guestImageDistros'] ?? [],
            'guestImageArchitectures' => $this->config()['guestImageArchitectures'] ?? [],
            'guestImageFormats' => $this->config()['guestImageFormats'] ?? [],
            'guestImageFirmwares' => $this->config()['guestImageFirmwares'] ?? [],
            'guestImageSourceTypes' => $this->config()['guestImageSourceTypes'] ?? [],
            'guestImageProvisioningModes' => $this->config()['guestImageProvisioningModes'] ?? [],
            'guestImageStatuses' => $this->config()['guestImageStatuses'] ?? [],
            'guestImageLimits' => $this->config()['guestImageLimits'] ?? [],
            'ilaRefLimits' => $this->config()['ilaRef'] ?? [],
            'storageBackends' => $this->config()['storageBackends'] ?? [],
            'storageDeviceClasses' => $this->config()['storageDeviceClasses'] ?? [],
            'storageStatuses' => $this->config()['storageStatuses'] ?? [],
            'volumeStatuses' => $this->config()['volumeStatuses'] ?? [],
            'snapshotStatuses' => $this->config()['snapshotStatuses'] ?? [],
            'quotaStatuses' => $this->config()['quotaStatuses'] ?? [],
            'quotaResourceTypes' => $this->config()['quotaResourceTypes'] ?? [],
            'networkStatuses' => $this->config()['networkStatuses'] ?? [],
            'fabricProviders' => $this->config()['fabricProviders'] ?? [],
            'aclDirections' => $this->config()['aclDirections'] ?? [],
            'aclActions' => $this->config()['aclActions'] ?? [],
            'aclProtocols' => $this->config()['aclProtocols'] ?? [],
            'ipAllocationStatuses' => $this->config()['ipAllocationStatuses'] ?? [],
            'vmFirmware' => $this->config()['vmFirmware'] ?? [],
            'vmDiskBuses' => $this->config()['vmDiskBuses'] ?? [],
            'vmNicModels' => $this->config()['vmNicModels'] ?? [],
            'vmBootDevices' => $this->config()['vmBootDevices'] ?? [],
            'vmPoolStatuses' => $this->config()['vmPoolStatuses'] ?? [],
            'templateStatuses' => $this->config()['templateStatuses'] ?? [],
            'consoleProtocols' => $this->config()['consoleProtocols'] ?? [],
            'secretProviders' => $this->config()['secretProviders'] ?? [],
            'secretPurposes' => $this->config()['secretPurposes'] ?? [],
            'secretScopes' => $this->config()['secretScopes'] ?? [],
            'secretRefLimits' => $this->config()['secretRefLimits'] ?? [],
            'vmStates' => $this->config()['vmStates'] ?? [],
            'metrics' => $this->config()['metrics'] ?? [],
            'usageResourceTypes' => $this->config()['usageResourceTypes'] ?? [],
            'usageSources' => $this->config()['usageSources'] ?? [],
            'usageLimits' => $this->config()['usageLimits'] ?? [],
            'quotaWarningPercent' => $this->config()['quotaWarningPercent'] ?? 80,
            'billingModes' => $this->config()['billingModes'] ?? [],
            'billingRateCardScopes' => $this->config()['billingRateCardScopes'] ?? [],
            'billingPricingUnits' => $this->config()['billingPricingUnits'] ?? [],
            'billingCadences' => $this->config()['billingCadences'] ?? [],
            'billingResourceClasses' => $this->config()['billingResourceClasses'] ?? [],
            'billingAccountStatuses' => $this->config()['billingAccountStatuses'] ?? [],
            'billingStatementCadences' => $this->config()['billingStatementCadences'] ?? [],
            'billingRateCardApprovalStates' => $this->config()['billingRateCardApprovalStates'] ?? [],
            'billingInvoiceStatuses' => $this->config()['billingInvoiceStatuses'] ?? [],
            'billingLimits' => $this->config()['billingLimits'] ?? [],
            'billingGates' => $this->config()['billingGates'] ?? [],
            'billingShowbackGroupings' => $this->config()['billingShowbackGroupings'] ?? [],
            'billingAccounts' => [],
            'providerContract' => [
                'apiVersion' => SkywriterProviderContract::API_VERSION,
                'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
                'features' => SkywriterProviderContract::FEATURES,
            ],
            'providerFeatures' => $this->config()['providerFeatures'] ?? [],
            'planTypes' => $this->config()['planTypes'] ?? [],
            'plans' => $this->config()['plans'] ?? [],
            'planStates' => $this->config()['planStates'] ?? [],
            'siteCells' => $this->config()['siteCells'] ?? [],
            'siteCellTransitions' => $this->config()['siteCellTransitions'] ?? [],
            'siteCellRoles' => $this->config()['siteCellRoles'] ?? [],
            'siteCellProtocols' => $this->config()['siteCellProtocols'] ?? [],
            'siteCellAutonomyModes' => $this->config()['siteCellAutonomyModes'] ?? [],
            'siteCellSharedScopes' => $this->config()['siteCellSharedScopes'] ?? [],
            'siteCellSnapshotAlgorithms' => $this->config()['siteCellSnapshotAlgorithms'] ?? [],
            'haModes' => $this->config()['haModes'] ?? [],
            'controlPlaneNodeRoles' => $this->config()['controlPlaneNodeRoles'] ?? [],
            'controlPlaneNodeStates' => $this->config()['controlPlaneNodeStates'] ?? [],
            'controlPlaneReadinessStates' => $this->config()['controlPlaneReadinessStates'] ?? [],
            'fencingReasons' => $this->config()['fencingReasons'] ?? [],
            'controlPlane' => $this->config()['controlPlane'] ?? [],
            'migrationModes' => $this->config()['migrationModes'] ?? [],
            'migrationStates' => $this->config()['migrationStates'] ?? [],
            'hostDrainStates' => $this->config()['hostDrainStates'] ?? [],
            'drainPolicies' => $this->config()['drainPolicies'] ?? [],
            'maintenanceReasons' => $this->config()['maintenanceReasons'] ?? [],
            'hostMaintenance' => $this->config()['hostMaintenance'] ?? [],
            'planStepStates' => $this->config()['planStepStates'] ?? [],
            'planStepKinds' => $this->config()['planStepKinds'] ?? [],
            'siteCellStates' => $this->config()['siteCellStates'] ?? [],
            'leaderStates' => $this->config()['leaderStates'] ?? [],
            'fencingStates' => $this->config()['fencingStates'] ?? [],
            'maintenanceWindowModes' => $this->config()['maintenanceWindowModes'] ?? [],
            'upgradeStrategies' => $this->config()['upgradeStrategies'] ?? [],
            'selfHealingModes' => $this->config()['selfHealingModes'] ?? [],
            'healingScopes' => $this->config()['healingScopes'] ?? [],
            'healingResourceTypes' => $this->config()['healingResourceTypes'] ?? [],
            'healingTriggers' => $this->config()['healingTriggers'] ?? [],
            'healingActions' => $this->config()['healingActions'] ?? [],
            'healingActionStatuses' => $this->config()['healingActionStatuses'] ?? [],
            'healingEscalationTargets' => $this->config()['healingEscalationTargets'] ?? [],
            'healing' => $this->config()['healing'] ?? [],
            'rolloutScopes' => $this->config()['rolloutScopes'] ?? [],
            'rolloutOrderings' => $this->config()['rolloutOrderings'] ?? [],
            'rolloutStatuses' => $this->config()['rolloutStatuses'] ?? [],
            'rollouts' => $this->config()['rollouts'] ?? [],
            'backupPolicyScopes' => $this->config()['backupPolicyScopes'] ?? [],
            'backupSchedules' => $this->config()['backupSchedules'] ?? [],
            'backupDestinations' => $this->config()['backupDestinations'] ?? [],
            'backupResourceTypes' => $this->config()['backupResourceTypes'] ?? [],
            'replicationModes' => $this->config()['replicationModes'] ?? [],
            'replicationDirections' => $this->config()['replicationDirections'] ?? [],
            'restorePointVerificationStates' => $this->config()['restorePointVerificationStates'] ?? [],
            'recoveryPlanTypes' => $this->config()['recoveryPlanTypes'] ?? [],
            'recoveryRunStates' => $this->config()['recoveryRunStates'] ?? [],
            'recoveryRunKinds' => $this->config()['recoveryRunKinds'] ?? [],
            'recovery' => $this->config()['recovery'] ?? [],
            'alertScopes' => $this->config()['alertScopes'] ?? [],
            'alertComparators' => $this->config()['alertComparators'] ?? [],
            'alertMetrics' => $this->config()['alertMetrics'] ?? [],
            'alertStatuses' => $this->config()['alertStatuses'] ?? [],
            'observability' => $this->config()['observability'] ?? [],
            'cmdbLinkScopes' => $this->config()['cmdbLinkScopes'] ?? [],
            'cmdbResourceTypes' => $this->config()['cmdbResourceTypes'] ?? [],
            'cmdbLinkSyncModes' => $this->config()['cmdbLinkSyncModes'] ?? [],
            'cmdbLinkStatuses' => $this->config()['cmdbLinkStatuses'] ?? [],
            'cmdbLimits' => $this->config()['cmdbLimits'] ?? [],
            'backupStates' => $this->config()['backupStates'] ?? [],
            'replicationStates' => $this->config()['replicationStates'] ?? [],
            'recoveryStates' => $this->config()['recoveryStates'] ?? [],
            'alertSeverities' => $this->config()['alertSeverities'] ?? [],
            'enrollmentTargetTypes' => $this->config()['enrollmentTargetTypes'] ?? [],
            'enrollmentStatuses' => $this->config()['enrollmentStatuses'] ?? [],
            'credentialTargetTypes' => $this->config()['credentialTargetTypes'] ?? [],
            'credentialStatuses' => $this->config()['credentialStatuses'] ?? [],
            'deploymentModes' => $this->config()['deploymentModes'] ?? [],
            'productionReadinessChecks' => $this->config()['productionReadinessChecks'] ?? [],
            'sites' => [],
            'siteCellList' => [],
            'siteSnapshots' => [],
            'clusters' => [],
            'hosts' => [],
            'hostImages' => [],
            'hostConfigs' => [],
            'storageClusters' => [],
            'storagePools' => [],
            'networks' => [],
            'subnets' => [],
            'fabricProfiles' => [],
            'volumes' => [],
            'snapshots' => [],
            'quotas' => [],
            'ipAllocations' => [],
            'networkAcls' => [],
            'vmSpecs' => [],
            'vmPools' => [],
            'vms' => [],
            'templates' => [],
            'isos' => [],
            'consoleSessions' => [],
            'secretRefs' => [],
            'permissions' => [
                'accessMap' => $this->authorization->accessMap($ctx, 'skywriter', SkywriterPolicies::workspaceObject($ctx->tenant->id)),
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
                'canManageHosts' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'manage', SkywriterPolicies::fleetObject(['id' => 'host', 'siteId' => ''])),
                'canManageStorage' => SkywriterPolicies::storageFleetMutable($ctx),
                'canManageNetworks' => SkywriterPolicies::networkFleetMutable($ctx),
                'canManageVms' => SkywriterPolicies::vmTenantMutable($ctx),
                'canUseConsole' => SkywriterPolicies::consoleUsable($ctx),
                'canManageSecrets' => $this->isPlatformSecretAdmin($ctx),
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
            foreach ($this->repo->siteCells() as $cell) {
                $row = ['id' => $cell->id, 'name' => $cell->name, 'siteId' => $cell->siteId, 'role' => $cell->role, 'status' => $cell->status, 'label' => $cell->name];
                if (SkywriterPolicies::siteMutable($ctx)) {
                    $row['autonomyMode'] = $cell->autonomyMode;
                    $row['upstreamCellId'] = $cell->upstreamCellId;
                }
                $options['siteCellList'][] = $row;
            }
            foreach ($this->repo->siteSnapshots() as $snapshot) {
                $options['siteSnapshots'][] = ['id' => $snapshot->id, 'name' => 'gen ' . $snapshot->generation . ' ' . $snapshot->siteId, 'siteId' => $snapshot->siteId, 'generation' => $snapshot->generation, 'status' => $snapshot->status, 'label' => 'Generation ' . $snapshot->generation . ' - ' . $snapshot->siteId];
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
            foreach ($this->repo->storageClusters() as $cluster) {
                $options['storageClusters'][] = ['id' => $cluster->id, 'name' => $cluster->name, 'siteId' => $cluster->siteId, 'siteName' => $this->repo->findSite($cluster->siteId)?->name ?? '', 'status' => $cluster->status, 'label' => $cluster->name];
            }
            foreach ($this->repo->storagePools() as $pool) {
                $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
                $options['storagePools'][] = ['id' => $pool->id, 'name' => $pool->name, 'storageClusterId' => $pool->storageClusterId, 'siteId' => $cluster?->siteId ?? '', 'status' => $pool->status, 'label' => $pool->name];
            }
            foreach ($this->repo->fabricProfiles() as $profile) {
                $options['fabricProfiles'][] = ['id' => $profile->id, 'name' => $profile->name, 'provider' => $profile->provider, 'status' => $profile->status, 'label' => $profile->name];
            }
            foreach ($this->repo->networks() as $network) {
                $options['networks'][] = ['id' => $network->id, 'name' => $network->name, 'siteId' => $network->siteId, 'siteName' => $this->repo->findSite($network->siteId)?->name ?? '', 'fabricProfileId' => $network->fabricProfileId, 'status' => $network->status, 'label' => $network->name];
            }
            foreach ($this->repo->subnets() as $subnet) {
                $network = $this->repo->findNetwork($subnet->networkId);
                $options['subnets'][] = ['id' => $subnet->id, 'name' => $subnet->name, 'networkId' => $subnet->networkId, 'networkName' => $network?->name ?? '', 'siteId' => $network?->siteId ?? '', 'cidr' => $subnet->cidr, 'label' => $subnet->name . ' (' . $subnet->cidr . ')'];
            }
            $tenantId = $ctx->tenant->id;
            foreach ($this->repo->billingAccountsForTenant($tenantId) as $account) {
                $options['billingAccounts'][] = [
                    'id' => $account->id,
                    'name' => $account->name,
                    'currency' => $account->currency,
                    'status' => $account->status,
                    'label' => $account->name . ($account->currency !== '' ? ' (' . $account->currency . ')' : ''),
                ];
            }
            foreach ($this->repo->volumesForTenant($tenantId) as $volume) {
                $options['volumes'][] = ['id' => $volume->id, 'name' => $volume->name, 'storagePoolId' => $volume->storagePoolId, 'siteId' => $volume->siteId, 'sizeGiB' => $volume->sizeGiB, 'status' => $volume->status, 'label' => $volume->name];
            }
            foreach ($this->repo->snapshotsForTenant($tenantId) as $snapshot) {
                $options['snapshots'][] = ['id' => $snapshot->id, 'name' => $snapshot->name, 'volumeId' => $snapshot->volumeId, 'sizeGiB' => $snapshot->sizeGiB, 'status' => $snapshot->status, 'label' => $snapshot->name];
            }
            foreach ($this->repo->quotasForTenant($tenantId) as $quota) {
                $options['quotas'][] = ['id' => $quota->id, 'name' => $quota->name, 'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue, 'status' => $quota->status, 'label' => $quota->name];
            }
            foreach ($this->repo->ipAllocationsForTenant($tenantId) as $allocation) {
                $options['ipAllocations'][] = ['id' => $allocation->id, 'address' => $allocation->address, 'subnetId' => $allocation->subnetId, 'networkId' => $allocation->networkId, 'status' => $allocation->status, 'label' => $allocation->address];
            }
            foreach ($this->repo->networkAclsForTenant($tenantId) as $acl) {
                $options['networkAcls'][] = ['id' => $acl->id, 'name' => $acl->name, 'networkId' => $acl->networkId, 'direction' => $acl->direction, 'action' => $acl->action, 'status' => $acl->enabled ? 'enabled' : 'disabled', 'label' => $acl->name];
            }
            foreach ($this->repo->vmSpecsForTenant($tenantId) as $spec) {
                $options['vmSpecs'][] = ['id' => $spec->id, 'name' => $spec->name, 'siteId' => $spec->siteId, 'cpuCores' => $spec->cpuCores, 'memoryGiB' => $spec->memoryGiB, 'label' => $spec->name];
            }
            foreach ($this->repo->vmPoolsForTenant($tenantId) as $pool) {
                $options['vmPools'][] = ['id' => $pool->id, 'name' => $pool->name, 'siteId' => $pool->siteId, 'status' => $pool->status, 'label' => $pool->name];
            }
            foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
                $options['vms'][] = ['id' => $vm->id, 'name' => $vm->name, 'siteId' => $vm->siteId, 'state' => $vm->state, 'observedState' => $vm->observedState, 'templateId' => $vm->templateId, 'vmPoolId' => $vm->vmPoolId, 'vmSpecId' => $vm->vmSpecId, 'label' => $vm->name];
            }
            foreach ($this->repo->templatesForTenant($tenantId) as $template) {
                $options['templates'][] = ['id' => $template->id, 'name' => $template->name, 'siteId' => $template->siteId, 'status' => $template->status, 'label' => $template->name];
            }
            foreach ($this->repo->isosForTenant($tenantId) as $iso) {
                $options['isos'][] = ['id' => $iso->id, 'name' => $iso->name, 'version' => $iso->version, 'active' => $iso->active, 'label' => $iso->name . ($iso->version !== '' ? ' ' . $iso->version : '')];
            }
            foreach ($this->repo->consoleSessionsForTenant($tenantId) as $session) {
                $options['consoleSessions'][] = ['id' => $session->id, 'vmId' => $session->vmId, 'protocol' => $session->protocol, 'status' => $session->status, 'label' => $session->id];
            }
            $secretReadable = $this->authorization->can($ctx, 'skywriter_secret_ref', 'read', ['id' => 'secret_refs', 'tenantId' => $tenantId]);
            if ($secretReadable) {
                foreach ($this->repo->secretRefsForTenant($tenantId) as $ref) {
                    if ($ref->scope !== 'tenant' && !$this->isPlatformSecretAdmin($ctx)) continue;
                    $options['secretRefs'][] = ['id' => $ref->id, 'name' => $ref->name, 'provider' => $ref->provider, 'purpose' => $ref->purpose, 'scope' => $ref->scope, 'active' => $ref->active, 'label' => $ref->name];
                }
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
        $plans = $this->repo->plansForTenant($tenantId);
        $siteCells = $this->repo->siteCells();
        $siteSnapshots = $this->repo->siteSnapshots();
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
        $overview = [
            'counts' => [
                'sites' => count($sites),
                'readySites' => count(array_filter($sites, static fn (SkywriterSiteDTO $site): bool => $site->status === 'ready')),
                'clusters' => count($this->repo->clusters()),
                'hosts' => count($this->repo->hosts()),
                'quarantinedHosts' => count(array_filter($this->repo->hosts(), static fn (SkywriterKvmHostDTO $host): bool => $host->state === 'quarantined')),
                'hostImages' => count($this->repo->hostImages()),
                'hostConfigs' => count($this->repo->hostConfigs()),
                'storageClusters' => count($this->repo->storageClusters()),
                'storagePools' => count($this->repo->storagePools()),
                'volumes' => count($this->repo->volumesForTenant($tenantId)),
                'snapshots' => count($this->repo->snapshotsForTenant($tenantId)),
                'networks' => count($this->repo->networks()),
                'subnets' => count($this->repo->subnets()),
                'quotas' => count($this->repo->quotasForTenant($tenantId)),
                'ipAllocations' => count($this->repo->ipAllocationsForTenant($tenantId)),
                'networkAcls' => count($this->repo->networkAclsForTenant($tenantId)),
                'vmSpecs' => count($this->repo->vmSpecsForTenant($tenantId)),
                'vmPools' => count($this->repo->vmPoolsForTenant($tenantId)),
                'virtualMachines' => count($this->repo->vmsForTenant($tenantId)),
                'runningVirtualMachines' => count(array_filter($this->repo->vmsForTenant($tenantId), static fn (SkywriterVirtualMachineDTO $vm): bool => $vm->observedState === 'running')),
                'templates' => count($this->repo->templatesForTenant($tenantId)),
                'isos' => count($this->repo->isosForTenant($tenantId)),
                'consoleSessions' => count($this->repo->consoleSessionsForTenant($tenantId)),
                'secretRefs' => count(array_filter($this->repo->secretRefsForTenant($tenantId), fn (SkywriterSecretRefDTO $row): bool => $this->isPlatformSecretAdmin($ctx) || $row->scope === 'tenant')),
                'usageRollups' => count($this->repo->usageRollupsForTenant($tenantId)),
                'operations' => count($operations),
                'activeOperations' => count(array_filter($operations, static fn (SkywriterOperationDTO $op): bool => in_array($op->status, ['queued', 'running'], true))),
                'failedOperations' => count(array_filter($operations, static fn (SkywriterOperationDTO $op): bool => $op->status === 'failed')),
                'plans' => count($plans),
                'activePlans' => count(array_filter($plans, static fn (SkywriterPlanDTO $plan): bool => in_array($plan->status, ['planned', 'awaiting_approval', 'leased', 'running', 'paused', 'rolling_back'], true))),
                'failedPlans' => count(array_filter($plans, static fn (SkywriterPlanDTO $plan): bool => $plan->status === 'failed')),
                'siteCells' => count($siteCells),
                'onlineSiteCells' => count(array_filter($siteCells, static fn ($cell): bool => $cell->status === 'online')),
                'offlineSiteCells' => count(array_filter($siteCells, static fn ($cell): bool => $cell->status === 'offline')),
                'siteSnapshots' => count($siteSnapshots),
                'observations' => count($observations),
            ],
            'provider' => [
                'mode' => (string) ($settings['providerMode'] ?? 'local'),
                'billingMode' => (string) ($settings['billingMode'] ?? 'disabled'),
                'health' => $health,
                'capabilities' => $capabilities,
            ],
            'controlPlane' => $this->controlPlaneView($ctx),
            'sites' => $siteViews,
            'recentOperations' => $operationViews,
            'recentObservations' => array_map(fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row), array_slice($observations, 0, 10)),
            'access' => $this->authorization->accessMap($ctx, 'skywriter', SkywriterPolicies::workspaceObject($tenantId)),
            'permissions' => [
                'canView' => true,
                'canManageSites' => $this->authorization->can($ctx, 'skywriter_site', 'manage', SkywriterPolicies::siteObject(['id' => 'site', 'scope' => 'platform'])),
                'canOperate' => $this->authorization->can($ctx, 'skywriter_operation', 'create', ['id' => 'new', 'tenantId' => $tenantId]),
                'canManagePlans' => $this->authorization->can($ctx, 'skywriter_plan', 'create', ['id' => 'new', 'tenantId' => $tenantId]),
                'canManageSiteCells' => SkywriterPolicies::siteMutable($ctx),
                'canManageSettings' => $this->authorization->can($ctx, 'skywriter_settings', 'manage', SkywriterPolicies::settingsObject($tenantId)),
                'canViewAudit' => $this->authorization->can($ctx, 'skywriter_audit_log', 'read', SkywriterPolicies::settingsObject($tenantId)),
            ],
        ];
        if ($this->observability !== null) {
            try {
                $overview['observability'] = $this->observability->overviewSummary($ctx);
            } catch (\Throwable) {
            }
        }
        return $overview;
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
        if ($site->fenced) {
            throw HttpException::conflict('The Skywriter site is fenced; site changes are blocked until it is unfenced.', 'site_fenced', ['siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch]);
        }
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
        $site->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
        if ($site->fenced) {
            throw HttpException::conflict('The Skywriter site is fenced; site deletion is blocked until it is unfenced.', 'site_fenced', ['siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch]);
        }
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
        foreach ($this->repo->siteCells() as $cell) {
            if ($cell->siteId === $site->id) {
                throw HttpException::conflict('Remove or revoke site cells before deleting this Skywriter site.', 'skywriter_site_in_use');
            }
        }
        if ($this->repo->siteSnapshots($site->id) !== []) {
            throw HttpException::conflict('Remove site snapshots before deleting this Skywriter site.', 'skywriter_site_in_use');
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
        $cluster->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
        $ciId = trim((string) ($input['ciId'] ?? ''));
        if ($ciId !== '') {
            $this->validateCiReference($ctx, $ciId, $errors);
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
            ciId: $ciId !== '' ? $ciId : null,
        );
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.created', $this->hostEventPayload($host), 'host-created-' . $host->id);
        $this->syncHostDesired($ctx, $host);
        if ($host->ciId !== null && $host->ciId !== '') {
            $this->syncCmdbHost($ctx, $host, 'host.create', ['siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id, 'status' => $host->state]);
        }
        return $this->hostView($ctx, $host);
    }

    /** @return array<string, mixed> */
    public function updateHost(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        $previousCiId = $host->ciId;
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
        if (array_key_exists('ciId', $input)) {
            $ciId = trim((string) ($input['ciId'] ?? ''));
            if ($ciId !== '') {
                $this->validateCiReference($ctx, $ciId, $errors, 'ciId');
            }
            $host->ciId = $ciId !== '' ? $ciId : null;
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
        $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
        if ($previousCiId !== $fresh->ciId && $previousCiId !== null && $previousCiId !== '' && $this->cmdb !== null) {
            try {
                $this->cmdb->unlinkForResourceInternal($ctx, 'host', $fresh->id);
            } catch (\Throwable) {
            }
        }
        if ($fresh->ciId !== null && $fresh->ciId !== '') {
            $this->syncCmdbHost($ctx, $fresh, 'host.update', ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->id, 'status' => $fresh->state]);
        }
        return $this->hostView($ctx, $fresh) + ['operation' => $operation];
    }

    /**
     * Request asynchronous ILA display-metadata resolution through the provider
     * seam. Core never performs outbound ILA lookups or schedules timers; the
     * provider operation callback applies only safe display fields (label and
     * lastResolvedAt) while never changing desired/observed host state.
     *
     * @return array<string, mixed>
     */
    public function requestIlaResolution(AuthContextDTO $ctx, string $hostId, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($hostId);
        $errors = [];
        $this->assertNoSecretInput($input, $errors);
        $simulateRaw = $input['simulate'] ?? '';
        $allowedSimulate = ['', 'ila_unavailable', 'ila_malformed', 'fail', 'timeout'];
        $simulate = is_scalar($simulateRaw) ? strtolower(trim((string) $simulateRaw)) : null;
        if ($simulate === null || !in_array($simulate, $allowedSimulate, true)) {
            $errors['simulate'] = 'Select a supported ILA resolution simulation mode.';
        }
        $idempotencyKeyRaw = $input['idempotencyKey'] ?? '';
        $idempotencyKey = is_scalar($idempotencyKeyRaw) ? trim((string) $idempotencyKeyRaw) : '';
        if (!is_scalar($idempotencyKeyRaw) || strlen($idempotencyKey) > 200 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1) {
            $errors['idempotencyKey'] = 'Idempotency key must be a single line of 200 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!is_array($host->ilaRef) || trim((string) ($host->ilaRef['id'] ?? '')) === '') {
            throw HttpException::conflict('Set an ILA pointer before requesting metadata resolution.', 'ila_ref_missing', [
                'hostId' => $host->id,
            ]);
        }
        if ($idempotencyKey === '') {
            $idempotencyKey = 'host-resolve-ila-' . $host->id . '-' . bin2hex(random_bytes(4));
        }
        $operationInput = [
            'hostId' => $host->id,
            'ilaRefId' => (string) $host->ilaRef['id'],
            'expectedHostEpoch' => max(1, $host->hostEpoch),
            'requestedAt' => Dates::now(),
        ];
        if ($simulate !== '') {
            $operationInput['simulate'] = $simulate;
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'host.resolve_ila',
            'siteId' => $host->siteId,
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration,
            'idempotencyKey' => $idempotencyKey,
            'input' => $operationInput,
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
                $config->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
                $config->updatedAt = Dates::now();
                $this->repo->saveHostConfig($config);
            }
        }
        if ($this->cmdb !== null) {
            try {
                $this->cmdb->unlinkForResourceInternal($ctx, 'host', $host->id);
            } catch (\Throwable) {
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
    public function fenceSite(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSites($ctx);
        $site = $this->findSiteOrFail($id);
        if ($site->fenced) {
            return $this->siteView($ctx, $site) + ['idempotentReplay' => true];
        }
        $reason = trim((string) ($input['reason'] ?? 'operator_fence')) ?: 'operator_fence';
        $allowed = $this->configIds('fencingReasons');
        if ($allowed !== [] && !in_array($reason, $allowed, true)) {
            throw HttpException::validation(['reason' => 'Select a valid fencing reason.']);
        }
        $this->assertApprovalGate($ctx, 'siteGates', 'fence', $input, [
            'operationType' => 'site.fence', 'siteId' => $site->id, 'resourceType' => 'site',
            'resourceId' => $site->id, 'desiredGeneration' => $site->desiredGeneration,
            'input' => ['name' => $site->name, 'reason' => $reason],
        ]);
        $now = Dates::now();
        $site->fenced = true;
        $site->fencingEpoch = max(1, $site->fencingEpoch + 1);
        $site->fencingReason = $reason;
        $site->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
        $site->updatedAt = $now;
        $this->repo->saveSite($site);
        $this->publish($ctx, 'site.fenced', $this->siteEventPayload($site) + ['fenced' => true, 'fencingEpoch' => $site->fencingEpoch, 'fencingReason' => $reason], 'site-fenced-' . $site->id . '-' . $site->fencingEpoch);
        return $this->siteView($ctx, $site);
    }

    /** @return array<string, mixed> */
    public function unfenceSite(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSites($ctx);
        $site = $this->findSiteOrFail($id);
        if (!$site->fenced) {
            return $this->siteView($ctx, $site) + ['idempotentReplay' => true];
        }
        $this->assertApprovalGate($ctx, 'siteGates', 'unfence', $input, [
            'operationType' => 'site.unfence', 'siteId' => $site->id, 'resourceType' => 'site',
            'resourceId' => $site->id, 'desiredGeneration' => $site->desiredGeneration,
            'input' => ['name' => $site->name, 'reason' => trim((string) ($input['reason'] ?? ''))],
        ]);
        $previousEpoch = $site->fencingEpoch;
        $now = Dates::now();
        $site->fenced = false;
        $site->fencingEpoch = max(1, $site->fencingEpoch + 1);
        $site->fencingReason = null;
        $site->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
        $site->updatedAt = $now;
        $this->repo->saveSite($site);
        $this->publish($ctx, 'site.unfenced', $this->siteEventPayload($site) + ['fenced' => false, 'fencingEpoch' => $site->fencingEpoch, 'previousFencingEpoch' => $previousEpoch], 'site-unfenced-' . $site->id . '-' . $site->fencingEpoch);
        return $this->siteView($ctx, $site);
    }

    /** @return array<string, mixed> */
    public function fenceHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if ($host->fenced) {
            return $this->hostView($ctx, $host) + ['idempotentReplay' => true];
        }
        $reason = trim((string) ($input['reason'] ?? 'operator_fence')) ?: 'operator_fence';
        $allowed = $this->configIds('fencingReasons');
        if ($allowed !== [] && !in_array($reason, $allowed, true)) {
            throw HttpException::validation(['reason' => 'Select a valid fencing reason.']);
        }
        $this->assertApprovalGate($ctx, 'hostGates', 'fence', $input, [
            'operationType' => 'host.fence', 'siteId' => $host->siteId, 'resourceType' => 'host',
            'resourceId' => $host->id, 'desiredGeneration' => $host->desiredGeneration,
            'input' => ['name' => $host->name, 'reason' => $reason],
        ]);
        $now = Dates::now();
        $host->fenced = true;
        $host->fencingEpoch = max(1, $host->fencingEpoch + 1);
        $host->hostEpoch = max(1, $host->hostEpoch + 1);
        $host->fencingReason = $reason;
        $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
        $host->updatedAt = $now;
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.fenced', $this->hostEventPayload($host) + ['fenced' => true, 'fencingEpoch' => $host->fencingEpoch, 'fencingReason' => $reason], 'host-fenced-' . $host->id . '-' . $host->fencingEpoch);
        $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
            'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
            'status' => 'fenced', 'provenance' => 'host.fence',
        ]);
        return $this->hostView($ctx, $host);
    }

    /** @return array<string, mixed> */
    public function unfenceHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if (!$host->fenced) {
            return $this->hostView($ctx, $host) + ['idempotentReplay' => true];
        }
        $this->assertApprovalGate($ctx, 'hostGates', 'unfence', $input, [
            'operationType' => 'host.unfence', 'siteId' => $host->siteId, 'resourceType' => 'host',
            'resourceId' => $host->id, 'desiredGeneration' => $host->desiredGeneration,
            'input' => ['name' => $host->name, 'reason' => trim((string) ($input['reason'] ?? ''))],
        ]);
        $previousEpoch = $host->fencingEpoch;
        $now = Dates::now();
        $host->fenced = false;
        $host->fencingEpoch = max(1, $host->fencingEpoch + 1);
        $host->hostEpoch = max(1, $host->hostEpoch + 1);
        $host->fencingReason = null;
        $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
        $host->updatedAt = $now;
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.unfenced', $this->hostEventPayload($host) + ['fenced' => false, 'fencingEpoch' => $host->fencingEpoch, 'previousFencingEpoch' => $previousEpoch], 'host-unfenced-' . $host->id . '-' . $host->fencingEpoch);
        $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
            'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
            'status' => $host->state, 'provenance' => 'host.unfence',
        ]);
        return $this->hostView($ctx, $host);
    }

    /** @param array<string, string> $errors @return array<string, mixed> */
    private function normalizeHostMaintenanceWindow(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $errors['maintenanceWindow'] = 'Maintenance window must be an object.';
            return [];
        }
        $modes = $this->configIds('maintenanceWindowModes', ['immediate', 'scheduled', 'recurring', 'blackout']);
        $mode = strtolower(trim((string) ($raw['mode'] ?? 'immediate')));
        if ($mode === '' || !in_array($mode, $modes, true)) {
            $errors['maintenanceWindow.mode'] = 'Select a valid maintenance window mode.';
        }
        $window = ['mode' => $mode];
        $timezone = trim((string) ($raw['timezone'] ?? 'UTC')) ?: 'UTC';
        if (!in_array($timezone, timezone_identifiers_list(), true) && !in_array(strtoupper($timezone), ['UTC', 'GMT'], true)) {
            $errors['maintenanceWindow.timezone'] = 'Enter a valid timezone identifier.';
        } else {
            $window['timezone'] = $timezone;
        }
        $parse = function (string $key) use ($raw, &$errors): string {
            $value = trim((string) ($raw[$key] ?? ''));
            if ($value === '') return '';
            if (strlen($value) > 60 || strtotime($value) === false) {
                $errors['maintenanceWindow.' . $key] = 'Enter a valid ISO date/time.';
                return '';
            }
            return Dates::normalize($value);
        };
        $startAt = $parse('startAt');
        $endAt = $parse('endAt');
        $durationRaw = $raw['durationSeconds'] ?? null;
        $duration = $durationRaw !== null && $durationRaw !== '' ? (int) $durationRaw : 0;
        if ($durationRaw !== null && $durationRaw !== '' && ($duration < 1 || $duration > 30 * 86400)) {
            $errors['maintenanceWindow.durationSeconds'] = 'Maintenance window duration must be between 1 and 2592000 seconds.';
        }
        if ($startAt !== '' && $endAt === '' && $duration > 0) {
            $endAt = Dates::addSeconds($startAt, $duration);
        }
        if ($startAt !== '') $window['startAt'] = $startAt;
        if ($endAt !== '') $window['endAt'] = $endAt;
        $maxDays = max(1, min(30, (int) ($this->config()['hostMaintenance']['maxMaintenanceWindowDays'] ?? 7)));
        if (in_array($mode, ['scheduled', 'recurring'], true) && ($startAt === '' || $endAt === '')) {
            if (!isset($errors['maintenanceWindow.startAt']) && !isset($errors['maintenanceWindow.endAt'])) {
                $errors['maintenanceWindow'] = 'Scheduled and recurring maintenance windows need startAt and endAt (or startAt and durationSeconds).';
            }
        }
        if ($startAt !== '' && $endAt !== '') {
            $span = Dates::diffMs($startAt, $endAt);
            if ($span <= 0) {
                $errors['maintenanceWindow.endAt'] = 'The maintenance window end must be after its start.';
            } elseif ($span > $maxDays * 86400 * 1000) {
                $errors['maintenanceWindow.endAt'] = 'A maintenance window may span at most ' . $maxDays . ' days.';
            }
        }
        $reason = trim((string) ($raw['reason'] ?? ''));
        if ($reason !== '') {
            $allowedReasons = $this->configIds('maintenanceReasons');
            if ($allowedReasons !== [] && !in_array($reason, $allowedReasons, true)) {
                $errors['maintenanceWindow.reason'] = 'Select a valid maintenance reason.';
            } else {
                $window['reason'] = $reason;
            }
        }
        return $window;
    }

    /** @param array<string, mixed> $window @return array{allowed:bool,code:string,message:string} */
    private function maintenanceWindowEvaluation(array $window): array
    {
        if ($window === []) {
            return ['allowed' => true, 'code' => '', 'message' => ''];
        }
        $mode = (string) ($window['mode'] ?? 'immediate');
        if ($mode === 'blackout') {
            return ['allowed' => false, 'code' => 'maintenance_window_blocked', 'message' => 'The requested maintenance window is a blackout period.'];
        }
        if (in_array($mode, ['scheduled', 'recurring'], true)) {
            $start = isset($window['startAt']) ? strtotime((string) $window['startAt']) : false;
            $end = isset($window['endAt']) ? strtotime((string) $window['endAt']) : false;
            $now = time();
            if ($start === false || $end === false || $now < $start || $now > $end) {
                return ['allowed' => false, 'code' => 'maintenance_window_closed', 'message' => 'The request is outside the configured maintenance window.'];
            }
        }
        return ['allowed' => true, 'code' => '', 'message' => ''];
    }

    private function assertMaintenanceWindowOpen(array $window): void
    {
        $evaluation = $this->maintenanceWindowEvaluation($window);
        if (!$evaluation['allowed']) {
            throw HttpException::conflict($evaluation['message'], $evaluation['code'], ['maintenanceWindow' => $window]);
        }
    }

    private function validateMaintenanceReason(string $reason, array &$errors): string
    {
        $reason = trim($reason) ?: 'maintenance';
        $allowed = $this->configIds('maintenanceReasons');
        if ($allowed !== [] && !in_array($reason, $allowed, true)) {
            $errors['reason'] = 'Select a valid maintenance reason.';
        }
        return $reason;
    }

    /** @return array<string, mixed>|null */
    private function requestWindowFromInput(array $input): ?array
    {
        if (array_key_exists('maintenanceWindow', $input)) {
            return is_array($input['maintenanceWindow']) ? $input['maintenanceWindow'] : $input['maintenanceWindow'];
        }
        $keys = array_intersect_key($input, array_flip(['maintenanceMode', 'startAt', 'endAt', 'durationSeconds', 'timezone']));
        if ($keys === []) return null;
        if (isset($keys['maintenanceMode'])) {
            $keys['mode'] = $keys['maintenanceMode'];
            unset($keys['maintenanceMode']);
        }
        return $keys;
    }

    /** @return SkywriterVirtualMachineDTO[] */
    private function vmsAssignedToHost(string $hostId, string $tenantId = ''): array
    {
        $source = $tenantId !== '' ? $this->repo->vmsForTenant($tenantId) : $this->repo->allVms();
        $out = [];
        foreach ($source as $vm) {
            if (in_array($vm->state, ['deleted', 'deleting'], true)) continue;
            if ($vm->hostId === $hostId || ($vm->observedHostId !== '' && $vm->observedHostId === $hostId && $vm->hostId === null)) $out[] = $vm;
        }
        return $out;
    }

    /** @param SkywriterVirtualMachineDTO[] $extraVms @return SkywriterVirtualMachineDTO[] */
    private function vmsOnHostIncluding(string $hostId, array $extraVms = [], string $ignoreVmId = ''): array
    {
        $byId = [];
        foreach ($this->repo->allVms() as $vm) {
            if (in_array($vm->state, ['deleted', 'deleting'], true)) continue;
            if ($vm->id === $ignoreVmId) continue;
            if ($vm->hostId === $hostId) $byId[$vm->id] = $vm;
        }
        foreach ($extraVms as $vm) {
            if ($vm->id !== $ignoreVmId) $byId[$vm->id] = $vm;
        }
        return array_values($byId);
    }

    /** @param SkywriterVirtualMachineDTO[] $plannedVmsOnTarget */
    private function assertHostCapacityForVm(SkywriterKvmHostDTO $host, SkywriterVirtualMachineDTO $vm, array $plannedVmsOnTarget): void
    {
        if ($host->cpuCores <= 0 && $host->memoryGiB <= 0) return;
        $vms = $this->vmsOnHostIncluding($host->id, array_merge($plannedVmsOnTarget, [$vm]), '');
        if (!in_array($vm->id, array_map(static fn (SkywriterVirtualMachineDTO $row): string => $row->id, $vms), true)) {
            $vms[] = $vm;
        }
        $cpu = 0; $memory = 0;
        foreach ($vms as $row) { $cpu += $row->cpuCores; $memory += $row->memoryGiB; }
        if ($host->cpuCores > 0 && $cpu > $host->cpuCores) {
            throw HttpException::conflict('The target Skywriter host does not have enough CPU capacity for this placement.', 'host_capacity_exceeded', [
                'hostId' => $host->id, 'resource' => 'vcpu', 'required' => $cpu, 'available' => $host->cpuCores,
            ]);
        }
        if ($host->memoryGiB > 0 && $memory > $host->memoryGiB) {
            throw HttpException::conflict('The target Skywriter host does not have enough memory capacity for this placement.', 'host_capacity_exceeded', [
                'hostId' => $host->id, 'resource' => 'memory_gib', 'required' => $memory, 'available' => $host->memoryGiB,
            ]);
        }
    }

    /** @param SkywriterVirtualMachineDTO[] $plannedVmsOnTarget */
    private function assertAntiAffinityForVm(SkywriterKvmHostDTO $host, SkywriterVirtualMachineDTO $vm, array $plannedVmsOnTarget): void
    {
        if ($vm->antiAffinityTags === []) return;
        foreach ($this->vmsOnHostIncluding($host->id, $plannedVmsOnTarget, $vm->id) as $other) {
            $overlap = array_values(array_intersect($vm->antiAffinityTags, $other->antiAffinityTags));
            if ($overlap !== []) {
                throw HttpException::conflict('The target host violates a Skywriter anti-affinity placement rule.', 'anti_affinity_conflict', [
                    'hostId' => $host->id, 'vmId' => $vm->id, 'conflictingVmId' => $other->id, 'tag' => $overlap[0],
                ]);
            }
        }
    }

    /** @param SkywriterVirtualMachineDTO[] $plannedVmsOnTarget */
    private function assertTargetHostCanReceiveVm(SkywriterKvmHostDTO $source, SkywriterVirtualMachineDTO $vm, SkywriterKvmHostDTO $target, array $plannedVmsOnTarget = []): void
    {
        if ($target->id === $source->id) {
            throw HttpException::conflict('Choose a different target host for the migration.', 'migration_target_invalid', ['targetHostId' => $target->id]);
        }
        if ($target->siteId !== $vm->siteId) {
            throw HttpException::conflict('The target Skywriter host belongs to a different site.', 'migration_target_invalid', ['targetHostId' => $target->id, 'siteId' => $vm->siteId]);
        }
        if ($target->fenced) {
            throw HttpException::conflict('The target Skywriter host is fenced.', 'host_fenced', ['hostId' => $target->id, 'fencingEpoch' => $target->fencingEpoch]);
        }
        if (!in_array($target->state, ['available', 'assigned', 'ready'], true) || $target->drainState !== 'none') {
            throw HttpException::conflict('The target Skywriter host is not available for new placements.', 'host_unavailable', [
                'hostId' => $target->id, 'state' => $target->state, 'drainState' => $target->drainState,
            ]);
        }
        if ($target->maintenanceWindow !== []) {
            $this->assertMaintenanceWindowOpen($target->maintenanceWindow);
        }
        $this->assertHostCapacityForVm($target, $vm, $plannedVmsOnTarget);
        $this->assertAntiAffinityForVm($target, $vm, $plannedVmsOnTarget);
    }

    /** @param array<string, SkywriterVirtualMachineDTO[]> $plannedByHost */
    private function chooseMigrationTargetHost(AuthContextDTO $ctx, SkywriterVirtualMachineDTO $vm, SkywriterKvmHostDTO $source, array $plannedByHost): SkywriterKvmHostDTO
    {
        $candidates = [];
        foreach ($this->repo->hosts() as $candidate) {
            if ($candidate->id === $source->id || $candidate->siteId !== $vm->siteId) continue;
            if ($candidate->fenced || !in_array($candidate->state, ['available', 'assigned', 'ready'], true) || $candidate->drainState !== 'none') continue;
            if ($candidate->maintenanceWindow !== [] && !$this->maintenanceWindowEvaluation($candidate->maintenanceWindow)['allowed']) continue;
            $candidates[] = $candidate;
        }
        if ($candidates === []) {
            throw HttpException::conflict('No eligible target Skywriter host is available for the migration.', 'migration_target_unavailable', ['sourceHostId' => $source->id, 'siteId' => $vm->siteId]);
        }
        usort($candidates, function (SkywriterKvmHostDTO $a, SkywriterKvmHostDTO $b) use ($source, $plannedByHost): int {
            $aCluster = $source->clusterId !== null && $a->clusterId === $source->clusterId ? 0 : 1;
            $bCluster = $source->clusterId !== null && $b->clusterId === $source->clusterId ? 0 : 1;
            if ($aCluster !== $bCluster) return $aCluster <=> $bCluster;
            $aLoad = count($this->vmsAssignedToHost($a->id)) + count($plannedByHost[$a->id] ?? []);
            $bLoad = count($this->vmsAssignedToHost($b->id)) + count($plannedByHost[$b->id] ?? []);
            return $aLoad === $bLoad ? strnatcasecmp($a->name, $b->name) : $aLoad <=> $bLoad;
        });
        foreach ($candidates as $candidate) {
            try {
                $this->assertTargetHostCanReceiveVm($source, $vm, $candidate, $plannedByHost[$candidate->id] ?? []);
                return $candidate;
            } catch (HttpException) {
                continue;
            }
        }
        throw HttpException::conflict('No eligible target Skywriter host has capacity for the migration.', 'migration_target_unavailable', ['sourceHostId' => $source->id, 'siteId' => $vm->siteId]);
    }

    /** @return array<string, mixed> */
    private function createMobilityPlan(AuthContextDTO $ctx, array $planInput): array
    {
        if ($this->plans === null) {
            throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        }
        return $this->plans->createPlan($ctx, $planInput);
    }

    /** @return array<string, mixed> */
    public function drainHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->startHostMaintenanceAction($ctx, $id, 'drain', $input);
    }

    /** @return array<string, mixed> */
    public function evacuateHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->startHostMaintenanceAction($ctx, $id, 'evacuate', $input);
    }

    /** @return array<string, mixed> */
    private function startHostMaintenanceAction(AuthContextDTO $ctx, string $id, string $action, array $input, bool $internal = false): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        if (!$internal) $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if ($host->fenced) {
            throw HttpException::conflict('The Skywriter host is fenced; maintenance actions are blocked until it is unfenced.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        }
        if ($host->state === 'retired') {
            throw HttpException::conflict('Retired Skywriter hosts cannot enter maintenance or be evacuated.', 'invalid_host_transition', ['hostId' => $host->id, 'state' => $host->state]);
        }
        $already = ($action === 'evacuate' && in_array($host->drainState, ['evacuating', 'evacuated'], true)) || ($action === 'drain' && in_array($host->drainState, ['draining', 'drained'], true));
        if ($already && $host->state === 'maintenance') {
            return $this->hostView($ctx, $host) + ['idempotentReplay' => true];
        }
        $errors = [];
        $rawWindow = $this->requestWindowFromInput($input);
        $window = $rawWindow === null ? [] : $this->normalizeHostMaintenanceWindow($rawWindow, $errors);
        $reason = $this->validateMaintenanceReason((string) ($input['reason'] ?? ($window['reason'] ?? 'maintenance')), $errors);
        $policies = $this->configIds('drainPolicies', ['migrate_live', 'migrate_cold', 'stop', 'leave']);
        $policy = strtolower(trim((string) ($input['drainPolicy'] ?? 'migrate_live')));
        if (!in_array($policy, $policies, true)) {
            $errors['drainPolicy'] = 'Select a valid drain policy.';
        }
        $limits = is_array($this->config()['hostMaintenance'] ?? null) ? $this->config()['hostMaintenance'] : [];
        $defaultTimeout = max(1, (int) ($limits['defaultDrainTimeoutSeconds'] ?? 300));
        $maxTimeout = max($defaultTimeout, (int) ($limits['maxDrainTimeoutSeconds'] ?? 3600));
        $timeout = array_key_exists('drainTimeoutSeconds', $input) && $input['drainTimeoutSeconds'] !== '' && $input['drainTimeoutSeconds'] !== null
            ? (int) $input['drainTimeoutSeconds']
            : $defaultTimeout;
        if ($timeout < 1 || $timeout > $maxTimeout) {
            $errors['drainTimeoutSeconds'] = 'Drain timeout must be between 1 and ' . $maxTimeout . ' seconds.';
        }
        $simulate = strtolower(trim((string) ($input['simulate'] ?? '')));
        if ($simulate !== '' && !in_array($simulate, SkywriterProviderContract::SIMULATION_MODES, true)) {
            $errors['simulate'] = 'Select a valid simulation mode.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertMaintenanceWindowOpen($window);
        $site = $this->repo->findSite($host->siteId);
        if ($site === null) throw HttpException::validation(['siteId' => 'Choose an existing Skywriter site.']);
        if ($site->fenced) throw HttpException::conflict('The Skywriter site is fenced.', 'site_fenced', ['siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch]);
        $maxMigrations = max(1, min(100, (int) ($limits['maxMigrationsPerPlan'] ?? 20)));
        $vms = $this->vmsAssignedToHost($host->id, $ctx->tenant->id);
        if (count($vms) > $maxMigrations) {
            throw HttpException::conflict('Too many virtual machines are assigned to this host for a single plan.', 'migration_batch_too_large', ['hostId' => $host->id, 'vmCount' => count($vms), 'maxMigrations' => $maxMigrations]);
        }
        $plans = $this->planService();
        if ($plans === null) {
            throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        }
        $gateKey = $action === 'evacuate' ? 'evacuate' : 'drain';
        $opType = $action === 'evacuate' ? 'host.evict' : 'host.drain';
        $this->assertApprovalGate($ctx, 'hostGates', $gateKey, $input, [
            'operationType' => $opType, 'siteId' => $host->siteId, 'resourceType' => 'host', 'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration + 1,
            'input' => ['name' => $host->name, 'reason' => $reason, 'policy' => $policy, 'maintenanceWindow' => $window],
        ]);
        $firstKey = $action === 'evacuate' ? 'evacuate' : 'drain';
        $steps = [[
            'key' => $firstKey,
            'type' => $action === 'evacuate' ? 'evacuate_host' : 'drain_host',
            'operationType' => $opType,
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'siteId' => $host->siteId,
            'input' => array_filter([
                'hostId' => $host->id, 'reason' => $reason, 'drainPolicy' => $policy,
                'drainTimeoutSeconds' => $timeout, 'maintenanceWindow' => $window,
                'hostEpoch' => $host->hostEpoch, 'simulate' => $simulate,
            ], static fn ($value): bool => $value !== ''),
        ]];
        if (in_array($policy, ['migrate_live', 'migrate_cold'], true)) {
            $mode = $policy === 'migrate_cold' ? 'cold' : 'live';
            if ($vms !== [] && $mode === 'live') {
                $this->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_LIVE_MIGRATION);
            }
            $plannedByHost = [];
            $explicitTarget = trim((string) ($input['targetHostId'] ?? ''));
            $explicitHost = null;
            if ($explicitTarget !== '') {
                $explicitHost = $this->repo->findHost($explicitTarget);
                if ($explicitHost === null) {
                    throw HttpException::validation(['targetHostId' => 'Choose an existing Skywriter target host.']);
                }
            }
            foreach ($vms as $index => $vm) {
                if ($explicitHost !== null) {
                    $this->assertTargetHostCanReceiveVm($host, $vm, $explicitHost, $plannedByHost[$explicitHost->id] ?? []);
                    $target = $explicitHost;
                } else {
                    $target = $this->chooseMigrationTargetHost($ctx, $vm, $host, $plannedByHost);
                }
                $plannedByHost[$target->id][] = $vm;
                $steps[] = [
                    'key' => 'migrate-' . ($index + 1),
                    'type' => $action === 'evacuate' ? 'evacuate_vm' : 'migrate_vm',
                    'operationType' => $action === 'evacuate' ? 'virtual_machine.evict' : 'virtual_machine.migrate',
                    'resourceType' => 'virtual_machine',
                    'resourceId' => $vm->id,
                    'siteId' => $host->siteId,
                    'dependsOn' => [$firstKey],
                    'input' => [
                        'sourceHostId' => $host->id,
                        'targetHostId' => $target->id,
                        'mode' => $mode,
                        'reason' => $reason,
                        'currentState' => $vm->state,
                        'hostEpoch' => $host->hostEpoch,
                    ],
                ];
            }
        } elseif ($policy === 'stop') {
            foreach ($vms as $index => $vm) {
                $steps[] = [
                    'key' => 'stop-' . ($index + 1),
                    'type' => 'stop_vm',
                    'operationType' => 'virtual_machine.stop',
                    'resourceType' => 'virtual_machine',
                    'resourceId' => $vm->id,
                    'siteId' => $host->siteId,
                    'dependsOn' => [$firstKey],
                    'input' => ['currentState' => $vm->state, 'reason' => $reason, 'hostId' => $host->id],
                ];
            }
        }
        $plan = $plans->createPlan($ctx, [
            'type' => $action === 'evacuate' ? 'host_evacuation' : 'host_maintenance',
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'siteId' => $host->siteId,
            'desiredGeneration' => max(1, $host->desiredGeneration + 1),
            'maintenanceWindow' => $window,
            'input' => ['hostId' => $host->id, 'reason' => $reason, 'drainPolicy' => $policy, 'drainTimeoutSeconds' => $timeout, 'targetHostId' => trim((string) ($input['targetHostId'] ?? ''))],
            'rollbackOnFailure' => false,
            'steps' => $steps,
        ], $internal);
        $fresh = $this->repo->findHost($host->id) ?? $host;
        return $this->hostView($ctx, $fresh) + ['plan' => $plan];
    }

    /** @return array<string, mixed> */
    public function resumeHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if ($host->fenced) {
            throw HttpException::conflict('The Skywriter host is fenced; unfence it before resuming host services.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        }
        if ($host->state !== 'maintenance' && $host->drainState === 'none') {
            throw HttpException::conflict('Only a host in maintenance or drain state can be resumed.', 'invalid_host_transition', ['hostId' => $host->id, 'state' => $host->state, 'drainState' => $host->drainState]);
        }
        $target = strtolower(trim((string) ($input['state'] ?? 'available')));
        if (!in_array($target, ['available', 'ready'], true)) {
            throw HttpException::validation(['state' => 'Choose available or ready as the resumed host state.']);
        }
        $transitions = $this->config()['hostTransitions'][$host->state] ?? [];
        if (is_array($transitions) && $transitions !== [] && !in_array($target, $transitions, true) && $host->state === 'maintenance') {
            throw HttpException::conflict('This Skywriter host cannot resume to the requested state.', 'invalid_host_transition', ['hostId' => $host->id, 'from' => $host->state, 'to' => $target, 'allowed' => array_values($transitions)]);
        }
        $errors = [];
        $reason = $this->validateMaintenanceReason((string) ($input['reason'] ?? 'maintenance'), $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertApprovalGate($ctx, 'hostGates', 'resume', $input, [
            'operationType' => 'host.resume', 'siteId' => $host->siteId, 'resourceType' => 'host', 'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration + 1, 'input' => ['name' => $host->name, 'state' => $target, 'reason' => $reason],
        ]);
        $operation = $this->recordOperation($ctx, [
            'type' => 'host.resume', 'siteId' => $host->siteId, 'resourceType' => 'host', 'resourceId' => $host->id,
            'desiredGeneration' => max(1, $host->desiredGeneration + 1),
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'host-resume-' . $host->id . '-g' . ($host->desiredGeneration + 1),
            'input' => ['state' => $target, 'reason' => $reason, 'hostEpoch' => $host->hostEpoch, 'approvalRef' => trim((string) ($input['approvalId'] ?? $input['approvalRef'] ?? ''))],
        ], false);
        $fresh = $this->repo->findHost($host->id) ?? $host;
        return $this->hostView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function replaceHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $this->assertCanManageFleet($ctx, 'skywriter_kvm_host');
        $host = $this->findHostOrFail($id);
        if ($host->fenced) {
            throw HttpException::conflict('The Skywriter host is fenced; unfence it before replacing it.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        }
        if ($host->state === 'retired' || $host->replacedByHostId !== null) {
            throw HttpException::conflict('This Skywriter host has already been replaced or retired.', 'invalid_host_transition', ['hostId' => $host->id, 'state' => $host->state]);
        }
        $replacementId = trim((string) ($input['replacementHostId'] ?? $input['targetHostId'] ?? ''));
        if ($replacementId === '') {
            throw HttpException::validation(['replacementHostId' => 'Choose an existing replacement Skywriter host.']);
        }
        $replacement = $this->repo->findHost($replacementId);
        if ($replacement === null) {
            throw HttpException::validation(['replacementHostId' => 'Choose an existing replacement Skywriter host.']);
        }
        if ($replacement->id === $host->id) {
            throw HttpException::validation(['replacementHostId' => 'The replacement host must be different from the host being replaced.']);
        }
        if ($replacement->siteId !== $host->siteId) {
            throw HttpException::validation(['replacementHostId' => 'The replacement host must belong to the same Skywriter site.']);
        }
        if ($replacement->fenced || !in_array($replacement->state, ['available', 'assigned', 'ready'], true) || $replacement->drainState !== 'none') {
            throw HttpException::conflict('The replacement Skywriter host is not available for placement.', 'host_unavailable', ['hostId' => $replacement->id, 'state' => $replacement->state, 'drainState' => $replacement->drainState]);
        }
        if ($replacement->maintenanceWindow !== []) $this->assertMaintenanceWindowOpen($replacement->maintenanceWindow);
        $errors = [];
        $rawWindow = $this->requestWindowFromInput($input);
        $window = $rawWindow === null ? [] : $this->normalizeHostMaintenanceWindow($rawWindow, $errors);
        $reason = $this->validateMaintenanceReason((string) ($input['reason'] ?? 'replacement'), $errors);
        $mode = strtolower(trim((string) ($input['mode'] ?? 'live')));
        if (!in_array($mode, $this->configIds('migrationModes', ['live', 'cold']), true)) {
            $errors['mode'] = 'Select a valid migration mode.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertMaintenanceWindowOpen($window);
        $site = $this->repo->findSite($host->siteId);
        if ($site !== null && $site->fenced) throw HttpException::conflict('The Skywriter site is fenced.', 'site_fenced', ['siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch]);
        $limits = is_array($this->config()['hostMaintenance'] ?? null) ? $this->config()['hostMaintenance'] : [];
        $maxMigrations = max(1, min(100, (int) ($limits['maxMigrationsPerPlan'] ?? 20)));
        $vms = $this->vmsAssignedToHost($host->id, $ctx->tenant->id);
        if (count($vms) > $maxMigrations) {
            throw HttpException::conflict('Too many virtual machines are assigned to this host for a single replacement plan.', 'migration_batch_too_large', ['hostId' => $host->id, 'vmCount' => count($vms), 'maxMigrations' => $maxMigrations]);
        }
        $plans = $this->planService();
        if ($plans === null) {
            throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        }
        $this->assertApprovalGate($ctx, 'hostGates', 'replace', $input, [
            'operationType' => 'host.replace', 'siteId' => $host->siteId, 'resourceType' => 'host', 'resourceId' => $host->id,
            'desiredGeneration' => $host->desiredGeneration + 1,
            'input' => ['name' => $host->name, 'replacementHostId' => $replacement->id, 'mode' => $mode, 'reason' => $reason, 'maintenanceWindow' => $window],
        ]);
        if ($vms !== [] && $mode === 'live') {
            $this->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_LIVE_MIGRATION);
        }
        $planned = [];
        $steps = [];
        foreach ($vms as $index => $vm) {
            $this->assertTargetHostCanReceiveVm($host, $vm, $replacement, $planned);
            $planned[] = $vm;
            $steps[] = [
                'key' => 'migrate-' . ($index + 1),
                'type' => 'migrate_vm',
                'operationType' => 'virtual_machine.migrate',
                'resourceType' => 'virtual_machine',
                'resourceId' => $vm->id,
                'siteId' => $host->siteId,
                'input' => [
                    'sourceHostId' => $host->id, 'targetHostId' => $replacement->id, 'mode' => $mode,
                    'reason' => $reason, 'currentState' => $vm->state, 'hostEpoch' => $host->hostEpoch,
                ],
            ];
        }
        $replaceDeps = array_column($steps, 'key');
        $steps[] = [
            'key' => 'replace',
            'type' => 'replace_host',
            'operationType' => 'host.replace',
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'siteId' => $host->siteId,
            'dependsOn' => $replaceDeps,
            'input' => ['replacementHostId' => $replacement->id, 'reason' => $reason, 'maintenanceWindow' => $window, 'hostEpoch' => $host->hostEpoch],
        ];
        $plan = $plans->createPlan($ctx, [
            'type' => 'host_replacement',
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'siteId' => $host->siteId,
            'desiredGeneration' => max(1, $host->desiredGeneration + 1),
            'maintenanceWindow' => $window,
            'input' => ['hostId' => $host->id, 'replacementHostId' => $replacement->id, 'mode' => $mode, 'reason' => $reason],
            'rollbackOnFailure' => false,
            'steps' => $steps,
        ]);
        $freshOld = $this->repo->findHost($host->id) ?? $host;
        $freshNew = $this->repo->findHost($replacement->id) ?? $replacement;
        return $this->hostView($ctx, $freshOld) + ['plan' => $plan, 'replacementHost' => $this->hostView($ctx, $freshNew)];
    }

    /** @return array<string, mixed> */
    public function migrateVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->migrateVmInternal($ctx, $id, $input, 'virtual_machine.migrate', false);
    }

    /** @return array<string, mixed> */
    public function evacuateVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->migrateVmInternal($ctx, $id, $input, 'virtual_machine.evict', true);
    }

    /** @return array<string, mixed> */
    private function migrateVmInternal(AuthContextDTO $ctx, string $id, array $input, string $opType, bool $evacuate): array
    {
        return $this->migrateVmInternalWithAccess($ctx, $id, $input, $opType, $evacuate, false);
    }

    /** @return array<string, mixed> */
    private function migrateVmInternalWithAccess(AuthContextDTO $ctx, string $id, array $input, string $opType, bool $evacuate, bool $skipPermission): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $vm = $this->findVmOrFail($ctx, $id);
        if (!$skipPermission) $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', $evacuate ? 'evacuate' : 'migrate', $vm->id);
        if (in_array($vm->state, ['deleted', 'deleting'], true)) {
            throw HttpException::conflict('Deleted or deleting virtual machines cannot be migrated.', 'skywriter_vm_deleted');
        }
        if ($vm->migrationState === 'migrating') {
            throw HttpException::conflict('A migration is already in progress for this virtual machine.', 'migration_in_progress', ['vmId' => $vm->id]);
        }
        $mode = strtolower(trim((string) ($input['mode'] ?? ($this->config()['hostMaintenance']['defaultMigrationMode'] ?? 'live'))));
        if (!in_array($mode, $this->configIds('migrationModes', ['live', 'cold']), true)) {
            throw HttpException::validation(['mode' => 'Select a valid migration mode.']);
        }
        if ($mode === 'live') {
            if ($vm->state !== 'running' && $vm->observedState !== 'running') {
                throw HttpException::conflict('Live migration requires a running virtual machine.', 'invalid_migration_state', ['vmId' => $vm->id, 'state' => $vm->state, 'mode' => $mode]);
            }
            $this->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_LIVE_MIGRATION);
        } elseif ($vm->state === 'pending') {
            throw HttpException::conflict('The virtual machine is not ready for migration.', 'invalid_migration_state', ['vmId' => $vm->id, 'state' => $vm->state, 'mode' => $mode]);
        }
        $sourceHostId = (string) ($vm->hostId ?? '');
        $source = $sourceHostId !== '' ? $this->repo->findHost($sourceHostId) : null;
        if ($source === null) {
            throw HttpException::conflict('The virtual machine has no source host placement to migrate from.', 'migration_target_invalid', ['vmId' => $vm->id, 'sourceHostId' => $sourceHostId]);
        }
        $errors = [];
        $rawWindow = $this->requestWindowFromInput($input);
        $window = $rawWindow === null ? [] : $this->normalizeHostMaintenanceWindow($rawWindow, $errors);
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason !== '') $reason = $this->validateMaintenanceReason($reason, $errors);
        $simulate = strtolower(trim((string) ($input['simulate'] ?? '')));
        if ($simulate !== '' && !in_array($simulate, SkywriterProviderContract::SIMULATION_MODES, true)) {
            $errors['simulate'] = 'Select a valid simulation mode.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertMaintenanceWindowOpen($window);
        $targetHostId = trim((string) ($input['targetHostId'] ?? ''));
        if ($targetHostId !== '') {
            $target = $this->repo->findHost($targetHostId);
            if ($target === null) {
                throw HttpException::validation(['targetHostId' => 'Choose an existing Skywriter target host.']);
            }
            $this->assertTargetHostCanReceiveVm($source, $vm, $target, []);
        } elseif ($evacuate) {
            $target = $this->chooseMigrationTargetHost($ctx, $vm, $source, []);
        } else {
            throw HttpException::validation(['targetHostId' => 'Choose an existing Skywriter target host.']);
        }
        $gateKey = $mode === 'cold' ? 'cold_migration' : ($evacuate ? 'evict' : 'migrate');
        $approvalRef = $this->assertVmGate($ctx, $input, $gateKey, [
            'operationType' => $opType, 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id,
            'desiredGeneration' => $vm->desiredGeneration + 1,
            'input' => ['name' => $vm->name, 'sourceHostId' => $source->id, 'targetHostId' => $target->id, 'mode' => $mode],
        ]);
        $now = Dates::now();
        $vm->migrationState = 'migrating';
        $vm->migrationMode = $mode;
        $vm->migrationSourceHostId = $source->id;
        $vm->migrationTargetHostId = $target->id;
        $vm->migrationProgress = 0;
        $vm->migrationStartedAt = $now;
        $vm->migrationCompletedAt = null;
        $vm->lastError = null;
        $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = $now;
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.migration_started', $this->vmEventPayload($vm) + [
            'sourceHostId' => $source->id, 'targetHostId' => $target->id, 'migrationMode' => $mode,
        ], 'vm-migration-started-' . $vm->id . '-' . $source->id . '-' . $target->id . '-' . $now);
        $operation = $this->recordOperation($ctx, [
            'type' => $opType, 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id,
            'desiredGeneration' => max(1, $vm->desiredGeneration + 1),
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: $opType . '-' . $vm->id . '-' . $target->id . '-g' . ($vm->desiredGeneration + 1),
            'input' => $this->vmOperationInput($vm, $vm->state) + array_filter([
                'sourceHostId' => $source->id, 'targetHostId' => $target->id, 'mode' => $mode,
                'reason' => $reason, 'maintenanceWindow' => $window, 'hostEpoch' => $source->hostEpoch,
                'approvalRef' => $approvalRef, 'simulate' => $simulate,
            ], static fn ($value): bool => $value !== ''),
            'approvalRef' => $approvalRef, 'approvalId' => $approvalRef,
        ], false);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function healingRestartVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->vmAction($ctx, $id, 'restart', $input + ['internalHealing' => true], true);
    }

    /** @return array<string, mixed> */
    public function healingRecreateVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $vm = $this->findVmOrFail($ctx, $id);
        $action = in_array($vm->state, ['defined', 'stopped'], true) ? 'start' : 'restart';
        return $this->vmAction($ctx, $id, $action, $input + ['internalHealing' => true], true);
    }

    /** @return array<string, mixed> */
    public function healingEvacuateVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->migrateVmInternalWithAccess($ctx, $id, $input + ['mode' => trim((string) ($input['mode'] ?? 'cold')) ?: 'cold'], 'virtual_machine.evict', true, true);
    }

    /** @return array<string, mixed> */
    public function healingEvacuateHost(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->startHostMaintenanceAction($ctx, $id, 'evacuate', array_merge(['drainPolicy' => 'migrate_cold', 'reason' => 'incident'], $input), true);
    }

    /**
     * Build dependency-ordered drain/migration/stop steps for a host. Used by
     * multi-host rolling upgrade plans without executing them.
     *
     * @param array<string, mixed> $options
     * @return array{drainKey:string,dependencyKeys:string[],steps:array<int,array<string,mixed>>}
     */
    public function buildHostDrainPlanSteps(AuthContextDTO $ctx, string $hostId, string $keyPrefix, string $drainPolicy, string $reason = 'upgrade', array $options = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertControlPlaneAvailable($ctx);
        $host = $this->findHostOrFail($hostId);
        if ($host->fenced) {
            throw HttpException::conflict('The Skywriter host is fenced; drain cannot be planned.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        }
        if ($host->state === 'retired') {
            throw HttpException::conflict('Retired Skywriter hosts cannot be drained.', 'invalid_host_transition', ['hostId' => $host->id, 'state' => $host->state]);
        }
        $policies = $this->configIds('drainPolicies', ['migrate_live', 'migrate_cold', 'stop', 'leave']);
        if (!in_array($drainPolicy, $policies, true)) {
            throw HttpException::validation(['drainPolicy' => 'Select a valid drain policy.']);
        }
        $prefix = strtolower(trim($keyPrefix));
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $prefix) !== 1) $prefix = 'host' . substr(hash('sha256', $hostId), 0, 8);
        $drainKey = $prefix . '-drain';
        $limits = is_array($this->config()['hostMaintenance'] ?? null) ? $this->config()['hostMaintenance'] : [];
        $timeout = max(1, min((int) ($limits['maxDrainTimeoutSeconds'] ?? 3600), (int) ($options['drainTimeoutSeconds'] ?? ($limits['defaultDrainTimeoutSeconds'] ?? 300))));
        $window = is_array($options['maintenanceWindow'] ?? null) ? $options['maintenanceWindow'] : [];
        $steps = [[
            'key' => $drainKey,
            'type' => 'drain_host',
            'operationType' => 'host.drain',
            'resourceType' => 'host',
            'resourceId' => $host->id,
            'siteId' => $host->siteId,
            'input' => [
                'hostId' => $host->id, 'reason' => $reason, 'drainPolicy' => $drainPolicy,
                'drainTimeoutSeconds' => $timeout, 'maintenanceWindow' => $window, 'hostEpoch' => $host->hostEpoch,
            ],
        ]];
        $dependencyKeys = [$drainKey];
        $vms = $this->vmsAssignedToHost($host->id, $ctx->tenant->id);
        if (in_array($drainPolicy, ['migrate_live', 'migrate_cold'], true) && $vms !== []) {
            $mode = $drainPolicy === 'migrate_cold' ? 'cold' : 'live';
            if ($mode === 'live') $this->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_LIVE_MIGRATION);
            $plannedByHost = [];
            $explicitTarget = trim((string) ($options['targetHostId'] ?? ''));
            $explicitHost = $explicitTarget !== '' ? $this->repo->findHost($explicitTarget) : null;
            if ($explicitTarget !== '' && $explicitHost === null) {
                throw HttpException::validation(['targetHostId' => 'Choose an existing Skywriter target host.']);
            }
            foreach ($vms as $index => $vm) {
                if ($explicitHost !== null) {
                    $this->assertTargetHostCanReceiveVm($host, $vm, $explicitHost, $plannedByHost[$explicitHost->id] ?? []);
                    $target = $explicitHost;
                } else {
                    $target = $this->chooseMigrationTargetHost($ctx, $vm, $host, $plannedByHost);
                }
                $plannedByHost[$target->id][] = $vm;
                $migrateKey = $prefix . '-migrate-' . ($index + 1);
                $steps[] = [
                    'key' => $migrateKey,
                    'type' => 'migrate_vm',
                    'operationType' => 'virtual_machine.migrate',
                    'resourceType' => 'virtual_machine',
                    'resourceId' => $vm->id,
                    'siteId' => $host->siteId,
                    'dependsOn' => [$drainKey],
                    'input' => [
                        'sourceHostId' => $host->id, 'targetHostId' => $target->id, 'mode' => $mode,
                        'reason' => $reason, 'currentState' => $vm->state, 'hostEpoch' => $host->hostEpoch,
                    ],
                ];
                $dependencyKeys[] = $migrateKey;
            }
        } elseif ($drainPolicy === 'stop' && $vms !== []) {
            foreach ($vms as $index => $vm) {
                $stopKey = $prefix . '-stop-' . ($index + 1);
                $steps[] = [
                    'key' => $stopKey,
                    'type' => 'stop_vm',
                    'operationType' => 'virtual_machine.stop',
                    'resourceType' => 'virtual_machine',
                    'resourceId' => $vm->id,
                    'siteId' => $host->siteId,
                    'dependsOn' => [$drainKey],
                    'input' => ['currentState' => $vm->state, 'reason' => $reason, 'hostId' => $host->id],
                ];
                $dependencyKeys[] = $stopKey;
            }
        }
        return ['drainKey' => $drainKey, 'dependencyKeys' => $dependencyKeys, 'steps' => $steps];
    }

    /** @return array<string, mixed> */
    public function requestHealingApproval(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $action): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        try {
            if ($resourceType === 'virtual_machine') {
                $vm = $this->findVmOrFail($ctx, $resourceId);
                [$opType, $gateKey] = match ($action) {
                    'evacuate' => ['virtual_machine.evict', 'evict'],
                    'recreate' => ['virtual_machine.start', 'start'],
                    default => ['virtual_machine.restart', 'restart'],
                };
                $approvalId = $this->assertVmGate($ctx, [], $gateKey, [
                    'operationType' => $opType, 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine',
                    'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration + 1,
                    'input' => ['name' => $vm->name, 'state' => 'running', 'healingAction' => $action],
                ], true);
                return ['approved' => true, 'approvalId' => $approvalId, 'operationId' => '', 'status' => 'approved'];
            }
            if ($resourceType === 'host') {
                $host = $this->findHostOrFail($resourceId);
                $approvalId = $this->assertApprovalGate($ctx, 'hostGates', 'evacuate', [], [
                    'operationType' => 'host.evict', 'siteId' => $host->siteId, 'resourceType' => 'host',
                    'resourceId' => $host->id, 'desiredGeneration' => $host->desiredGeneration + 1,
                    'input' => ['name' => $host->name, 'reason' => 'incident', 'healingAction' => $action],
                ], true);
                return ['approved' => true, 'approvalId' => $approvalId, 'operationId' => '', 'status' => 'approved'];
            }
        } catch (HttpException $e) {
            if ($e->errorCode === 'approval_required') {
                return [
                    'approved' => false,
                    'approvalId' => (string) ($e->details['approvalId'] ?? ''),
                    'operationId' => (string) ($e->details['operationId'] ?? ''),
                    'status' => 'awaiting_approval',
                    'gate' => (string) ($e->details['gate'] ?? ''),
                ];
            }
            throw $e;
        }
        return ['approved' => false, 'approvalId' => '', 'operationId' => '', 'status' => 'unsupported'];
    }

    /** @return array<string, mixed> */
    public function clusterRebalance(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $this->assertCanManageFleet($ctx, 'skywriter_cluster');
        $cluster = $this->repo->findCluster(trim($id));
        if ($cluster === null) throw HttpException::notFound('Skywriter cluster not found.');
        $site = $this->repo->findSite($cluster->siteId);
        if ($site !== null && $site->fenced) throw HttpException::conflict('The Skywriter site is fenced.', 'site_fenced', ['siteId' => $site->id, 'fencingEpoch' => $site->fencingEpoch]);
        $errors = [];
        $rawWindow = $this->requestWindowFromInput($input);
        $window = $rawWindow === null ? [] : $this->normalizeHostMaintenanceWindow($rawWindow, $errors);
        $reason = $this->validateMaintenanceReason((string) ($input['reason'] ?? 'rebalance'), $errors);
        $mode = strtolower(trim((string) ($input['mode'] ?? 'live')));
        if (!in_array($mode, $this->configIds('migrationModes', ['live', 'cold']), true)) $errors['mode'] = 'Select a valid migration mode.';
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertMaintenanceWindowOpen($window);
        $hosts = [];
        foreach ($this->repo->hosts() as $host) {
            if ($host->clusterId !== $cluster->id) continue;
            if ($host->fenced || !in_array($host->state, ['available', 'assigned', 'ready'], true) || $host->drainState !== 'none') continue;
            if ($host->maintenanceWindow !== [] && !$this->maintenanceWindowEvaluation($host->maintenanceWindow)['allowed']) continue;
            $hosts[$host->id] = $host;
        }
        if (count($hosts) < 2) {
            throw HttpException::conflict('Cluster rebalance requires at least two eligible Skywriter hosts.', 'rebalance_requires_hosts', ['clusterId' => $cluster->id, 'eligibleHosts' => count($hosts)]);
        }
        $limits = is_array($this->config()['hostMaintenance'] ?? null) ? $this->config()['hostMaintenance'] : [];
        $maxMigrations = max(1, min(100, (int) ($limits['maxMigrationsPerPlan'] ?? 20)));
        $vms = [];
        foreach ($this->repo->vmsForTenant($ctx->tenant->id) as $vm) {
            if (in_array($vm->state, ['deleted', 'deleting'], true)) continue;
            if ($vm->hostId !== null && isset($hosts[(string) $vm->hostId])) $vms[] = $vm;
        }
        if (count($vms) > $maxMigrations) {
            throw HttpException::conflict('Too many virtual machines are in scope for a single rebalance plan.', 'migration_batch_too_large', ['clusterId' => $cluster->id, 'vmCount' => count($vms), 'maxMigrations' => $maxMigrations]);
        }
        $load = [];
        $byHost = [];
        foreach ($hosts as $hostId => $host) { $load[$hostId] = 0; $byHost[$hostId] = []; }
        foreach ($vms as $vm) {
            if ($vm->hostId !== null && isset($hosts[(string) $vm->hostId])) {
                $load[(string) $vm->hostId]++;
                $byHost[(string) $vm->hostId][] = $vm;
            }
        }
        $plannedByHost = [];
        $moves = [];
        $guard = 0;
        while ($guard++ < $maxMigrations) {
            $sourceId = null;
            $targetId = null;
            $maxLoad = -1;
            $minLoad = PHP_INT_MAX;
            foreach ($load as $hostId => $count) {
                if ($count > $maxLoad) { $maxLoad = $count; $sourceId = $hostId; }
                if ($count < $minLoad) { $minLoad = $count; $targetId = $hostId; }
            }
            if ($sourceId === null || $targetId === null || $sourceId === $targetId || $maxLoad - $minLoad < 2) break;
            $sourceHost = $hosts[$sourceId];
            $candidateVm = null;
            $targetHost = $hosts[$targetId];
            foreach (array_reverse($byHost[$sourceId] ?? []) as $vm) {
                if ($vm->migrationState === 'migrating') continue;
                try {
                    $this->assertTargetHostCanReceiveVm($sourceHost, $vm, $targetHost, $plannedByHost[$targetId] ?? []);
                    $candidateVm = $vm;
                    break;
                } catch (HttpException) {
                    continue;
                }
            }
            if ($candidateVm === null) break;
            $byHost[$sourceId] = array_values(array_filter($byHost[$sourceId], static fn (SkywriterVirtualMachineDTO $vm): bool => $vm->id !== $candidateVm->id));
            $byHost[$targetId][] = $candidateVm;
            $plannedByHost[$targetId][] = $candidateVm;
            $load[$sourceId]--; $load[$targetId]++;
            $moves[] = ['vm' => $candidateVm, 'sourceHostId' => $sourceId, 'targetHostId' => $targetId];
        }
        $plans = $this->planService();
        if ($plans === null) {
            throw new HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        }
        $steps = [[
            'key' => 'rebalance',
            'type' => 'rebalance_cluster',
            'operationType' => 'cluster.rebalance',
            'resourceType' => 'cluster',
            'resourceId' => $cluster->id,
            'siteId' => $cluster->siteId,
            'input' => ['clusterId' => $cluster->id, 'reason' => $reason, 'mode' => $mode, 'moveCount' => count($moves)],
        ]];
        if ($moves !== [] && $mode === 'live') {
            $this->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_LIVE_MIGRATION);
        }
        foreach ($moves as $index => $move) {
            $vm = $move['vm'];
            $steps[] = [
                'key' => 'migrate-' . ($index + 1),
                'type' => 'migrate_vm',
                'operationType' => 'virtual_machine.migrate',
                'resourceType' => 'virtual_machine',
                'resourceId' => $vm->id,
                'siteId' => $cluster->siteId,
                'dependsOn' => ['rebalance'],
                'input' => [
                    'sourceHostId' => $move['sourceHostId'], 'targetHostId' => $move['targetHostId'],
                    'mode' => $mode, 'reason' => $reason, 'currentState' => $vm->state,
                    'hostEpoch' => $hosts[$move['sourceHostId']]->hostEpoch,
                ],
            ];
        }
        $plan = $plans->createPlan($ctx, [
            'type' => 'cluster_rebalance',
            'resourceType' => 'cluster',
            'resourceId' => $cluster->id,
            'siteId' => $cluster->siteId,
            'desiredGeneration' => max(1, $cluster->desiredGeneration + 1),
            'maintenanceWindow' => $window,
            'input' => ['clusterId' => $cluster->id, 'reason' => $reason, 'mode' => $mode, 'moveCount' => count($moves)],
            'rollbackOnFailure' => false,
            'steps' => $steps,
        ]);
        $fresh = $this->repo->findCluster($cluster->id) ?? $cluster;
        return $this->clusterView($ctx, $fresh) + ['plan' => $plan];
    }

    private function assertHostEpochPayload(SkywriterKvmHostDTO $host, array $payload): void
    {
        if (!array_key_exists('hostEpoch', $payload) || $payload['hostEpoch'] === null || $payload['hostEpoch'] === '') {
            return;
        }
        $raw = $payload['hostEpoch'];
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1)) {
            throw HttpException::validation(['hostEpoch' => 'Host epoch must be a non-negative integer.']);
        }
        $received = max(0, (int) $raw);
        if ($received !== $host->hostEpoch) {
            throw HttpException::conflict('The Skywriter host agent callback belongs to an older host epoch.', 'stale_host_epoch', [
                'hostId' => $host->id, 'expectedHostEpoch' => $host->hostEpoch, 'receivedHostEpoch' => $received,
            ]);
        }
    }

    /** @param array<string, mixed> $payload */
    private function applyMobilityProjection(AuthContextDTO $ctx, SkywriterOperationDTO $operation, string $status, array $payload): void
    {
        $observed = is_array($payload['observed'] ?? null) ? $payload['observed'] : (is_array($payload['result']['observed'] ?? null) ? $payload['result']['observed'] : []);
        $now = Dates::now();
        if (in_array($operation->type, ['host.reimage', 'host.upgrade', 'host.rollback'], true)) {
            $host = $this->repo->findHost($operation->resourceId);
            if ($host === null) return;
            if ($status === 'succeeded') {
                $previousState = $host->state;
                $host->state = 'ready';
                $host->drainState = 'none';
                $host->maintenanceWindow = [];
                $host->maintenanceReason = '';
                $host->drainStartedAt = null;
                $host->drainedAt = null;
                $host->hostEpoch = max(1, $host->hostEpoch + 1);
                $host->desiredGeneration = max($host->desiredGeneration + 1, (int) $operation->desiredGeneration);
                $host->lastError = null;
                $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $host->updatedAt = $now;
                $this->repo->saveHost($host);
                $this->publish($ctx, 'host.transitioned', [
                    'hostId' => $host->id, 'hostName' => $host->name, 'siteId' => $host->siteId,
                    'previousState' => $previousState, 'state' => 'ready', 'operationType' => $operation->type,
                    'desiredGeneration' => $host->desiredGeneration, 'observedGeneration' => $host->observedGeneration,
                ], 'host-transitioned-' . $host->id . '-g' . $host->desiredGeneration);
                $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
                    'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
                    'status' => 'ready', 'provenance' => $operation->type,
                ]);
            } elseif (in_array($status, ['failed', 'cancelled'], true)) {
                $host->providerStatus = 'failed';
                $host->drainState = 'failed';
                $host->lastError = $operation->error !== '' ? $operation->error : 'Host upgrade ' . $status . '.';
                $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $host->updatedAt = $now;
                $this->repo->saveHost($host);
            }
            return;
        }
        if ($operation->type === 'virtual_machine.delete') {
            $vm = $this->repo->findVm($operation->tenantId, $operation->resourceId);
            if ($vm === null) return;
            if ($status === 'succeeded') {
                if ($vm->state !== 'deleted') {
                    $vm->state = 'deleted'; $vm->observedState = 'deleted'; $vm->providerStatus = 'succeeded';
                    $vm->updatedAt = $now; $this->repo->saveVm($vm);
                    $this->publish($ctx, 'virtual_machine.deleted', $this->vmEventPayload($vm), 'virtual-machine-deleted-' . $vm->id);
                }
                $this->syncCmdbVm($ctx, $vm, 'virtual_machine.delete', false, ['siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => $vm->observedHostId !== '' ? $vm->observedHostId : (string) ($vm->hostId ?? ''), 'status' => $vm->state]);
            } elseif (in_array($status, ['failed', 'cancelled'], true)) {
                $vm->lastError = $operation->error !== '' ? $operation->error : 'Virtual machine delete ' . $status . '.';
                $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = $now; $this->repo->saveVm($vm);
            }
            return;
        }
        if ($operation->type === 'virtual_machine.stop') {
            $vm = $this->repo->findVm($operation->tenantId, $operation->resourceId);
            if ($vm === null) return;
            if ($status === 'succeeded') {
                if ($vm->state !== 'stopped') {
                    $previous = $vm->state;
                    $vm->state = 'stopped';
                    $vm->desiredGeneration = max($vm->desiredGeneration + 1, (int) $operation->desiredGeneration);
                    $vm->observedState = 'stopped';
                    $vm->lastError = null;
                    $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = $now;
                    $this->repo->saveVm($vm);
                    $this->publish($ctx, 'virtual_machine.transitioned', [
                        'virtualMachineId' => $vm->id, 'virtualMachineName' => $vm->name, 'siteId' => $vm->siteId,
                        'previousState' => $previous, 'state' => 'stopped', 'operationType' => 'virtual_machine.stop',
                        'desiredGeneration' => $vm->desiredGeneration, 'observedGeneration' => $vm->observedGeneration,
                    ], 'vm-transitioned-' . $vm->id . '-g' . $vm->desiredGeneration);
                }
                $hostId = trim((string) ($operation->input['hostId'] ?? ($vm->hostId ?? '')));
                if ($hostId !== '') $this->refreshHostDrainState($ctx, $hostId);
            } elseif (in_array($status, ['failed', 'cancelled'], true)) {
                $vm->lastError = $operation->error !== '' ? $operation->error : 'Virtual machine stop ' . $status . '.';
                $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = $now;
                $this->repo->saveVm($vm);
            }
            return;
        }
        if (in_array($operation->type, ['virtual_machine.migrate', 'virtual_machine.evict'], true)) {
            $vm = $this->repo->findVm($operation->tenantId, $operation->resourceId);
            if ($vm === null) return;
            $migration = is_array($observed['migration'] ?? null) ? $observed['migration'] : (is_array($payload['migration'] ?? null) ? $payload['migration'] : []);
            $sourceHostRaw = $operation->input['sourceHostId'] ?? $migration['sourceHostId'] ?? $vm->migrationSourceHostId ?? '';
            $sourceHostId = trim((string) $sourceHostRaw);
            $targetHostRaw = $operation->input['targetHostId']
                ?? $observed['observedHostId']
                ?? $payload['observedHostId']
                ?? $migration['targetHostId']
                ?? $vm->migrationTargetHostId
                ?? '';
            $targetHostId = trim((string) $targetHostRaw);
            $modeRaw = $operation->input['mode'] ?? $migration['mode'] ?? ($vm->migrationMode !== '' ? $vm->migrationMode : 'live');
            $mode = trim((string) $modeRaw);
            $vm->migrationMode = $mode;
            $vm->migrationSourceHostId = $sourceHostId !== '' ? $sourceHostId : null;
            $vm->migrationTargetHostId = $targetHostId !== '' ? $targetHostId : null;
            $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = $now;
            if ($status === 'succeeded') {
                $oldHostId = (string) ($vm->hostId ?? '');
                if ($targetHostId !== '') {
                    $vm->hostId = $targetHostId;
                    $vm->observedHostId = $targetHostId;
                    $targetHost = $this->repo->findHost($targetHostId);
                    if ($targetHost !== null && $targetHost->clusterId !== null) $vm->clusterId = $targetHost->clusterId;
                    if ($oldHostId !== $targetHostId) $vm->desiredGeneration = max($vm->desiredGeneration + 1, (int) $operation->desiredGeneration);
                }
                $vm->migrationState = 'migrated';
                $vm->migrationProgress = 100;
                $vm->migrationCompletedAt = $now;
                if ($vm->migrationStartedAt === null || $vm->migrationStartedAt === '') $vm->migrationStartedAt = $now;
                $vm->lastError = null;
                $this->repo->saveVm($vm);
                $this->publish($ctx, $operation->type === 'virtual_machine.evict' ? 'virtual_machine.evacuated' : 'virtual_machine.migrated', $this->vmEventPayload($vm) + [
                    'sourceHostId' => $sourceHostId, 'targetHostId' => $targetHostId, 'migrationMode' => $mode, 'operationType' => $operation->type,
                ], $operation->type . '-' . $vm->id . '-' . $targetHostId . '-' . $now);
                $this->syncLinkedCiPlacement($ctx, $vm->ciId, 'virtual_machine', $vm->id, [
                    'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => $targetHostId,
                    'status' => 'migrated', 'provenance' => $operation->type,
                ]);
                if ($sourceHostId !== '') $this->refreshHostDrainState($ctx, $sourceHostId);
            } elseif (in_array($status, ['failed', 'cancelled'], true)) {
                $vm->migrationState = $status === 'cancelled' ? 'cancelled' : 'failed';
                $vm->migrationProgress = 0;
                $vm->migrationCompletedAt = $now;
                $vm->lastError = $operation->error !== '' ? $operation->error : 'Migration ' . $status . '.';
                $this->repo->saveVm($vm);
                $this->publish($ctx, 'virtual_machine.migration_failed', $this->vmEventPayload($vm) + [
                    'sourceHostId' => $sourceHostId, 'targetHostId' => $targetHostId, 'migrationMode' => $mode, 'operationType' => $operation->type, 'status' => $status,
                ], $operation->type . '-failed-' . $vm->id . '-' . $now);
                $this->syncLinkedCiPlacement($ctx, $vm->ciId, 'virtual_machine', $vm->id, [
                    'siteId' => $vm->siteId, 'clusterId' => (string) ($vm->clusterId ?? ''), 'hostId' => $sourceHostId,
                    'status' => $vm->migrationState, 'provenance' => $operation->type,
                ]);
            }
            return;
        }
        if (in_array($operation->type, ['host.drain', 'host.evict'], true)) {
            $host = $this->repo->findHost($operation->resourceId);
            if ($host === null) return;
            if ($status === 'succeeded') {
                $policy = trim((string) ($operation->input['drainPolicy'] ?? ''));
                $leaveWorkloads = $policy === 'leave';
                $host->state = 'maintenance';
                $host->providerStatus = 'maintenance';
                $finalDrainState = $operation->type === 'host.evict' ? 'evacuated' : 'drained';
                $host->drainState = $leaveWorkloads ? $finalDrainState : ($operation->type === 'host.evict' ? 'evacuating' : 'draining');
                $window = is_array($operation->input['maintenanceWindow'] ?? null) ? $operation->input['maintenanceWindow'] : [];
                $host->maintenanceWindow = $window;
                $host->maintenanceReason = trim((string) ($operation->input['reason'] ?? 'maintenance'));
                $host->drainTimeoutSeconds = max(1, (int) ($operation->input['drainTimeoutSeconds'] ?? $host->drainTimeoutSeconds));
                $host->drainStartedAt = $now;
                $host->drainedAt = $leaveWorkloads ? $now : null;
                $host->hostEpoch = max(1, $host->hostEpoch + 1);
                $host->desiredGeneration = max($host->desiredGeneration + 1, (int) $operation->desiredGeneration);
                $host->lastError = null;
                $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $host->updatedAt = $now;
                $this->repo->saveHost($host);
                $this->publish($ctx, $operation->type === 'host.evict' ? 'host.evacuated' : 'host.drained', $this->hostEventPayload($host) + [
                    'drainState' => $host->drainState, 'maintenanceReason' => $host->maintenanceReason, 'maintenanceWindow' => $host->maintenanceWindow,
                ], $operation->type . '-' . $host->id . '-' . $now);
                $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
                    'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
                    'status' => $host->drainState, 'provenance' => $operation->type,
                ]);
                if (!$leaveWorkloads) $this->refreshHostDrainState($ctx, $host->id);
            } elseif (in_array($status, ['failed', 'cancelled'], true)) {
                $host->drainState = 'failed';
                $host->lastError = $operation->error !== '' ? $operation->error : 'Host maintenance ' . $status . '.';
                $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $host->updatedAt = $now;
                $this->repo->saveHost($host);
            }
            return;
        }
        if ($operation->type === 'host.resume') {
            $host = $this->repo->findHost($operation->resourceId);
            if ($host === null) return;
            if ($status === 'succeeded') {
                $host->state = trim((string) ($operation->input['state'] ?? 'available')) ?: 'available';
                $host->providerStatus = $host->state;
                $host->drainState = 'none';
                $host->maintenanceWindow = [];
                $host->maintenanceReason = '';
                $host->drainStartedAt = null;
                $host->drainedAt = null;
                $host->hostEpoch = max(1, $host->hostEpoch + 1);
                $host->desiredGeneration = max($host->desiredGeneration + 1, (int) $operation->desiredGeneration);
                $host->lastError = null;
                $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $host->updatedAt = $now;
                $this->repo->saveHost($host);
                $this->publish($ctx, 'host.resumed', $this->hostEventPayload($host) + ['drainState' => 'none'], 'host-resumed-' . $host->id . '-' . $now);
                $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
                    'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
                    'status' => $host->state, 'provenance' => 'host.resume',
                ]);
            }
            return;
        }
        if ($operation->type === 'host.replace') {
            $old = $this->repo->findHost($operation->resourceId);
            if ($old === null) return;
            $replacementId = trim((string) ($operation->input['replacementHostId'] ?? ($observed['replacementHostId'] ?? ($payload['replacementHostId'] ?? ''))));
            $replacement = $replacementId !== '' ? $this->repo->findHost($replacementId) : null;
            if ($status === 'succeeded' && $replacement !== null) {
                $old->state = 'retired';
                $old->providerStatus = 'retired';
                $old->fenced = true;
                $old->fencingEpoch = max(1, $old->fencingEpoch + 1);
                $old->hostEpoch = max(1, $old->hostEpoch + 1);
                $old->fencingReason = 'replacement';
                $old->drainState = 'evacuated';
                $old->drainedAt = $now;
                $old->replacedByHostId = $replacement->id;
                $old->replacedAt = $now;
                $old->lastError = null;
                $old->desiredGeneration = max($old->desiredGeneration + 1, (int) $operation->desiredGeneration);
                $old->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $old->updatedAt = $now;
                $this->repo->saveHost($old);
                $replacement->replacesHostId = $old->id;
                $replacement->hostEpoch = max(1, $replacement->hostEpoch + 1);
                $replacement->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $replacement->updatedAt = $now;
                $this->repo->saveHost($replacement);
                $this->publish($ctx, 'host.replaced', $this->hostEventPayload($old) + [
                    'replacementHostId' => $replacement->id, 'fenced' => true, 'fencingEpoch' => $old->fencingEpoch,
                ], 'host-replaced-' . $old->id . '-' . $replacement->id . '-' . $now);
                $this->syncLinkedCiPlacement($ctx, $old->ciId, 'host', $old->id, [
                    'siteId' => $old->siteId, 'clusterId' => (string) ($old->clusterId ?? ''), 'hostId' => $replacement->id,
                    'status' => 'replaced', 'provenance' => 'host.replace',
                ]);
                $this->syncLinkedCiPlacement($ctx, $replacement->ciId, 'host', $replacement->id, [
                    'siteId' => $replacement->siteId, 'clusterId' => (string) ($replacement->clusterId ?? ''), 'hostId' => $replacement->id,
                    'status' => $replacement->state, 'provenance' => 'host.replace',
                ]);
            }
            return;
        }
        if ($operation->type === 'cluster.rebalance' && $status === 'succeeded') {
            $cluster = $this->repo->findCluster($operation->resourceId);
            if ($cluster !== null) {
                $cluster->providerStatus = 'succeeded';
                $cluster->observedGeneration = max($cluster->observedGeneration, (int) $operation->observedGeneration);
                $cluster->lastObservedAt = $now;
                $cluster->lastError = null;
                $cluster->updatedAt = $now;
                $this->repo->saveCluster($cluster);
                $this->publish($ctx, 'cluster.rebalanced', ['clusterId' => $cluster->id, 'clusterName' => $cluster->name, 'siteId' => $cluster->siteId, 'reason' => (string) ($operation->input['reason'] ?? 'rebalance'), 'mode' => (string) ($operation->input['mode'] ?? 'live')], 'cluster-rebalanced-' . $cluster->id . '-' . $now);
            }
        }
    }

    private function refreshHostDrainState(AuthContextDTO $ctx, string $hostId): void
    {
        $host = $this->repo->findHost($hostId);
        if ($host === null) return;
        if (!in_array($host->drainState, ['draining', 'evacuating'], true)) return;
        $remaining = array_values(array_filter(
            $this->vmsAssignedToHost($hostId),
            static fn (SkywriterVirtualMachineDTO $vm): bool => $vm->state !== 'stopped'
        ));
        if ($remaining !== []) return;
        $targetState = $host->drainState === 'evacuating' ? 'evacuated' : 'drained';
        $now = Dates::now();
        $host->drainState = $targetState;
        $host->drainedAt = $now;
        $host->updatedAt = $now;
        $this->repo->saveHost($host);
        $this->publish($ctx, $targetState === 'evacuated' ? 'host.evacuated' : 'host.drained', $this->hostEventPayload($host) + ['drainState' => $targetState, 'drainedAt' => $now], 'host-drain-state-' . $host->id . '-' . $targetState);
        $this->syncLinkedCiPlacement($ctx, $host->ciId, 'host', $host->id, [
            'siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id,
            'status' => $targetState, 'provenance' => 'host.drain',
        ]);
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
        $image->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
        $config->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
    public function listStorageClusters(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadStorageFleet($ctx, 'skywriter_storage_cluster');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $backend = trim((string) ($filters['backend'] ?? ''));
        $siteNames = $this->siteNameMap();
        $items = [];
        foreach ($this->repo->storageClusters() as $cluster) {
            if ($siteId !== '' && $cluster->siteId !== $siteId) continue;
            if ($status !== '' && $cluster->status !== $status) continue;
            if ($backend !== '' && $cluster->backend !== $backend) continue;
            $haystack = strtolower($cluster->name . ' ' . $cluster->description . ' ' . ($siteNames[$cluster->siteId] ?? ''));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->storageClusterView($ctx, $cluster);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'siteId' => $siteId, 'status' => $status, 'backend' => $backend],
            'permissions' => ['canManageStorage' => SkywriterPolicies::storageFleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showStorageCluster(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadStorageFleet($ctx, 'skywriter_storage_cluster');
        $cluster = $this->findStorageClusterOrFail($id);
        $view = $this->storageClusterView($ctx, $cluster);
        $view['pools'] = array_values(array_map(
            fn (SkywriterStoragePoolDTO $pool): array => $this->storagePoolView($ctx, $pool),
            array_filter($this->repo->storagePools(), static fn (SkywriterStoragePoolDTO $pool): bool => $pool->storageClusterId === $cluster->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createStorageCluster(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_cluster');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $backend = strtolower(trim((string) ($input['backend'] ?? 'ceph')));
        $description = trim((string) ($input['description'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $this->validateFleetName($name, $errors, 'name');
        if ($siteId === '' || $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        if (!in_array($backend, $this->configIds('storageBackends', ['ceph', 'rbd', 'local']), true)) $errors['backend'] = 'Select a valid storage backend.';
        if (!in_array($status, SkywriterStorageClusterDTO::STATUSES, true)) $errors['status'] = 'Select a valid storage cluster status.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($name !== '' && $siteId !== '') {
            foreach ($this->repo->storageClusters() as $existing) {
                if ($existing->siteId === $siteId && strcasecmp($existing->name, $name) === 0) {
                    $errors['name'] = 'A storage cluster with this display name already exists at this site.';
                    break;
                }
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $cluster = new SkywriterStorageClusterDTO(
            id: Ids::new('swstc'), name: $name, siteId: $siteId, backend: $backend,
            description: $description, status: $status, providerStatus: 'pending',
            desiredGeneration: 1, observedGeneration: 0, createdBy: $actorId, updatedBy: $actorId,
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveStorageCluster($cluster);
        $this->publish($ctx, 'storage_cluster.created', [
            'storageClusterId' => $cluster->id, 'storageClusterName' => $cluster->name,
            'siteId' => $cluster->siteId, 'backend' => $cluster->backend, 'status' => $cluster->status,
            'desiredGeneration' => $cluster->desiredGeneration,
        ], 'storage-cluster-created-' . $cluster->id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.cluster.create', 'siteId' => $cluster->siteId,
            'resourceType' => 'storage_cluster', 'resourceId' => $cluster->id,
            'desiredGeneration' => $cluster->desiredGeneration,
            'idempotencyKey' => 'storage-cluster-create-' . $cluster->id,
            'input' => ['name' => $cluster->name, 'siteId' => $cluster->siteId, 'backend' => $cluster->backend],
        ], false);
        $fresh = $this->repo->findStorageCluster($cluster->id) ?? $cluster;
        return $this->storageClusterView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateStorageCluster(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_cluster');
        $cluster = $this->findStorageClusterOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $cluster->name = trim((string) $input['name']);
            $this->validateFleetName($cluster->name, $errors, 'name');
            foreach ($this->repo->storageClusters() as $existing) {
                if ($existing->id !== $cluster->id && $existing->siteId === $cluster->siteId && strcasecmp($existing->name, $cluster->name) === 0) {
                    $errors['name'] = 'A storage cluster with this display name already exists at this site.';
                    break;
                }
            }
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) $input['siteId']);
            if ($siteId === '' || $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
            elseif ($siteId !== $cluster->siteId) {
                foreach ($this->repo->storagePools() as $pool) {
                    if ($pool->storageClusterId === $cluster->id) { $errors['siteId'] = 'Move or remove storage pools before moving the cluster to another site.'; break; }
                }
                if (!isset($errors['siteId'])) $cluster->siteId = $siteId;
            }
        }
        if (array_key_exists('backend', $input)) {
            $backend = strtolower(trim((string) $input['backend']));
            if (!in_array($backend, $this->configIds('storageBackends', ['ceph', 'rbd', 'local']), true)) $errors['backend'] = 'Select a valid storage backend.';
            else $cluster->backend = $backend;
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterStorageClusterDTO::STATUSES, true)) $errors['status'] = 'Select a valid storage cluster status.';
            else $cluster->status = $status;
        }
        if (array_key_exists('description', $input)) {
            $cluster->description = trim((string) $input['description']);
            if (mb_strlen($cluster->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $cluster->desiredGeneration++;
        $cluster->providerStatus = 'pending'; $cluster->lastError = null;
        $cluster->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $cluster->updatedAt = Dates::now();
        $this->repo->saveStorageCluster($cluster);
        $this->publish($ctx, 'storage_cluster.updated', [
            'storageClusterId' => $cluster->id, 'storageClusterName' => $cluster->name,
            'siteId' => $cluster->siteId, 'backend' => $cluster->backend, 'status' => $cluster->status,
            'desiredGeneration' => $cluster->desiredGeneration,
        ], 'storage-cluster-updated-' . $cluster->id . '-g' . $cluster->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.cluster.update', 'siteId' => $cluster->siteId,
            'resourceType' => 'storage_cluster', 'resourceId' => $cluster->id,
            'desiredGeneration' => $cluster->desiredGeneration,
            'idempotencyKey' => 'storage-cluster-update-' . $cluster->id . '-g' . $cluster->desiredGeneration,
            'input' => ['name' => $cluster->name, 'siteId' => $cluster->siteId, 'backend' => $cluster->backend, 'status' => $cluster->status],
        ], false);
        $fresh = $this->repo->findStorageCluster($cluster->id) ?? $cluster;
        return $this->storageClusterView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteStorageCluster(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_cluster');
        $cluster = $this->findStorageClusterOrFail($id);
        foreach ($this->repo->storagePools() as $pool) {
            if ($pool->storageClusterId === $cluster->id) {
                throw HttpException::conflict('Delete or move storage pools before deleting this Skywriter storage cluster.', 'skywriter_storage_cluster_in_use');
            }
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.cluster.delete', 'siteId' => $cluster->siteId,
            'resourceType' => 'storage_cluster', 'resourceId' => $cluster->id,
            'desiredGeneration' => $cluster->desiredGeneration,
            'idempotencyKey' => 'storage-cluster-delete-' . $cluster->id,
            'input' => ['name' => $cluster->name, 'siteId' => $cluster->siteId, 'backend' => $cluster->backend],
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            $this->repo->deleteStorageCluster($cluster->id);
            $this->publish($ctx, 'storage_cluster.deleted', [
                'storageClusterId' => $cluster->id, 'storageClusterName' => $cluster->name,
                'siteId' => $cluster->siteId, 'backend' => $cluster->backend, 'status' => 'deleted',
            ], 'storage-cluster-deleted-' . $cluster->id);
        }
        return ['id' => $cluster->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listStoragePools(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadStorageFleet($ctx, 'skywriter_storage_pool');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $clusterId = trim((string) ($filters['storageClusterId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $deviceClass = trim((string) ($filters['deviceClass'] ?? ''));
        $clusterNames = [];
        foreach ($this->repo->storageClusters() as $cluster) $clusterNames[$cluster->id] = $cluster->name . ' ' . ($this->repo->findSite($cluster->siteId)?->name ?? '');
        $items = [];
        foreach ($this->repo->storagePools() as $pool) {
            if ($clusterId !== '' && $pool->storageClusterId !== $clusterId) continue;
            if ($status !== '' && $pool->status !== $status) continue;
            if ($deviceClass !== '' && $pool->deviceClass !== $deviceClass) continue;
            $haystack = strtolower($pool->name . ' ' . $pool->description . ' ' . $pool->placementPolicy . ' ' . ($clusterNames[$pool->storageClusterId] ?? ''));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->storagePoolView($ctx, $pool);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'storageClusterId' => $clusterId, 'status' => $status, 'deviceClass' => $deviceClass],
            'permissions' => ['canManageStorage' => SkywriterPolicies::storageFleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showStoragePool(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadStorageFleet($ctx, 'skywriter_storage_pool');
        $pool = $this->findStoragePoolOrFail($id);
        $view = $this->storagePoolView($ctx, $pool);
        $view['volumes'] = array_values(array_map(
            fn (SkywriterVolumeDTO $volume): array => $this->volumeView($ctx, $volume),
            array_filter($this->repo->volumesForTenant($ctx->tenant->id), static fn (SkywriterVolumeDTO $volume): bool => $volume->storagePoolId === $pool->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createStoragePool(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_pool');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $clusterId = trim((string) ($input['storageClusterId'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $deviceClass = strtolower(trim((string) ($input['deviceClass'] ?? 'ssd')));
        $replication = (int) ($input['replication'] ?? 3);
        $capacityGiB = (int) ($input['capacityGiB'] ?? 0);
        $placementPolicy = trim((string) ($input['placementPolicy'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $cluster = $clusterId !== '' ? $this->repo->findStorageCluster($clusterId) : null;
        $this->validateFleetName($name, $errors, 'name');
        if ($cluster === null) $errors['storageClusterId'] = 'Choose an existing Skywriter storage cluster.';
        if (!in_array($deviceClass, $this->configIds('storageDeviceClasses', SkywriterStoragePoolDTO::DEVICE_CLASSES), true)) $errors['deviceClass'] = 'Select a valid storage device class.';
        if ($replication < 1 || $replication > 6) $errors['replication'] = 'Replication factor must be between 1 and 6.';
        if ($capacityGiB < 0 || $capacityGiB > 100000000) $errors['capacityGiB'] = 'Capacity must be between 0 and 100000000 GiB.';
        if (mb_strlen($placementPolicy) > 500) $errors['placementPolicy'] = 'Placement policy must be 500 characters or fewer.';
        if (!in_array($status, SkywriterStoragePoolDTO::STATUSES, true)) $errors['status'] = 'Select a valid storage pool status.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($name !== '' && $cluster !== null) {
            foreach ($this->repo->storagePools() as $existing) {
                if ($existing->storageClusterId === $cluster->id && strcasecmp($existing->name, $name) === 0) {
                    $errors['name'] = 'A storage pool with this display name already exists in this storage cluster.';
                    break;
                }
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $pool = new SkywriterStoragePoolDTO(
            id: Ids::new('swsp'), name: $name, storageClusterId: $cluster->id, description: $description,
            deviceClass: $deviceClass, replication: $replication, capacityGiB: $capacityGiB,
            placementPolicy: $placementPolicy, status: $status, providerStatus: 'pending',
            desiredGeneration: 1, observedGeneration: 0, createdBy: $actorId, updatedBy: $actorId,
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveStoragePool($pool);
        $this->publish($ctx, 'storage_pool.created', [
            'storagePoolId' => $pool->id, 'storagePoolName' => $pool->name, 'storageClusterId' => $pool->storageClusterId,
            'siteId' => $cluster->siteId, 'deviceClass' => $pool->deviceClass, 'status' => $pool->status,
            'desiredGeneration' => $pool->desiredGeneration,
        ], 'storage-pool-created-' . $pool->id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.pool.create', 'siteId' => $cluster->siteId,
            'resourceType' => 'storage_pool', 'resourceId' => $pool->id,
            'desiredGeneration' => $pool->desiredGeneration,
            'idempotencyKey' => 'storage-pool-create-' . $pool->id,
            'input' => ['name' => $pool->name, 'storageClusterId' => $pool->storageClusterId, 'deviceClass' => $pool->deviceClass, 'replication' => $pool->replication, 'capacityGiB' => $pool->capacityGiB, 'placementPolicy' => $pool->placementPolicy],
        ], false);
        $fresh = $this->repo->findStoragePool($pool->id) ?? $pool;
        return $this->storagePoolView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateStoragePool(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_pool');
        $pool = $this->findStoragePoolOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $pool->name = trim((string) $input['name']);
            $this->validateFleetName($pool->name, $errors, 'name');
            foreach ($this->repo->storagePools() as $existing) {
                if ($existing->id !== $pool->id && $existing->storageClusterId === $pool->storageClusterId && strcasecmp($existing->name, $pool->name) === 0) {
                    $errors['name'] = 'A storage pool with this display name already exists in this storage cluster.';
                    break;
                }
            }
        }
        if (array_key_exists('storageClusterId', $input)) {
            $clusterId = trim((string) $input['storageClusterId']);
            $cluster = $this->repo->findStorageCluster($clusterId);
            if ($cluster === null) $errors['storageClusterId'] = 'Choose an existing Skywriter storage cluster.';
            elseif ($clusterId !== $pool->storageClusterId) {
                $existingVolumes = array_filter($this->repo->volumesForTenant($ctx->tenant->id), static fn (SkywriterVolumeDTO $v): bool => $v->storagePoolId === $pool->id);
                if ($existingVolumes !== []) $errors['storageClusterId'] = 'Move or remove volumes before moving the pool to another cluster.';
                else $pool->storageClusterId = $clusterId;
            }
        }
        if (array_key_exists('deviceClass', $input)) {
            $deviceClass = strtolower(trim((string) $input['deviceClass']));
            if (!in_array($deviceClass, $this->configIds('storageDeviceClasses', SkywriterStoragePoolDTO::DEVICE_CLASSES), true)) $errors['deviceClass'] = 'Select a valid storage device class.';
            else $pool->deviceClass = $deviceClass;
        }
        if (array_key_exists('replication', $input)) {
            $rep = (int) $input['replication'];
            if ($rep < 1 || $rep > 6) $errors['replication'] = 'Replication factor must be between 1 and 6.';
            else $pool->replication = $rep;
        }
        if (array_key_exists('capacityGiB', $input)) {
            $cap = (int) $input['capacityGiB'];
            if ($cap < 0 || $cap > 100000000) $errors['capacityGiB'] = 'Capacity must be between 0 and 100000000 GiB.';
            else $pool->capacityGiB = $cap;
        }
        if (array_key_exists('placementPolicy', $input)) {
            $pool->placementPolicy = trim((string) $input['placementPolicy']);
            if (mb_strlen($pool->placementPolicy) > 500) $errors['placementPolicy'] = 'Placement policy must be 500 characters or fewer.';
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterStoragePoolDTO::STATUSES, true)) $errors['status'] = 'Select a valid storage pool status.';
            else $pool->status = $status;
        }
        if (array_key_exists('description', $input)) {
            $pool->description = trim((string) $input['description']);
            if (mb_strlen($pool->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $pool->desiredGeneration++;
        $pool->providerStatus = 'pending'; $pool->lastError = null;
        $pool->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $pool->updatedAt = Dates::now();
        $this->repo->saveStoragePool($pool);
        $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
        $this->publish($ctx, 'storage_pool.updated', [
            'storagePoolId' => $pool->id, 'storagePoolName' => $pool->name, 'storageClusterId' => $pool->storageClusterId,
            'siteId' => $cluster?->siteId ?? '', 'deviceClass' => $pool->deviceClass, 'status' => $pool->status,
            'desiredGeneration' => $pool->desiredGeneration,
        ], 'storage-pool-updated-' . $pool->id . '-g' . $pool->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.pool.update', 'siteId' => $cluster?->siteId ?? '',
            'resourceType' => 'storage_pool', 'resourceId' => $pool->id,
            'desiredGeneration' => $pool->desiredGeneration,
            'idempotencyKey' => 'storage-pool-update-' . $pool->id . '-g' . $pool->desiredGeneration,
            'input' => ['name' => $pool->name, 'storageClusterId' => $pool->storageClusterId, 'deviceClass' => $pool->deviceClass, 'replication' => $pool->replication, 'capacityGiB' => $pool->capacityGiB, 'placementPolicy' => $pool->placementPolicy, 'status' => $pool->status],
        ], false);
        $fresh = $this->repo->findStoragePool($pool->id) ?? $pool;
        return $this->storagePoolView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteStoragePool(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageStorageFleet($ctx, 'skywriter_storage_pool');
        $pool = $this->findStoragePoolOrFail($id);
        $gateCluster = $this->repo->findStorageCluster($pool->storageClusterId);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'storageGates', 'poolDelete', $input, ['operationType' => 'storage.pool.delete', 'siteId' => $gateCluster?->siteId ?? '', 'resourceType' => 'storage_pool', 'resourceId' => $pool->id, 'desiredGeneration' => $pool->desiredGeneration, 'input' => ['name' => $pool->name]]);
        $tenantId = $ctx->tenant->id;
        $referencing = array_values(array_filter($this->repo->volumesForTenant($tenantId), static fn (SkywriterVolumeDTO $v): bool => $v->storagePoolId === $pool->id));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        if ($referencing !== []) {
            $this->assertInUseDestructive($input, 'poolDelete', 'skywriter_storage_pool_in_use', 'Storage pool still has volumes; move or delete them first.', ['storagePoolId' => $pool->id]);
        }
        $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.pool.delete', 'siteId' => $cluster?->siteId ?? '',
            'resourceType' => 'storage_pool', 'resourceId' => $pool->id,
            'desiredGeneration' => $pool->desiredGeneration,
            'idempotencyKey' => 'storage-pool-delete-' . $pool->id,
            'input' => ['name' => $pool->name, 'storageClusterId' => $pool->storageClusterId, 'force' => $force, 'approvalRef' => $approvalRef],
            'approvalRef' => $approvalRef,
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force && $referencing !== []) {
                foreach ($referencing as $volume) {
                    foreach ($this->repo->snapshotsForTenant($tenantId) as $snapshot) {
                        if ($snapshot->volumeId === $volume->id) $this->repo->deleteSnapshot($tenantId, $snapshot->id);
                    }
                    $this->repo->deleteVolume($tenantId, $volume->id);
                }
            }
            $this->repo->deleteStoragePool($pool->id);
            $this->publish($ctx, 'storage_pool.deleted', [
                'storagePoolId' => $pool->id, 'storagePoolName' => $pool->name,
                'storageClusterId' => $pool->storageClusterId, 'siteId' => $cluster?->siteId ?? '', 'status' => 'deleted',
            ], 'storage-pool-deleted-' . $pool->id);
        }
        return ['id' => $pool->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listFabricProfiles(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_fabric_profile');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $provider = trim((string) ($filters['provider'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->fabricProfiles() as $profile) {
            if ($provider !== '' && $profile->provider !== $provider) continue;
            if ($status !== '' && $profile->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower($profile->name . ' ' . $profile->description . ' ' . $profile->provider), $search)) continue;
            $items[] = $this->fabricProfileView($ctx, $profile);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'provider' => $provider, 'status' => $status],
            'permissions' => ['canManageNetworks' => SkywriterPolicies::networkFleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showFabricProfile(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_fabric_profile');
        $profile = $this->findFabricProfileOrFail($id);
        $view = $this->fabricProfileView($ctx, $profile);
        $view['networks'] = array_values(array_map(
            fn (SkywriterNetworkDTO $network): array => $this->networkView($ctx, $network),
            array_filter($this->repo->networks(), static fn (SkywriterNetworkDTO $network): bool => $network->fabricProfileId === $profile->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createFabricProfile(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_fabric_profile');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $provider = strtolower(trim((string) ($input['provider'] ?? 'ovn')));
        $description = trim((string) ($input['description'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $this->validateFleetName($name, $errors, 'name');
        if (!in_array($provider, $this->configIds('fabricProviders', ['ovn', 'ovs', 'vlan']), true)) $errors['provider'] = 'Select a valid fabric provider.';
        if (!in_array($status, SkywriterFabricProfileDTO::STATUSES, true)) $errors['status'] = 'Select a valid fabric profile status.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        foreach ($this->repo->fabricProfiles() as $existing) {
            if ($name !== '' && strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A fabric profile with this display name already exists.'; break; }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $profile = new SkywriterFabricProfileDTO(
            id: Ids::new('swfp'), name: $name, provider: $provider, description: $description, status: $status,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveFabricProfile($profile);
        $this->publish($ctx, 'fabric_profile.created', [
            'fabricProfileId' => $profile->id, 'fabricProfileName' => $profile->name, 'provider' => $profile->provider, 'status' => $profile->status,
        ], 'fabric-profile-created-' . $profile->id);
        return $this->fabricProfileView($ctx, $profile);
    }

    /** @return array<string, mixed> */
    public function updateFabricProfile(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_fabric_profile');
        $profile = $this->findFabricProfileOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $profile->name = trim((string) $input['name']);
            $this->validateFleetName($profile->name, $errors, 'name');
            foreach ($this->repo->fabricProfiles() as $existing) {
                if ($existing->id !== $profile->id && strcasecmp($existing->name, $profile->name) === 0) { $errors['name'] = 'A fabric profile with this display name already exists.'; break; }
            }
        }
        if (array_key_exists('provider', $input)) {
            $provider = strtolower(trim((string) $input['provider']));
            if (!in_array($provider, $this->configIds('fabricProviders', ['ovn', 'ovs', 'vlan']), true)) $errors['provider'] = 'Select a valid fabric provider.';
            else $profile->provider = $provider;
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterFabricProfileDTO::STATUSES, true)) $errors['status'] = 'Select a valid fabric profile status.';
            else $profile->status = $status;
        }
        if (array_key_exists('description', $input)) {
            $profile->description = trim((string) $input['description']);
            if (mb_strlen($profile->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $profile->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $profile->updatedAt = Dates::now();
        $this->repo->saveFabricProfile($profile);
        $this->publish($ctx, 'fabric_profile.updated', [
            'fabricProfileId' => $profile->id, 'fabricProfileName' => $profile->name, 'provider' => $profile->provider, 'status' => $profile->status,
        ], 'fabric-profile-updated-' . $profile->id . '-' . $profile->updatedAt);
        return $this->fabricProfileView($ctx, $profile);
    }

    /** @return array<string, mixed> */
    public function deleteFabricProfile(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_fabric_profile');
        $profile = $this->findFabricProfileOrFail($id);
        $this->assertApprovalGate($ctx, 'networkGates', 'fabricProfileDelete', $input, ['operationType' => 'operation.sync', 'siteId' => '', 'resourceType' => 'fabric_profile', 'resourceId' => $profile->id, 'desiredGeneration' => 1, 'input' => ['name' => $profile->name]]);
        foreach ($this->repo->networks() as $network) {
            if ($network->fabricProfileId === $profile->id) {
                throw HttpException::conflict('Detach networks before deleting this Skywriter fabric profile.', 'skywriter_fabric_profile_in_use');
            }
        }
        $this->repo->deleteFabricProfile($profile->id);
        $this->publish($ctx, 'fabric_profile.deleted', [
            'fabricProfileId' => $profile->id, 'fabricProfileName' => $profile->name, 'provider' => $profile->provider, 'status' => 'deleted',
        ], 'fabric-profile-deleted-' . $profile->id);
        return ['id' => $profile->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listNetworks(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_network');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $fabricProfileId = trim((string) ($filters['fabricProfileId'] ?? ''));
        $vlan = isset($filters['vlan']) && $filters['vlan'] !== '' ? (int) $filters['vlan'] : null;
        $siteNames = $this->siteNameMap();
        $fabricNames = [];
        foreach ($this->repo->fabricProfiles() as $profile) $fabricNames[$profile->id] = $profile->name;
        $items = [];
        foreach ($this->repo->networks() as $network) {
            if ($siteId !== '' && $network->siteId !== $siteId) continue;
            if ($status !== '' && $network->status !== $status) continue;
            if ($fabricProfileId !== '' && (string) $network->fabricProfileId !== $fabricProfileId) continue;
            if ($vlan !== null && $network->vlan !== $vlan) continue;
            $haystack = strtolower($network->name . ' ' . $network->description . ' ' . ($siteNames[$network->siteId] ?? '') . ' ' . ($fabricNames[(string) $network->fabricProfileId] ?? ''));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->networkView($ctx, $network);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'siteId' => $siteId, 'status' => $status, 'fabricProfileId' => $fabricProfileId, 'vlan' => $vlan],
            'permissions' => ['canManageNetworks' => SkywriterPolicies::networkFleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showNetwork(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_network');
        $network = $this->findNetworkOrFail($id);
        $view = $this->networkView($ctx, $network);
        $view['subnets'] = array_values(array_map(
            fn (SkywriterSubnetDTO $subnet): array => $this->subnetView($ctx, $subnet),
            array_filter($this->repo->subnets(), static fn (SkywriterSubnetDTO $subnet): bool => $subnet->networkId === $network->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createNetwork(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_network');
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $fabricProfileId = trim((string) ($input['fabricProfileId'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $vlanRaw = $input['vlan'] ?? null;
        $vlan = ($vlanRaw === null || $vlanRaw === '') ? null : (int) $vlanRaw;
        $mtu = (int) ($input['mtu'] ?? 1500);
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $this->validateFleetName($name, $errors, 'name');
        if ($siteId === '' || $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        if ($fabricProfileId !== '' && $this->repo->findFabricProfile($fabricProfileId) === null) $errors['fabricProfileId'] = 'Choose an existing Skywriter fabric profile.';
        if ($vlan !== null && ($vlan < 0 || $vlan > 4094)) $errors['vlan'] = 'VLAN must be between 0 and 4094.';
        if ($mtu < 576 || $mtu > 9216) $errors['mtu'] = 'MTU must be between 576 and 9216.';
        if (!in_array($status, SkywriterNetworkDTO::STATUSES, true)) $errors['status'] = 'Select a valid network status.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($name !== '' && $siteId !== '') {
            foreach ($this->repo->networks() as $existing) {
                if ($existing->siteId === $siteId && strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A network with this display name already exists at this site.'; break; }
                if ($vlan !== null && $existing->siteId === $siteId && $existing->vlan === $vlan) { $errors['vlan'] = 'This VLAN is already used by another network at this site.'; break; }
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $network = new SkywriterNetworkDTO(
            id: Ids::new('swnet'), name: $name, siteId: $siteId,
            fabricProfileId: $fabricProfileId !== '' ? $fabricProfileId : null, description: $description,
            vlan: $vlan, mtu: $mtu, status: $status, providerStatus: 'pending',
            desiredGeneration: 1, observedGeneration: 0, createdBy: $actorId, updatedBy: $actorId,
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveNetwork($network);
        $this->publish($ctx, 'network.created', [
            'networkId' => $network->id, 'networkName' => $network->name, 'siteId' => $network->siteId,
            'fabricProfileId' => $network->fabricProfileId ?? '', 'vlan' => $network->vlan ?? 0, 'status' => $network->status,
            'desiredGeneration' => $network->desiredGeneration,
        ], 'network-created-' . $network->id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.create', 'siteId' => $network->siteId,
            'resourceType' => 'network', 'resourceId' => $network->id,
            'desiredGeneration' => $network->desiredGeneration,
            'idempotencyKey' => 'network-create-' . $network->id,
            'input' => ['name' => $network->name, 'siteId' => $network->siteId, 'fabricProfileId' => $network->fabricProfileId ?? '', 'vlan' => $network->vlan, 'mtu' => $network->mtu],
        ], false);
        $fresh = $this->repo->findNetwork($network->id) ?? $network;
        return $this->networkView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateNetwork(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_network');
        $network = $this->findNetworkOrFail($id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $network->name = trim((string) $input['name']);
            $this->validateFleetName($network->name, $errors, 'name');
            foreach ($this->repo->networks() as $existing) {
                if ($existing->id !== $network->id && $existing->siteId === $network->siteId && strcasecmp($existing->name, $network->name) === 0) { $errors['name'] = 'A network with this display name already exists at this site.'; break; }
            }
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) $input['siteId']);
            if ($siteId === '' || $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
            elseif ($siteId !== $network->siteId) {
                foreach ($this->repo->subnets() as $subnet) {
                    if ($subnet->networkId === $network->id) { $errors['siteId'] = 'Move or remove subnets before moving the network to another site.'; break; }
                }
                if (!isset($errors['siteId'])) $network->siteId = $siteId;
            }
        }
        if (array_key_exists('fabricProfileId', $input)) {
            $fabricProfileId = trim((string) ($input['fabricProfileId'] ?? ''));
            if ($fabricProfileId !== '' && $this->repo->findFabricProfile($fabricProfileId) === null) $errors['fabricProfileId'] = 'Choose an existing Skywriter fabric profile.';
            else $network->fabricProfileId = $fabricProfileId !== '' ? $fabricProfileId : null;
        }
        if (array_key_exists('vlan', $input)) {
            $raw = $input['vlan'];
            $vlan = ($raw === null || $raw === '') ? null : (int) $raw;
            if ($vlan !== null && ($vlan < 0 || $vlan > 4094)) $errors['vlan'] = 'VLAN must be between 0 and 4094.';
            else {
                if ($vlan !== null) {
                    foreach ($this->repo->networks() as $existing) {
                        if ($existing->id !== $network->id && $existing->siteId === $network->siteId && $existing->vlan === $vlan) { $errors['vlan'] = 'This VLAN is already used by another network at this site.'; break; }
                    }
                }
                if (!isset($errors['vlan'])) $network->vlan = $vlan;
            }
        }
        if (array_key_exists('mtu', $input)) {
            $mtu = (int) $input['mtu'];
            if ($mtu < 576 || $mtu > 9216) $errors['mtu'] = 'MTU must be between 576 and 9216.';
            else $network->mtu = $mtu;
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterNetworkDTO::STATUSES, true)) $errors['status'] = 'Select a valid network status.';
            else $network->status = $status;
        }
        if (array_key_exists('description', $input)) {
            $network->description = trim((string) $input['description']);
            if (mb_strlen($network->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $network->desiredGeneration++;
        $network->providerStatus = 'pending'; $network->lastError = null;
        $network->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $network->updatedAt = Dates::now();
        $this->repo->saveNetwork($network);
        $this->publish($ctx, 'network.updated', [
            'networkId' => $network->id, 'networkName' => $network->name, 'siteId' => $network->siteId,
            'fabricProfileId' => $network->fabricProfileId ?? '', 'vlan' => $network->vlan ?? 0, 'status' => $network->status,
            'desiredGeneration' => $network->desiredGeneration,
        ], 'network-updated-' . $network->id . '-g' . $network->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.update', 'siteId' => $network->siteId,
            'resourceType' => 'network', 'resourceId' => $network->id,
            'desiredGeneration' => $network->desiredGeneration,
            'idempotencyKey' => 'network-update-' . $network->id . '-g' . $network->desiredGeneration,
            'input' => ['name' => $network->name, 'siteId' => $network->siteId, 'fabricProfileId' => $network->fabricProfileId ?? '', 'vlan' => $network->vlan, 'mtu' => $network->mtu, 'status' => $network->status],
        ], false);
        $fresh = $this->repo->findNetwork($network->id) ?? $network;
        return $this->networkView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteNetwork(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_network');
        $network = $this->findNetworkOrFail($id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'networkGates', 'networkDelete', $input, ['operationType' => 'network.delete', 'siteId' => $network->siteId, 'resourceType' => 'network', 'resourceId' => $network->id, 'desiredGeneration' => $network->desiredGeneration, 'input' => ['name' => $network->name]]);
        $subnets = array_values(array_filter($this->repo->subnets(), static fn (SkywriterSubnetDTO $s): bool => $s->networkId === $network->id));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        if ($subnets !== []) {
            $this->assertInUseDestructive($input, 'networkDelete', 'skywriter_network_in_use', 'Delete or move subnets before deleting this Skywriter network.', ['networkId' => $network->id]);
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.delete', 'siteId' => $network->siteId,
            'resourceType' => 'network', 'resourceId' => $network->id,
            'desiredGeneration' => $network->desiredGeneration,
            'idempotencyKey' => 'network-delete-' . $network->id,
            'input' => ['name' => $network->name, 'siteId' => $network->siteId, 'force' => $force, 'approvalRef' => $approvalRef],
            'approvalRef' => $approvalRef,
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force && $subnets !== []) {
                foreach ($subnets as $subnet) $this->repo->deleteSubnet($subnet->id);
            }
            foreach ($this->repo->networkAclsForTenant($ctx->tenant->id) as $acl) {
                if ($acl->networkId === $network->id) $this->repo->deleteNetworkAcl($ctx->tenant->id, $acl->id);
            }
            $this->repo->deleteNetwork($network->id);
            $this->publish($ctx, 'network.deleted', [
                'networkId' => $network->id, 'networkName' => $network->name, 'siteId' => $network->siteId, 'status' => 'deleted',
            ], 'network-deleted-' . $network->id);
        }
        return ['id' => $network->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listSubnets(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_subnet');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $networkId = trim((string) ($filters['networkId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $networks = [];
        foreach ($this->repo->networks() as $network) $networks[$network->id] = $network;
        $items = [];
        foreach ($this->repo->subnets() as $subnet) {
            $network = $networks[$subnet->networkId] ?? null;
            if ($networkId !== '' && $subnet->networkId !== $networkId) continue;
            if ($siteId !== '' && ($network?->siteId ?? '') !== $siteId) continue;
            if ($status !== '' && $subnet->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower($subnet->name . ' ' . $subnet->cidr . ' ' . $subnet->description . ' ' . ($network?->name ?? '')), $search)) continue;
            $items[] = $this->subnetView($ctx, $subnet);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'networkId' => $networkId, 'siteId' => $siteId, 'status' => $status],
            'permissions' => ['canManageNetworks' => SkywriterPolicies::networkFleetMutable($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showSubnet(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadNetworkFleet($ctx, 'skywriter_subnet');
        $subnet = $this->findSubnetOrFail($id);
        $view = $this->subnetView($ctx, $subnet);
        $view['allocations'] = array_values(array_map(
            fn (SkywriterIpAllocationDTO $allocation): array => $this->ipAllocationView($ctx, $allocation),
            array_filter($this->repo->ipAllocationsForTenant($ctx->tenant->id), static fn (SkywriterIpAllocationDTO $a): bool => $a->subnetId === $subnet->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createSubnet(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_subnet');
        $errors = [];
        $data = [
            'name' => trim((string) ($input['name'] ?? '')),
            'networkId' => trim((string) ($input['networkId'] ?? '')),
            'cidr' => trim((string) ($input['cidr'] ?? '')),
            'gateway' => isset($input['gateway']) && trim((string) $input['gateway']) !== '' ? trim((string) $input['gateway']) : '',
            'dnsServers' => array_values(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', is_array($input['dnsServers'] ?? null) ? $input['dnsServers'] : []), static fn (string $v): bool => $v !== '')),
            'allocationStart' => isset($input['allocationStart']) && trim((string) $input['allocationStart']) !== '' ? trim((string) $input['allocationStart']) : '',
            'allocationEnd' => isset($input['allocationEnd']) && trim((string) $input['allocationEnd']) !== '' ? trim((string) $input['allocationEnd']) : '',
            'dhcpEnabled' => ($input['dhcpEnabled'] ?? true) !== false,
            'description' => trim((string) ($input['description'] ?? '')),
            'status' => strtolower(trim((string) ($input['status'] ?? 'active'))),
        ];
        $network = $data['networkId'] !== '' ? $this->repo->findNetwork($data['networkId']) : null;
        $this->validateFleetName($data['name'], $errors, 'name');
        if ($network === null) $errors['networkId'] = 'Choose an existing Skywriter network.';
        if ($data['name'] !== '' && $network !== null) {
            foreach ($this->repo->subnets() as $existing) {
                if ($existing->networkId === $network->id && strcasecmp($existing->name, $data['name']) === 0) { $errors['name'] = 'A subnet with this display name already exists in this network.'; break; }
            }
        }
        $parsed = $this->validateSubnetFields($data, null, $errors);
        if (mb_strlen($data['description']) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if (!in_array($data['status'], SkywriterSubnetDTO::STATUSES, true)) $errors['status'] = 'Select a valid subnet status.';
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $subnet = new SkywriterSubnetDTO(
            id: Ids::new('swsub'), networkId: $network->id, name: $data['name'], cidr: $parsed['cidr'],
            gateway: $data['gateway'] !== '' ? $data['gateway'] : null,
            dnsServers: $data['dnsServers'],
            allocationStart: $data['allocationStart'] !== '' ? $data['allocationStart'] : null,
            allocationEnd: $data['allocationEnd'] !== '' ? $data['allocationEnd'] : null,
            dhcpEnabled: $data['dhcpEnabled'], description: $data['description'], status: $data['status'],
            providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveSubnet($subnet);
        $this->publish($ctx, 'subnet.created', [
            'subnetId' => $subnet->id, 'subnetName' => $subnet->name, 'networkId' => $subnet->networkId,
            'siteId' => $network->siteId, 'cidr' => $subnet->cidr, 'gateway' => $subnet->gateway ?? '', 'status' => $subnet->status,
            'desiredGeneration' => $subnet->desiredGeneration,
        ], 'subnet-created-' . $subnet->id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.subnet.create', 'siteId' => $network->siteId,
            'resourceType' => 'subnet', 'resourceId' => $subnet->id,
            'desiredGeneration' => $subnet->desiredGeneration,
            'idempotencyKey' => 'subnet-create-' . $subnet->id,
            'input' => ['name' => $subnet->name, 'networkId' => $subnet->networkId, 'cidr' => $subnet->cidr, 'gateway' => $subnet->gateway ?? '', 'dnsServers' => $subnet->dnsServers, 'dhcpEnabled' => $subnet->dhcpEnabled],
        ], false);
        $fresh = $this->repo->findSubnet($subnet->id) ?? $subnet;
        return $this->subnetView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateSubnet(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_subnet');
        $subnet = $this->findSubnetOrFail($id);
        $errors = [];
        $data = [
            'name' => array_key_exists('name', $input) ? trim((string) $input['name']) : $subnet->name,
            'networkId' => array_key_exists('networkId', $input) ? trim((string) $input['networkId']) : $subnet->networkId,
            'cidr' => array_key_exists('cidr', $input) ? trim((string) $input['cidr']) : $subnet->cidr,
            'gateway' => array_key_exists('gateway', $input) ? ($input['gateway'] !== null ? trim((string) $input['gateway']) : '') : (string) ($subnet->gateway ?? ''),
            'dnsServers' => array_key_exists('dnsServers', $input)
                ? array_values(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', is_array($input['dnsServers'] ?? null) ? $input['dnsServers'] : []), static fn (string $v): bool => $v !== ''))
                : $subnet->dnsServers,
            'allocationStart' => array_key_exists('allocationStart', $input) ? ($input['allocationStart'] !== null ? trim((string) $input['allocationStart']) : '') : (string) ($subnet->allocationStart ?? ''),
            'allocationEnd' => array_key_exists('allocationEnd', $input) ? ($input['allocationEnd'] !== null ? trim((string) $input['allocationEnd']) : '') : (string) ($subnet->allocationEnd ?? ''),
            'dhcpEnabled' => array_key_exists('dhcpEnabled', $input) ? $input['dhcpEnabled'] === true : $subnet->dhcpEnabled,
            'description' => array_key_exists('description', $input) ? trim((string) $input['description']) : $subnet->description,
            'status' => array_key_exists('status', $input) ? strtolower(trim((string) $input['status'])) : $subnet->status,
        ];
        $network = $data['networkId'] !== '' ? $this->repo->findNetwork($data['networkId']) : null;
        $this->validateFleetName($data['name'], $errors, 'name');
        if ($network === null) $errors['networkId'] = 'Choose an existing Skywriter network.';
        if ($data['name'] !== '' && $network !== null) {
            foreach ($this->repo->subnets() as $existing) {
                if ($existing->id !== $subnet->id && $existing->networkId === $network->id && strcasecmp($existing->name, $data['name']) === 0) { $errors['name'] = 'A subnet with this display name already exists in this network.'; break; }
            }
        }
        $parsed = $this->validateSubnetFields($data, $subnet->id, $errors);
        if (mb_strlen($data['description']) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if (!in_array($data['status'], SkywriterSubnetDTO::STATUSES, true)) $errors['status'] = 'Select a valid subnet status.';
        if ($errors !== []) throw HttpException::validation($errors);
        $subnet->networkId = $network->id;
        $subnet->name = $data['name'];
        $subnet->cidr = $parsed['cidr'];
        $subnet->gateway = $data['gateway'] !== '' ? $data['gateway'] : null;
        $subnet->dnsServers = $data['dnsServers'];
        $subnet->allocationStart = $data['allocationStart'] !== '' ? $data['allocationStart'] : null;
        $subnet->allocationEnd = $data['allocationEnd'] !== '' ? $data['allocationEnd'] : null;
        $subnet->dhcpEnabled = $data['dhcpEnabled'];
        $subnet->description = $data['description'];
        $subnet->status = $data['status'];
        $subnet->desiredGeneration++;
        $subnet->providerStatus = 'pending'; $subnet->lastError = null;
        $subnet->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $subnet->updatedAt = Dates::now();
        $this->repo->saveSubnet($subnet);
        $this->publish($ctx, 'subnet.updated', [
            'subnetId' => $subnet->id, 'subnetName' => $subnet->name, 'networkId' => $subnet->networkId,
            'siteId' => $network->siteId, 'cidr' => $subnet->cidr, 'gateway' => $subnet->gateway ?? '', 'status' => $subnet->status,
            'desiredGeneration' => $subnet->desiredGeneration,
        ], 'subnet-updated-' . $subnet->id . '-g' . $subnet->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.subnet.update', 'siteId' => $network->siteId,
            'resourceType' => 'subnet', 'resourceId' => $subnet->id,
            'desiredGeneration' => $subnet->desiredGeneration,
            'idempotencyKey' => 'subnet-update-' . $subnet->id . '-g' . $subnet->desiredGeneration,
            'input' => ['name' => $subnet->name, 'networkId' => $subnet->networkId, 'cidr' => $subnet->cidr, 'gateway' => $subnet->gateway ?? '', 'dnsServers' => $subnet->dnsServers, 'dhcpEnabled' => $subnet->dhcpEnabled, 'status' => $subnet->status],
        ], false);
        $fresh = $this->repo->findSubnet($subnet->id) ?? $subnet;
        return $this->subnetView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteSubnet(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageNetworkFleet($ctx, 'skywriter_subnet');
        $subnet = $this->findSubnetOrFail($id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'networkGates', 'subnetDelete', $input, ['operationType' => 'network.subnet.delete', 'siteId' => $this->repo->findNetwork($subnet->networkId)?->siteId ?? '', 'resourceType' => 'subnet', 'resourceId' => $subnet->id, 'desiredGeneration' => $subnet->desiredGeneration, 'input' => ['name' => $subnet->name]]);
        $network = $this->repo->findNetwork($subnet->networkId);
        $activeAllocations = array_values(array_filter(
            $this->repo->ipAllocationsForTenant($ctx->tenant->id),
            static fn (SkywriterIpAllocationDTO $a): bool => $a->subnetId === $subnet->id && $a->status !== 'released'
        ));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        if ($activeAllocations !== []) {
            $this->assertInUseDestructive($input, 'subnetDelete', 'skywriter_subnet_in_use', 'Release IP allocations before deleting this Skywriter subnet.', ['subnetId' => $subnet->id]);
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.subnet.delete', 'siteId' => $network?->siteId ?? '',
            'resourceType' => 'subnet', 'resourceId' => $subnet->id,
            'desiredGeneration' => $subnet->desiredGeneration,
            'idempotencyKey' => 'subnet-delete-' . $subnet->id,
            'input' => ['name' => $subnet->name, 'networkId' => $subnet->networkId, 'cidr' => $subnet->cidr, 'force' => $force, 'approvalRef' => $approvalRef],
            'approvalRef' => $approvalRef,
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force && $activeAllocations !== []) {
                foreach ($activeAllocations as $allocation) $this->repo->deleteIpAllocation($ctx->tenant->id, $allocation->id);
            }
            $this->repo->deleteSubnet($subnet->id);
            $this->publish($ctx, 'subnet.deleted', [
                'subnetId' => $subnet->id, 'subnetName' => $subnet->name, 'networkId' => $subnet->networkId,
                'siteId' => $network?->siteId ?? '', 'cidr' => $subnet->cidr, 'status' => 'deleted',
            ], 'subnet-deleted-' . $subnet->id);
        }
        return ['id' => $subnet->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listVolumes(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'read', 'volumes');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $poolId = trim((string) ($filters['storagePoolId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->volumesForTenant($ctx->tenant->id) as $volume) {
            if ($poolId !== '' && $volume->storagePoolId !== $poolId) continue;
            if ($siteId !== '' && (string) $volume->siteId !== $siteId) continue;
            if ($status !== '' && $volume->status !== $status) continue;
            $pool = $this->repo->findStoragePool($volume->storagePoolId);
            $haystack = strtolower($volume->name . ' ' . $volume->description . ' ' . ($pool?->name ?? ''));
            if ($search !== '' && !str_contains($haystack, $search)) continue;
            $items[] = $this->volumeView($ctx, $volume);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'storagePoolId' => $poolId, 'siteId' => $siteId, 'status' => $status],
            'permissions' => ['canManageStorage' => $this->canManageTenantStorage($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showVolume(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'read', trim($id));
        $volume = $this->findVolumeOrFail($ctx, $id);
        $view = $this->volumeView($ctx, $volume);
        $view['snapshots'] = array_values(array_map(
            fn (SkywriterSnapshotDTO $snapshot): array => $this->snapshotView($ctx, $snapshot),
            array_filter($this->repo->snapshotsForTenant($ctx->tenant->id), static fn (SkywriterSnapshotDTO $s): bool => $s->volumeId === $volume->id)
        ));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createVolume(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $poolId = trim((string) ($input['storagePoolId'] ?? ''));
        $sourceVolumeId = trim((string) ($input['sourceVolumeId'] ?? ''));
        $sourceSnapshotId = trim((string) ($input['sourceSnapshotId'] ?? ''));
        $sourceVolume = $sourceVolumeId !== '' ? $this->repo->findVolume($tenantId, $sourceVolumeId) : null;
        $sourceSnapshot = $sourceSnapshotId !== '' ? $this->repo->findSnapshot($tenantId, $sourceSnapshotId) : null;
        if ($sourceVolumeId !== '' && $sourceVolume === null) $errors['sourceVolumeId'] = 'Choose an existing Skywriter volume.';
        if ($sourceSnapshotId !== '' && $sourceSnapshot === null) $errors['sourceSnapshotId'] = 'Choose an existing Skywriter snapshot.';
        if ($sourceSnapshot !== null && $sourceVolume === null) {
            $sourceVolume = $this->repo->findVolume($tenantId, $sourceSnapshot->volumeId);
        }
        if ($sourceSnapshot !== null && $sourceVolume !== null && $sourceSnapshot->volumeId !== $sourceVolume->id) {
            $errors['sourceSnapshotId'] = 'The snapshot belongs to a different volume.';
        }
        if ($poolId === '' && $sourceVolume !== null) $poolId = $sourceVolume->storagePoolId;
        $pool = $poolId !== '' ? $this->repo->findStoragePool($poolId) : null;
        if ($pool === null) $errors['storagePoolId'] = 'Choose an existing Skywriter storage pool.';
        $this->validateFleetName($name, $errors, 'name');
        if ($name !== '') {
            foreach ($this->repo->volumesForTenant($tenantId) as $existing) {
                if (strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A volume with this display name already exists.'; break; }
            }
        }
        $rawSize = $input['sizeGiB'] ?? ($sourceVolume?->sizeGiB ?? 1);
        $sizeGiB = (int) $rawSize;
        if ($sizeGiB < 1 || $sizeGiB > 1048576) $errors['sizeGiB'] = 'Volume size must be between 1 and 1048576 GiB.';
        $iops = array_key_exists('iops', $input) ? (int) $input['iops'] : (int) ($sourceVolume?->iops ?? 0);
        if ($iops < 0 || $iops > 10000000) $errors['iops'] = 'IOPS must be between 0 and 10000000.';
        $encrypted = array_key_exists('encrypted', $input) ? $input['encrypted'] === true : (bool) ($sourceVolume?->encrypted ?? false);
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $poolSiteId = $pool !== null ? $this->storagePoolSiteId($pool) : null;
        $inputSiteId = trim((string) ($input['siteId'] ?? ''));
        if ($inputSiteId !== '' && $this->repo->findSite($inputSiteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        elseif ($inputSiteId !== '' && $poolSiteId !== null && $inputSiteId !== $poolSiteId) $errors['siteId'] = 'The storage pool belongs to a different Skywriter site.';
        if ($errors !== []) throw HttpException::validation($errors);
        $siteId = $inputSiteId !== '' ? $inputSiteId : $poolSiteId;
        $this->assertQuotaAllows($ctx, 'storage_gib', $sizeGiB, $siteId);
        $this->assertQuotaAllows($ctx, 'volume_count', 1, $siteId);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $volume = new SkywriterVolumeDTO(
            id: Ids::new('swvol'), tenantId: $tenantId, name: $name, storagePoolId: $pool->id, siteId: $siteId,
            sizeGiB: $sizeGiB, iops: $iops, encrypted: $encrypted, description: $description,
            status: 'pending', providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            sourceVolumeId: $sourceVolume?->id, sourceSnapshotId: $sourceSnapshot?->id,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveVolume($volume);
        $this->publish($ctx, 'volume.created', [
            'volumeId' => $volume->id, 'volumeName' => $volume->name, 'storagePoolId' => $volume->storagePoolId,
            'siteId' => $siteId ?? '', 'sizeGiB' => $volume->sizeGiB, 'status' => $volume->status,
            'sourceVolumeId' => $volume->sourceVolumeId ?? '', 'sourceSnapshotId' => $volume->sourceSnapshotId ?? '',
            'desiredGeneration' => $volume->desiredGeneration,
        ], 'volume-created-' . $volume->id);
        $type = ($sourceVolume !== null || $sourceSnapshot !== null) ? 'storage.volume.clone' : 'storage.volume.create';
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') $idempotencyKey = $type . '-' . $volume->id;
        $operation = $this->recordOperation($ctx, [
            'type' => $type, 'siteId' => $siteId ?? '',
            'resourceType' => 'volume', 'resourceId' => $volume->id,
            'desiredGeneration' => $volume->desiredGeneration, 'idempotencyKey' => $idempotencyKey,
            'input' => ['name' => $volume->name, 'storagePoolId' => $volume->storagePoolId, 'sizeGiB' => $volume->sizeGiB, 'iops' => $volume->iops, 'encrypted' => $volume->encrypted, 'sourceVolumeId' => $volume->sourceVolumeId ?? '', 'sourceSnapshotId' => $volume->sourceSnapshotId ?? ''],
        ], false);
        $fresh = $this->repo->findVolume($tenantId, $volume->id) ?? $volume;
        return $this->volumeView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateVolume(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $volume = $this->findVolumeOrFail($ctx, $id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $volume->name = trim((string) $input['name']);
            $this->validateFleetName($volume->name, $errors, 'name');
            foreach ($this->repo->volumesForTenant($tenantId) as $existing) {
                if ($existing->id !== $volume->id && strcasecmp($existing->name, $volume->name) === 0) { $errors['name'] = 'A volume with this display name already exists.'; break; }
            }
        }
        if (array_key_exists('storagePoolId', $input)) {
            $poolId = trim((string) $input['storagePoolId']);
            $pool = $this->repo->findStoragePool($poolId);
            if ($pool === null) $errors['storagePoolId'] = 'Choose an existing Skywriter storage pool.';
            elseif ($poolId !== $volume->storagePoolId) {
                $snapshots = array_filter($this->repo->snapshotsForTenant($tenantId), static fn (SkywriterSnapshotDTO $s): bool => $s->volumeId === $volume->id);
                if ($snapshots !== []) $errors['storagePoolId'] = 'Delete snapshots before moving the volume to another pool.';
                else { $volume->storagePoolId = $poolId; $volume->siteId = $this->storagePoolSiteId($pool); }
            }
        }
        $sizeDelta = 0;
        if (array_key_exists('sizeGiB', $input)) {
            $size = (int) $input['sizeGiB'];
            if ($size < 1 || $size > 1048576) $errors['sizeGiB'] = 'Volume size must be between 1 and 1048576 GiB.';
            elseif ($size < $volume->sizeGiB) $errors['sizeGiB'] = 'Volume size cannot be reduced.';
            else { $sizeDelta = $size - $volume->sizeGiB; $volume->sizeGiB = $size; }
        }
        if (array_key_exists('iops', $input)) {
            $iops = (int) $input['iops'];
            if ($iops < 0 || $iops > 10000000) $errors['iops'] = 'IOPS must be between 0 and 10000000.';
            else $volume->iops = $iops;
        }
        if (array_key_exists('encrypted', $input)) $volume->encrypted = $input['encrypted'] === true;
        if (array_key_exists('description', $input)) {
            $volume->description = trim((string) $input['description']);
            if (mb_strlen($volume->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        if ($sizeDelta > 0) $this->assertQuotaAllows($ctx, 'storage_gib', $sizeDelta, $volume->siteId);
        $volume->desiredGeneration++;
        $volume->providerStatus = 'pending'; $volume->lastError = null;
        $volume->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $volume->updatedAt = Dates::now();
        $this->repo->saveVolume($volume);
        $this->publish($ctx, 'volume.updated', [
            'volumeId' => $volume->id, 'volumeName' => $volume->name, 'storagePoolId' => $volume->storagePoolId,
            'siteId' => $volume->siteId ?? '', 'sizeGiB' => $volume->sizeGiB, 'status' => $volume->status,
            'desiredGeneration' => $volume->desiredGeneration,
        ], 'volume-updated-' . $volume->id . '-g' . $volume->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.volume.update', 'siteId' => $volume->siteId ?? '',
            'resourceType' => 'volume', 'resourceId' => $volume->id,
            'desiredGeneration' => $volume->desiredGeneration,
            'idempotencyKey' => 'volume-update-' . $volume->id . '-g' . $volume->desiredGeneration,
            'input' => ['name' => $volume->name, 'storagePoolId' => $volume->storagePoolId, 'sizeGiB' => $volume->sizeGiB, 'iops' => $volume->iops, 'encrypted' => $volume->encrypted],
        ], false);
        $fresh = $this->repo->findVolume($tenantId, $volume->id) ?? $volume;
        return $this->volumeView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function cloneVolume(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'clone', trim($id));
        $tenantId = $ctx->tenant->id;
        $source = $this->findVolumeOrFail($ctx, $id);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateFleetName($name, $errors, 'name');
        if ($name !== '') {
            foreach ($this->repo->volumesForTenant($tenantId) as $existing) {
                if (strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A volume with this display name already exists.'; break; }
            }
        }
        $poolId = trim((string) ($input['storagePoolId'] ?? '')) ?: $source->storagePoolId;
        $pool = $this->repo->findStoragePool($poolId);
        if ($pool === null) $errors['storagePoolId'] = 'Choose an existing Skywriter storage pool.';
        $sizeGiB = array_key_exists('sizeGiB', $input) && (int) $input['sizeGiB'] > 0 ? (int) $input['sizeGiB'] : $source->sizeGiB;
        if ($sizeGiB < 1 || $sizeGiB > 1048576) $errors['sizeGiB'] = 'Volume size must be between 1 and 1048576 GiB.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($errors !== []) throw HttpException::validation($errors);
        $siteId = $this->storagePoolSiteId($pool);
        $this->assertQuotaAllows($ctx, 'storage_gib', $sizeGiB, $siteId);
        $this->assertQuotaAllows($ctx, 'volume_count', 1, $siteId);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $volume = new SkywriterVolumeDTO(
            id: Ids::new('swvol'), tenantId: $tenantId, name: $name, storagePoolId: $pool->id, siteId: $siteId,
            sizeGiB: $sizeGiB, iops: $source->iops, encrypted: $source->encrypted, description: $description,
            status: 'pending', providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            sourceVolumeId: $source->id, createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveVolume($volume);
        $this->publish($ctx, 'volume.created', [
            'volumeId' => $volume->id, 'volumeName' => $volume->name, 'storagePoolId' => $volume->storagePoolId,
            'siteId' => $siteId ?? '', 'sizeGiB' => $volume->sizeGiB, 'status' => $volume->status,
            'sourceVolumeId' => $source->id, 'sourceSnapshotId' => '', 'desiredGeneration' => $volume->desiredGeneration,
        ], 'volume-created-' . $volume->id);
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') $idempotencyKey = 'storage.volume.clone-' . $volume->id;
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.volume.clone', 'siteId' => $siteId ?? '',
            'resourceType' => 'volume', 'resourceId' => $volume->id,
            'desiredGeneration' => $volume->desiredGeneration, 'idempotencyKey' => $idempotencyKey,
            'input' => ['name' => $volume->name, 'storagePoolId' => $volume->storagePoolId, 'sizeGiB' => $volume->sizeGiB, 'sourceVolumeId' => $source->id],
        ], false);
        $fresh = $this->repo->findVolume($tenantId, $volume->id) ?? $volume;
        return $this->volumeView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteVolume(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_volume', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $volume = $this->findVolumeOrFail($ctx, $id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'storageGates', 'volumeDelete', $input, ['operationType' => 'storage.volume.delete', 'siteId' => $volume->siteId ?? '', 'resourceType' => 'volume', 'resourceId' => $volume->id, 'desiredGeneration' => $volume->desiredGeneration, 'input' => ['name' => $volume->name]]);
        $snapshots = array_values(array_filter($this->repo->snapshotsForTenant($tenantId), static fn (SkywriterSnapshotDTO $s): bool => $s->volumeId === $volume->id));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        if ($snapshots !== [] || $volume->status === 'attached') {
            $this->assertInUseDestructive($input, 'volumeDelete', 'skywriter_volume_in_use', 'Volume is attached or has snapshots; detach/delete snapshots or use force with an approval reference.', ['volumeId' => $volume->id]);
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.volume.delete', 'siteId' => $volume->siteId ?? '',
            'resourceType' => 'volume', 'resourceId' => $volume->id,
            'desiredGeneration' => $volume->desiredGeneration,
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'volume-delete-' . $volume->id,
            'input' => ['name' => $volume->name, 'sizeGiB' => $volume->sizeGiB, 'force' => $force, 'approvalRef' => $approvalRef],
            'approvalRef' => $approvalRef,
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force) {
                foreach ($snapshots as $snapshot) $this->repo->deleteSnapshot($tenantId, $snapshot->id);
            }
            $this->repo->deleteVolume($tenantId, $volume->id);
            $this->publish($ctx, 'volume.deleted', [
                'volumeId' => $volume->id, 'volumeName' => $volume->name, 'storagePoolId' => $volume->storagePoolId,
                'siteId' => $volume->siteId ?? '', 'sizeGiB' => $volume->sizeGiB, 'status' => 'deleted',
            ], 'volume-deleted-' . $volume->id);
        }
        return ['id' => $volume->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listSnapshots(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_snapshot', 'read', 'snapshots');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $volumeId = trim((string) ($filters['volumeId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->snapshotsForTenant($ctx->tenant->id) as $snapshot) {
            if ($volumeId !== '' && $snapshot->volumeId !== $volumeId) continue;
            if ($status !== '' && $snapshot->status !== $status) continue;
            $volume = $this->repo->findVolume($ctx->tenant->id, $snapshot->volumeId);
            if ($search !== '' && !str_contains(strtolower($snapshot->name . ' ' . $snapshot->description . ' ' . ($volume?->name ?? '')), $search)) continue;
            $items[] = $this->snapshotView($ctx, $snapshot);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'volumeId' => $volumeId, 'status' => $status],
            'permissions' => ['canManageStorage' => $this->canManageTenantStorage($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showSnapshot(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_snapshot', 'read', trim($id));
        return $this->snapshotView($ctx, $this->findSnapshotOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createSnapshot(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_snapshot', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $volumeId = trim((string) ($input['volumeId'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $this->validateFleetName($name, $errors, 'name');
        $volume = $volumeId !== '' ? $this->repo->findVolume($tenantId, $volumeId) : null;
        if ($volume === null) $errors['volumeId'] = 'Choose an existing Skywriter volume.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($name !== '' && $volume !== null) {
            foreach ($this->repo->snapshotsForTenant($tenantId) as $existing) {
                if ($existing->volumeId === $volume->id && strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A snapshot with this display name already exists for this volume.'; break; }
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $sizeGiB = $volume->sizeGiB;
        $this->assertQuotaAllows($ctx, 'snapshot_gib', $sizeGiB, $volume->siteId);
        $this->assertQuotaAllows($ctx, 'snapshot_count', 1, $volume->siteId);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $snapshot = new SkywriterSnapshotDTO(
            id: Ids::new('swsnap'), tenantId: $tenantId, name: $name, volumeId: $volume->id,
            sizeGiB: $sizeGiB, description: $description, status: 'pending', providerStatus: 'pending',
            desiredGeneration: 1, observedGeneration: 0, createdBy: $actorId, updatedBy: $actorId,
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveSnapshot($snapshot);
        $this->publish($ctx, 'snapshot.created', [
            'snapshotId' => $snapshot->id, 'snapshotName' => $snapshot->name, 'volumeId' => $snapshot->volumeId,
            'siteId' => $volume->siteId ?? '', 'sizeGiB' => $snapshot->sizeGiB, 'status' => $snapshot->status,
            'desiredGeneration' => $snapshot->desiredGeneration,
        ], 'snapshot-created-' . $snapshot->id);
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') $idempotencyKey = 'storage.snapshot.create-' . $snapshot->id;
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.snapshot.create', 'siteId' => $volume->siteId ?? '',
            'resourceType' => 'snapshot', 'resourceId' => $snapshot->id,
            'desiredGeneration' => $snapshot->desiredGeneration, 'idempotencyKey' => $idempotencyKey,
            'input' => ['name' => $snapshot->name, 'volumeId' => $snapshot->volumeId, 'sizeGiB' => $snapshot->sizeGiB],
        ], false);
        $fresh = $this->repo->findSnapshot($tenantId, $snapshot->id) ?? $snapshot;
        return $this->snapshotView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteSnapshot(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_snapshot', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $snapshot = $this->findSnapshotOrFail($ctx, $id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'storageGates', 'snapshotDelete', $input, ['operationType' => 'storage.snapshot.delete', 'siteId' => $this->repo->findVolume($ctx->tenant->id, $snapshot->volumeId)?->siteId ?? '', 'resourceType' => 'snapshot', 'resourceId' => $snapshot->id, 'desiredGeneration' => $snapshot->desiredGeneration, 'input' => ['name' => $snapshot->name]]);
        $volume = $this->repo->findVolume($tenantId, $snapshot->volumeId);
        $clones = array_values(array_filter($this->repo->volumesForTenant($tenantId), static fn (SkywriterVolumeDTO $v): bool => $v->sourceSnapshotId === $snapshot->id));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        if ($clones !== []) {
            $this->assertInUseDestructive($input, 'snapshotDelete', 'skywriter_snapshot_in_use', 'Snapshot is the source of a cloned volume; remove the clone or use force with an approval reference.', ['snapshotId' => $snapshot->id]);
        }
        $operation = $this->recordOperation($ctx, [
            'type' => 'storage.snapshot.delete', 'siteId' => $volume?->siteId ?? '',
            'resourceType' => 'snapshot', 'resourceId' => $snapshot->id,
            'desiredGeneration' => $snapshot->desiredGeneration,
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'snapshot-delete-' . $snapshot->id,
            'input' => ['name' => $snapshot->name, 'volumeId' => $snapshot->volumeId, 'sizeGiB' => $snapshot->sizeGiB, 'force' => $force, 'approvalRef' => $approvalRef],
            'approvalRef' => $approvalRef,
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force) {
                foreach ($clones as $clone) {
                    $clone->sourceSnapshotId = null;
                    $clone->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
                    $clone->updatedAt = Dates::now();
                    $this->repo->saveVolume($clone);
                }
            }
            $this->repo->deleteSnapshot($tenantId, $snapshot->id);
            $this->publish($ctx, 'snapshot.deleted', [
                'snapshotId' => $snapshot->id, 'snapshotName' => $snapshot->name, 'volumeId' => $snapshot->volumeId,
                'siteId' => $volume?->siteId ?? '', 'sizeGiB' => $snapshot->sizeGiB, 'status' => 'deleted',
            ], 'snapshot-deleted-' . $snapshot->id);
        }
        return ['id' => $snapshot->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listQuotas(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'read', 'quotas');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $resourceType = trim((string) ($filters['resourceType'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $items = [];
        foreach ($this->repo->quotasForTenant($ctx->tenant->id) as $quota) {
            if ($resourceType !== '' && $quota->resourceType !== $resourceType) continue;
            if ($status !== '' && $quota->status !== $status) continue;
            if ($siteId !== '' && (string) $quota->siteId !== $siteId) continue;
            if ($search !== '' && !str_contains(strtolower($quota->name . ' ' . $quota->description . ' ' . $quota->resourceType), $search)) continue;
            $items[] = $this->quotaView($ctx, $quota);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'resourceType' => $resourceType, 'status' => $status, 'siteId' => $siteId],
            'permissions' => ['canManageStorage' => $this->canManageTenantStorage($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showQuota(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'read', trim($id));
        return $this->quotaView($ctx, $this->findQuotaOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createQuota(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $gateApprovalId = $this->assertApprovalGate($ctx, 'quotaGates', 'create', $input, ['operationType' => 'quota.update', 'siteId' => trim((string) ($input['siteId'] ?? '')), 'resourceType' => 'quota', 'resourceId' => '', 'desiredGeneration' => 1, 'input' => ['name' => trim((string) ($input['name'] ?? ''))]]);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $resourceType = trim((string) ($input['resourceType'] ?? ''));
        $limitValue = (int) ($input['limitValue'] ?? 0);
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        $this->validateFleetName($name, $errors, 'name');
        if (!in_array($resourceType, $this->configIds('quotaResourceTypes', []), true)) $errors['resourceType'] = 'Select a valid quota resource type.';
        if ($limitValue < 0 || $limitValue > 1000000000) $errors['limitValue'] = 'Quota limit must be between 0 and 1000000000.';
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        if (!in_array($status, SkywriterQuotaDTO::STATUSES, true)) $errors['status'] = 'Select a valid quota status.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($name !== '') {
            foreach ($this->repo->quotasForTenant($tenantId) as $existing) {
                if (strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A quota with this display name already exists.'; break; }
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $quota = new SkywriterQuotaDTO(
            id: Ids::new('swquo'), tenantId: $tenantId, name: $name, resourceType: $resourceType,
            limitValue: $limitValue, siteId: $siteId !== '' ? $siteId : null, description: $description,
            status: $status, providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveQuota($quota);
        $this->publish($ctx, 'quota.created', [
            'quotaId' => $quota->id, 'quotaName' => $quota->name, 'resourceType' => $quota->resourceType,
            'limitValue' => $quota->limitValue, 'siteId' => $quota->siteId ?? '', 'status' => $quota->status,
            'desiredGeneration' => $quota->desiredGeneration,
        ], 'quota-created-' . $quota->id);
        $operation = $this->recordOperation($ctx, [
            'type' => 'quota.update', 'siteId' => $quota->siteId ?? '',
            'resourceType' => 'quota', 'resourceId' => $quota->id,
            'desiredGeneration' => $quota->desiredGeneration,
            'idempotencyKey' => 'quota-create-' . $quota->id,
            'input' => ['name' => $quota->name, 'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue, 'siteId' => $quota->siteId ?? '', 'status' => $quota->status],
            'approvalId' => $gateApprovalId,
        ], false);
        $fresh = $this->repo->findQuota($tenantId, $quota->id) ?? $quota;
        return $this->quotaView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateQuota(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $quota = $this->findQuotaOrFail($ctx, $id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'quotaGates', 'update', $input, ['operationType' => 'quota.update', 'siteId' => $quota->siteId ?? '', 'resourceType' => 'quota', 'resourceId' => $quota->id, 'desiredGeneration' => $quota->desiredGeneration + 1, 'input' => ['name' => $quota->name]]);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $quota->name = trim((string) $input['name']);
            $this->validateFleetName($quota->name, $errors, 'name');
            foreach ($this->repo->quotasForTenant($tenantId) as $existing) {
                if ($existing->id !== $quota->id && strcasecmp($existing->name, $quota->name) === 0) { $errors['name'] = 'A quota with this display name already exists.'; break; }
            }
        }
        if (array_key_exists('resourceType', $input)) {
            $resourceType = trim((string) $input['resourceType']);
            if (!in_array($resourceType, $this->configIds('quotaResourceTypes', []), true)) $errors['resourceType'] = 'Select a valid quota resource type.';
            else $quota->resourceType = $resourceType;
        }
        if (array_key_exists('limitValue', $input)) {
            $limit = (int) $input['limitValue'];
            if ($limit < 0 || $limit > 1000000000) $errors['limitValue'] = 'Quota limit must be between 0 and 1000000000.';
            else $quota->limitValue = $limit;
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) ($input['siteId'] ?? ''));
            if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
            else $quota->siteId = $siteId !== '' ? $siteId : null;
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterQuotaDTO::STATUSES, true)) $errors['status'] = 'Select a valid quota status.';
            else $quota->status = $status;
        }
        if (array_key_exists('description', $input)) {
            $quota->description = trim((string) $input['description']);
            if (mb_strlen($quota->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $quota->desiredGeneration++;
        $quota->providerStatus = 'pending'; $quota->lastError = null;
        $quota->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $quota->updatedAt = Dates::now();
        $this->repo->saveQuota($quota);
        $this->publish($ctx, 'quota.updated', [
            'quotaId' => $quota->id, 'quotaName' => $quota->name, 'resourceType' => $quota->resourceType,
            'limitValue' => $quota->limitValue, 'siteId' => $quota->siteId ?? '', 'status' => $quota->status,
            'desiredGeneration' => $quota->desiredGeneration,
        ], 'quota-updated-' . $quota->id . '-g' . $quota->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'quota.update', 'siteId' => $quota->siteId ?? '',
            'resourceType' => 'quota', 'resourceId' => $quota->id,
            'desiredGeneration' => $quota->desiredGeneration,
            'idempotencyKey' => 'quota-update-' . $quota->id . '-g' . $quota->desiredGeneration,
            'input' => ['name' => $quota->name, 'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue, 'siteId' => $quota->siteId ?? '', 'status' => $quota->status],
            'approvalId' => $gateApprovalId,
        ], false);
        $fresh = $this->repo->findQuota($tenantId, $quota->id) ?? $quota;
        return $this->quotaView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteQuota(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $quota = $this->findQuotaOrFail($ctx, $id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'quotaGates', 'delete', $input, ['operationType' => 'quota.delete', 'siteId' => $quota->siteId ?? '', 'resourceType' => 'quota', 'resourceId' => $quota->id, 'desiredGeneration' => $quota->desiredGeneration, 'input' => ['name' => $quota->name]]);
        $operation = $this->recordOperation($ctx, [
            'type' => 'quota.delete', 'siteId' => $quota->siteId ?? '',
            'resourceType' => 'quota', 'resourceId' => $quota->id,
            'desiredGeneration' => $quota->desiredGeneration,
            'idempotencyKey' => 'quota-delete-' . $quota->id,
            'input' => ['name' => $quota->name, 'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue],
            'approvalId' => $gateApprovalId,
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            $this->repo->deleteQuota($tenantId, $quota->id);
            $this->publish($ctx, 'quota.deleted', [
                'quotaId' => $quota->id, 'quotaName' => $quota->name, 'resourceType' => $quota->resourceType,
                'limitValue' => $quota->limitValue, 'siteId' => $quota->siteId ?? '', 'status' => 'deleted',
            ], 'quota-deleted-' . $quota->id);
        }
        return ['id' => $quota->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function evaluateQuota(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantStorage($ctx, 'skywriter_quota', 'evaluate', trim($id));
        $quota = $this->findQuotaOrFail($ctx, $id);
        $gateApprovalId = $this->assertApprovalGate($ctx, 'quotaGates', 'evaluate', $input, ['operationType' => 'quota.evaluate', 'siteId' => $quota->siteId ?? '', 'resourceType' => 'quota', 'resourceId' => $quota->id, 'desiredGeneration' => $quota->desiredGeneration, 'input' => ['name' => $quota->name]]);
        $requested = max(0, min(1000000000, (int) ($input['amount'] ?? $input['delta'] ?? 0)));
        $current = $this->quotaCurrentUsage($ctx, $quota->resourceType, $quota->siteId);
        $projected = $current + $requested;
        $admitted = $projected <= $quota->limitValue;
        $operation = $this->recordOperation($ctx, [
            'type' => 'quota.evaluate', 'siteId' => $quota->siteId ?? '',
            'resourceType' => 'quota', 'resourceId' => $quota->id,
            'desiredGeneration' => $quota->desiredGeneration,
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'quota-evaluate-' . $quota->id . '-' . bin2hex(random_bytes(4)),
            'input' => [
                'name' => $quota->name, 'resourceType' => $quota->resourceType, 'limit' => $quota->limitValue,
                'currentUsage' => $current, 'requested' => $requested, 'projected' => $projected,
                'siteId' => $quota->siteId ?? '', 'admitted' => $admitted,
            ],
            'approvalId' => $gateApprovalId,
        ], false);
        $result = is_array($operation['result'] ?? null) ? $operation['result'] : [];
        if (array_key_exists('admitted', $result)) $admitted = (bool) $result['admitted'];
        if (!$admitted) {
            $this->publish($ctx, 'quota.threshold_reached', [
                'quotaId' => $quota->id, 'quotaName' => $quota->name,
                'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue,
                'currentUsage' => $current, 'requested' => $requested, 'projected' => $projected,
                'siteId' => $quota->siteId ?? '', 'status' => 'exceeded',
            ], 'quota-threshold-' . $quota->id . '-' . $current . '-' . $requested);
        }
        $fresh = $this->repo->findQuota($ctx->tenant->id, $quota->id) ?? $quota;
        return [
            'quota' => $this->quotaView($ctx, $fresh),
            'admitted' => $admitted,
            'resourceType' => $quota->resourceType,
            'limit' => $quota->limitValue,
            'currentUsage' => $current,
            'requested' => $requested,
            'projected' => $projected,
            'operation' => $operation,
        ];
    }

    /** @return array<string, mixed> */
    public function listIpAllocations(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantNetwork($ctx, 'skywriter_ip_allocation', 'read', 'allocations');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $subnetId = trim((string) ($filters['subnetId'] ?? ''));
        $networkId = trim((string) ($filters['networkId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->ipAllocationsForTenant($ctx->tenant->id) as $allocation) {
            if ($subnetId !== '' && $allocation->subnetId !== $subnetId) continue;
            if ($networkId !== '' && $allocation->networkId !== $networkId) continue;
            if ($status !== '' && $allocation->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower($allocation->address . ' ' . $allocation->label . ' ' . ($allocation->resourceId ?? '')), $search)) continue;
            $items[] = $this->ipAllocationView($ctx, $allocation);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'subnetId' => $subnetId, 'networkId' => $networkId, 'status' => $status],
            'permissions' => ['canManageNetworks' => $this->canManageTenantNetwork($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showIpAllocation(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantNetwork($ctx, 'skywriter_ip_allocation', 'read', trim($id));
        return $this->ipAllocationView($ctx, $this->findIpAllocationOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function allocateIp(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_ip_allocation', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $subnetId = trim((string) ($input['subnetId'] ?? ''));
        $networkIdInput = trim((string) ($input['networkId'] ?? ''));
        $addressInput = trim((string) ($input['address'] ?? ''));
        $resourceType = trim((string) ($input['resourceType'] ?? ''));
        $resourceId = trim((string) ($input['resourceId'] ?? ''));
        $label = trim((string) ($input['label'] ?? ''));
        $subnet = $subnetId !== '' ? $this->repo->findSubnet($subnetId) : null;
        if ($subnet === null) $errors['subnetId'] = 'Choose an existing Skywriter subnet.';
        $network = $subnet !== null ? $this->repo->findNetwork($subnet->networkId) : null;
        if ($subnet !== null && $networkIdInput !== '' && $networkIdInput !== $subnet->networkId) $errors['networkId'] = 'The subnet belongs to a different Skywriter network.';
        if (strlen($resourceType) > 80) $errors['resourceType'] = 'Resource type must be 80 characters or fewer.';
        if (strlen($resourceId) > 160) $errors['resourceId'] = 'Resource ID must be 160 characters or fewer.';
        if (mb_strlen($label) > 160) $errors['label'] = 'Label must be 160 characters or fewer.';
        $used = [];
        if ($subnet !== null) {
            foreach ($this->repo->ipAllocationsForTenant($tenantId) as $existing) {
                if ($existing->subnetId === $subnet->id && $existing->status !== 'released' && $existing->address !== '') {
                    $used[strtolower($existing->address)] = true;
                }
            }
            if ($addressInput === '') {
                $candidate = $this->nextFreeAddress($subnet, $used, $errors);
                if ($candidate !== null) $addressInput = $candidate;
                elseif (!isset($errors['address'])) $errors['address'] = 'No free IP addresses remain in this subnet.';
            } else {
                $this->validateAllocationAddress($subnet, $addressInput, $used, $errors);
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $siteId = $network?->siteId ?? null;
        $this->assertQuotaAllows($ctx, 'ip_address', 1, $siteId);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $allocation = new SkywriterIpAllocationDTO(
            id: Ids::new('swip'), tenantId: $tenantId, subnetId: $subnet->id, networkId: $subnet->networkId,
            address: $addressInput, resourceType: $resourceType !== '' ? $resourceType : null,
            resourceId: $resourceId !== '' ? $resourceId : null, label: $label, status: 'reserved',
            providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveIpAllocation($allocation);
        $this->publish($ctx, 'ip_allocation.created', [
            'allocationId' => $allocation->id, 'address' => $allocation->address, 'subnetId' => $allocation->subnetId,
            'networkId' => $allocation->networkId, 'siteId' => $siteId ?? '', 'status' => $allocation->status,
            'desiredGeneration' => $allocation->desiredGeneration,
        ], 'ip-allocation-created-' . $allocation->id);
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') $idempotencyKey = 'network.ip.allocate-' . $allocation->id;
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.ip.allocate', 'siteId' => $siteId ?? '',
            'resourceType' => 'ip_allocation', 'resourceId' => $allocation->id,
            'desiredGeneration' => $allocation->desiredGeneration, 'idempotencyKey' => $idempotencyKey,
            'input' => ['address' => $allocation->address, 'subnetId' => $allocation->subnetId, 'networkId' => $allocation->networkId, 'cidr' => $subnet->cidr, 'gateway' => $subnet->gateway ?? ''],
        ], false);
        $fresh = $this->repo->findIpAllocation($tenantId, $allocation->id) ?? $allocation;
        return $this->ipAllocationView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function releaseIp(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_ip_allocation', 'release', trim($id));
        $tenantId = $ctx->tenant->id;
        $allocation = $this->findIpAllocationOrFail($ctx, $id);
        if ($allocation->status === 'released') {
            throw HttpException::conflict('This Skywriter IP allocation is already released.', 'skywriter_ip_allocation_released');
        }
        $subnet = $this->repo->findSubnet($allocation->subnetId);
        $network = $subnet !== null ? $this->repo->findNetwork($subnet->networkId) : null;
        $siteId = $network?->siteId ?? '';
        $allocation->desiredGeneration++;
        $allocation->providerStatus = 'pending'; $allocation->lastError = null;
        $allocation->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $allocation->updatedAt = Dates::now();
        $this->repo->saveIpAllocation($allocation);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.ip.release', 'siteId' => $siteId,
            'resourceType' => 'ip_allocation', 'resourceId' => $allocation->id,
            'desiredGeneration' => $allocation->desiredGeneration,
            'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'network.ip.release-' . $allocation->id . '-g' . $allocation->desiredGeneration,
            'input' => ['address' => $allocation->address, 'subnetId' => $allocation->subnetId, 'networkId' => $allocation->networkId],
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            $fresh = $this->repo->findIpAllocation($tenantId, $allocation->id) ?? $allocation;
            $fresh->status = 'released';
            $fresh->releasedAt = Dates::now();
            $fresh->providerStatus = 'succeeded';
            $fresh->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
            $fresh->updatedAt = Dates::now();
            $this->repo->saveIpAllocation($fresh);
            $this->publish($ctx, 'ip_allocation.released', [
                'allocationId' => $fresh->id, 'address' => $fresh->address, 'subnetId' => $fresh->subnetId,
                'networkId' => $fresh->networkId, 'siteId' => $siteId, 'status' => 'released',
            ], 'ip-allocation-released-' . $fresh->id . '-g' . $fresh->desiredGeneration);
            $allocation = $fresh;
        }
        $fresh = $this->repo->findIpAllocation($tenantId, $allocation->id) ?? $allocation;
        return $this->ipAllocationView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteIpAllocation(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_ip_allocation', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $allocation = $this->findIpAllocationOrFail($ctx, $id);
        if ($allocation->status !== 'released') {
            $this->assertInUseDestructive($input, 'ipAllocationDelete', 'skywriter_ip_allocation_in_use', 'Release the IP allocation before deleting this record.', ['allocationId' => $allocation->id]);
        }
        $this->repo->deleteIpAllocation($tenantId, $allocation->id);
        $this->publish($ctx, 'ip_allocation.deleted', [
            'allocationId' => $allocation->id, 'address' => $allocation->address, 'subnetId' => $allocation->subnetId,
            'networkId' => $allocation->networkId, 'status' => 'deleted',
        ], 'ip-allocation-deleted-' . $allocation->id);
        return ['id' => $allocation->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listNetworkAcls(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantNetwork($ctx, 'skywriter_network_acl', 'read', 'acls');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $networkId = trim((string) ($filters['networkId'] ?? ''));
        $direction = trim((string) ($filters['direction'] ?? ''));
        $action = trim((string) ($filters['action'] ?? ''));
        $protocol = trim((string) ($filters['protocol'] ?? ''));
        $enabled = (string) ($filters['enabled'] ?? '');
        $items = [];
        foreach ($this->repo->networkAclsForTenant($ctx->tenant->id) as $acl) {
            if ($networkId !== '' && $acl->networkId !== $networkId) continue;
            if ($direction !== '' && $acl->direction !== $direction) continue;
            if ($action !== '' && $acl->action !== $action) continue;
            if ($protocol !== '' && $acl->protocol !== $protocol) continue;
            if ($enabled === '1' || strtolower($enabled) === 'true') { if (!$acl->enabled) continue; }
            elseif ($enabled === '0' || strtolower($enabled) === 'false') { if ($acl->enabled) continue; }
            if ($search !== '' && !str_contains(strtolower($acl->name . ' ' . $acl->description . ' ' . ($acl->cidr ?? '') . ' ' . ($acl->securityGroup ?? '')), $search)) continue;
            $items[] = $this->networkAclView($ctx, $acl);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'networkId' => $networkId, 'direction' => $direction, 'action' => $action, 'protocol' => $protocol, 'enabled' => $enabled],
            'permissions' => ['canManageNetworks' => $this->canManageTenantNetwork($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showNetworkAcl(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantNetwork($ctx, 'skywriter_network_acl', 'read', trim($id));
        return $this->networkAclView($ctx, $this->findNetworkAclOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createNetworkAcl(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_network_acl', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $data = $this->normalizeAclInput($input, null);
        $network = $data['networkId'] !== '' ? $this->repo->findNetwork($data['networkId']) : null;
        $this->validateFleetName($data['name'], $errors, 'name');
        if ($network === null) $errors['networkId'] = 'Choose an existing Skywriter network.';
        if ($data['name'] !== '' && $network !== null) {
            foreach ($this->repo->networkAclsForTenant($tenantId) as $existing) {
                if ($existing->networkId === $network->id && strcasecmp($existing->name, $data['name']) === 0) { $errors['name'] = 'A network ACL with this display name already exists for this network.'; break; }
            }
        }
        $this->validateAclFields($data, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $acl = new SkywriterNetworkAclDTO(
            id: Ids::new('swacl'), tenantId: $tenantId, networkId: $network->id, name: $data['name'],
            direction: $data['direction'], action: $data['action'], protocol: $data['protocol'],
            cidr: $data['cidr'], portMin: $data['portMin'], portMax: $data['portMax'], priority: $data['priority'],
            securityGroup: $data['securityGroup'], enabled: $data['enabled'], description: $data['description'],
            providerStatus: 'pending', desiredGeneration: 1, observedGeneration: 0,
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveNetworkAcl($acl);
        $this->publish($ctx, 'network_acl.created', [
            'networkAclId' => $acl->id, 'networkAclName' => $acl->name, 'networkId' => $acl->networkId,
            'siteId' => $network->siteId, 'direction' => $acl->direction, 'action' => $acl->action,
            'protocol' => $acl->protocol, 'enabled' => $acl->enabled, 'desiredGeneration' => $acl->desiredGeneration,
        ], 'network-acl-created-' . $acl->id);
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '') $idempotencyKey = 'network.acl.create-' . $acl->id;
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.acl.create', 'siteId' => $network->siteId,
            'resourceType' => 'network_acl', 'resourceId' => $acl->id,
            'desiredGeneration' => $acl->desiredGeneration, 'idempotencyKey' => $idempotencyKey,
            'input' => ['name' => $acl->name, 'networkId' => $acl->networkId, 'direction' => $acl->direction, 'action' => $acl->action, 'protocol' => $acl->protocol, 'cidr' => $acl->cidr ?? '', 'portMin' => $acl->portMin, 'portMax' => $acl->portMax, 'priority' => $acl->priority, 'securityGroup' => $acl->securityGroup ?? '', 'enabled' => $acl->enabled],
        ], false);
        $fresh = $this->repo->findNetworkAcl($tenantId, $acl->id) ?? $acl;
        return $this->networkAclView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateNetworkAcl(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_network_acl', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $acl = $this->findNetworkAclOrFail($ctx, $id);
        $errors = [];
        $data = $this->normalizeAclInput($input, $acl);
        $network = $data['networkId'] !== '' ? $this->repo->findNetwork($data['networkId']) : null;
        $this->validateFleetName($data['name'], $errors, 'name');
        if ($network === null) $errors['networkId'] = 'Choose an existing Skywriter network.';
        if ($data['name'] !== '' && $network !== null) {
            foreach ($this->repo->networkAclsForTenant($tenantId) as $existing) {
                if ($existing->id !== $acl->id && $existing->networkId === $network->id && strcasecmp($existing->name, $data['name']) === 0) { $errors['name'] = 'A network ACL with this display name already exists for this network.'; break; }
            }
        }
        $this->validateAclFields($data, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $acl->networkId = $network->id;
        $acl->name = $data['name'];
        $acl->direction = $data['direction'];
        $acl->action = $data['action'];
        $acl->protocol = $data['protocol'];
        $acl->cidr = $data['cidr'];
        $acl->portMin = $data['portMin'];
        $acl->portMax = $data['portMax'];
        $acl->priority = $data['priority'];
        $acl->securityGroup = $data['securityGroup'];
        $acl->enabled = $data['enabled'];
        $acl->description = $data['description'];
        $acl->desiredGeneration++;
        $acl->providerStatus = 'pending'; $acl->lastError = null;
        $acl->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $acl->updatedAt = Dates::now();
        $this->repo->saveNetworkAcl($acl);
        $this->publish($ctx, 'network_acl.updated', [
            'networkAclId' => $acl->id, 'networkAclName' => $acl->name, 'networkId' => $acl->networkId,
            'siteId' => $network->siteId, 'direction' => $acl->direction, 'action' => $acl->action,
            'protocol' => $acl->protocol, 'enabled' => $acl->enabled, 'desiredGeneration' => $acl->desiredGeneration,
        ], 'network-acl-updated-' . $acl->id . '-g' . $acl->desiredGeneration);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.acl.update', 'siteId' => $network->siteId,
            'resourceType' => 'network_acl', 'resourceId' => $acl->id,
            'desiredGeneration' => $acl->desiredGeneration,
            'idempotencyKey' => 'network-acl-update-' . $acl->id . '-g' . $acl->desiredGeneration,
            'input' => ['name' => $acl->name, 'networkId' => $acl->networkId, 'direction' => $acl->direction, 'action' => $acl->action, 'protocol' => $acl->protocol, 'cidr' => $acl->cidr ?? '', 'portMin' => $acl->portMin, 'portMax' => $acl->portMax, 'priority' => $acl->priority, 'securityGroup' => $acl->securityGroup ?? '', 'enabled' => $acl->enabled],
        ], false);
        $fresh = $this->repo->findNetworkAcl($tenantId, $acl->id) ?? $acl;
        return $this->networkAclView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteNetworkAcl(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantNetwork($ctx, 'skywriter_network_acl', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $acl = $this->findNetworkAclOrFail($ctx, $id);
        $network = $this->repo->findNetwork($acl->networkId);
        $operation = $this->recordOperation($ctx, [
            'type' => 'network.acl.delete', 'siteId' => $network?->siteId ?? '',
            'resourceType' => 'network_acl', 'resourceId' => $acl->id,
            'desiredGeneration' => $acl->desiredGeneration,
            'idempotencyKey' => 'network-acl-delete-' . $acl->id,
            'input' => ['name' => $acl->name, 'networkId' => $acl->networkId, 'direction' => $acl->direction, 'action' => $acl->action, 'protocol' => $acl->protocol],
        ], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            $this->repo->deleteNetworkAcl($tenantId, $acl->id);
            $this->publish($ctx, 'network_acl.deleted', [
                'networkAclId' => $acl->id, 'networkAclName' => $acl->name, 'networkId' => $acl->networkId,
                'siteId' => $network?->siteId ?? '', 'direction' => $acl->direction, 'action' => $acl->action, 'protocol' => $acl->protocol,
            ], 'network-acl-deleted-' . $acl->id);
        }
        return ['id' => $acl->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listVmSpecs(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_vm_spec', 'read', 'specs');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $items = [];
        foreach ($this->repo->vmSpecsForTenant($ctx->tenant->id) as $spec) {
            if ($siteId !== '' && $spec->siteId !== $siteId) continue;
            if ($search !== '' && !str_contains(strtolower($spec->name . ' ' . $spec->description), $search)) continue;
            $items[] = $this->vmSpecView($ctx, $spec);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['search' => $search, 'siteId' => $siteId], 'permissions' => ['canManageVms' => SkywriterPolicies::vmTenantMutable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showVmSpec(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_vm_spec', 'read', trim($id));
        return $this->vmSpecView($ctx, $this->findVmSpecOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createVmSpec(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_spec', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'spec', $name, null, $errors);
        $config = $this->validateVmConfig($input, $ctx, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $spec = new SkywriterVmSpecDTO(
            id: Ids::new('swspec'), tenantId: $tenantId, name: $name,
            description: trim((string) ($input['description'] ?? '')), siteId: $config['siteId'],
            clusterId: $config['clusterId'], hostId: $config['hostId'],
            cpuCores: $config['cpuCores'], memoryGiB: $config['memoryGiB'], numaEnabled: $config['numaEnabled'],
            firmware: $config['firmware'], tpmEnabled: $config['tpmEnabled'], bootOrder: $config['bootOrder'],
            disks: $config['disks'], nics: $config['nics'],
            createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveVmSpec($spec);
        $this->publish($ctx, 'vm_spec.created', ['vmSpecId' => $spec->id, 'vmSpecName' => $spec->name, 'siteId' => $spec->siteId, 'cpuCores' => $spec->cpuCores, 'memoryGiB' => $spec->memoryGiB], 'vm-spec-created-' . $spec->id);
        return $this->vmSpecView($ctx, $spec);
    }

    /** @return array<string, mixed> */
    public function updateVmSpec(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_spec', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $spec = $this->findVmSpecOrFail($ctx, $id);
        $errors = [];
        $merged = $spec->toArray();
        foreach (['name', 'description', 'siteId', 'clusterId', 'hostId', 'cpuCores', 'memoryGiB', 'numaEnabled', 'firmware', 'tpmEnabled', 'bootOrder', 'disks', 'nics'] as $key) {
            if (array_key_exists($key, $input)) $merged[$key] = $input[$key];
        }
        $name = trim((string) ($merged['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'spec', $name, $spec->id, $errors);
        $config = $this->validateVmConfig($merged, $ctx, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $spec->name = $name;
        $spec->description = trim((string) ($merged['description'] ?? ''));
        $spec->siteId = $config['siteId'];
        $spec->clusterId = $config['clusterId'];
        $spec->hostId = $config['hostId'];
        $spec->cpuCores = $config['cpuCores'];
        $spec->memoryGiB = $config['memoryGiB'];
        $spec->numaEnabled = $config['numaEnabled'];
        $spec->firmware = $config['firmware'];
        $spec->tpmEnabled = $config['tpmEnabled'];
        $spec->bootOrder = $config['bootOrder'];
        $spec->disks = $config['disks'];
        $spec->nics = $config['nics'];
        $spec->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $spec->updatedAt = Dates::now();
        $this->repo->saveVmSpec($spec);
        $this->publish($ctx, 'vm_spec.updated', ['vmSpecId' => $spec->id, 'vmSpecName' => $spec->name, 'siteId' => $spec->siteId, 'cpuCores' => $spec->cpuCores, 'memoryGiB' => $spec->memoryGiB], 'vm-spec-updated-' . $spec->id . '-' . $spec->updatedAt);
        return $this->vmSpecView($ctx, $spec);
    }

    /** @return array<string, mixed> */
    public function deleteVmSpec(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_spec', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $spec = $this->findVmSpecOrFail($ctx, $id);
        foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
            if ($vm->vmSpecId === $spec->id && $vm->state !== 'deleted') throw HttpException::conflict('Virtual machines still reference this Skywriter VM spec.', 'skywriter_vm_spec_in_use');
        }
        foreach ($this->repo->templatesForTenant($tenantId) as $template) {
            if ($template->vmSpecId === $spec->id) throw HttpException::conflict('Templates still reference this Skywriter VM spec.', 'skywriter_vm_spec_in_use');
        }
        $this->repo->deleteVmSpec($tenantId, $spec->id);
        $this->publish($ctx, 'vm_spec.deleted', ['vmSpecId' => $spec->id, 'vmSpecName' => $spec->name, 'siteId' => $spec->siteId], 'vm-spec-deleted-' . $spec->id);
        return ['id' => $spec->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listVmPools(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_vm_pool', 'read', 'pools');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->vmPoolsForTenant($ctx->tenant->id) as $pool) {
            if ($siteId !== '' && (string) $pool->siteId !== $siteId) continue;
            if ($status !== '' && $pool->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower($pool->name . ' ' . $pool->description), $search)) continue;
            $items[] = $this->vmPoolView($ctx, $pool);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['search' => $search, 'siteId' => $siteId, 'status' => $status], 'permissions' => ['canManageVms' => SkywriterPolicies::vmTenantMutable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showVmPool(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_vm_pool', 'read', trim($id));
        return $this->vmPoolView($ctx, $this->findVmPoolOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createVmPool(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_pool', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors, 'name');
        $this->assertUniqueVmName($tenantId, 'pool', $name, null, $errors);
        $siteId = trim((string) ($input['siteId'] ?? ''));
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        if (!in_array($status, SkywriterVmPoolDTO::STATUSES, true)) $errors['status'] = 'Select a valid VM pool status.';
        foreach (['maxVms', 'vcpuLimit', 'memoryGiBLimit'] as $field) {
            $value = (int) ($input[$field] ?? 0);
            if ($value < 0 || $value > 10000000) $errors[$field] = 'Value must be between 0 and 10000000.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $pool = new SkywriterVmPoolDTO(Ids::new('swvmpool'), $tenantId, $name, $description, $siteId !== '' ? $siteId : null, (int) ($input['maxVms'] ?? 0), (int) ($input['vcpuLimit'] ?? 0), (int) ($input['memoryGiBLimit'] ?? 0), $status, $actorId, $actorId, $now, $now);
        $this->repo->saveVmPool($pool);
        $this->publish($ctx, 'vm_pool.created', ['vmPoolId' => $pool->id, 'vmPoolName' => $pool->name, 'siteId' => $pool->siteId ?? '', 'status' => $pool->status, 'maxVms' => $pool->maxVms], 'vm-pool-created-' . $pool->id);
        return $this->vmPoolView($ctx, $pool);
    }

    /** @return array<string, mixed> */
    public function updateVmPool(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_pool', 'update', trim($id));
        $pool = $this->findVmPoolOrFail($ctx, $id);
        $tenantId = $ctx->tenant->id;
        $errors = [];
        if (array_key_exists('name', $input)) {
            $pool->name = trim((string) $input['name']);
            $this->validateVmName($pool->name, $errors, 'name');
            $this->assertUniqueVmName($tenantId, 'pool', $pool->name, $pool->id, $errors);
        }
        if (array_key_exists('siteId', $input)) {
            $siteId = trim((string) ($input['siteId'] ?? ''));
            if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
            else $pool->siteId = $siteId !== '' ? $siteId : null;
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterVmPoolDTO::STATUSES, true)) $errors['status'] = 'Select a valid VM pool status.';
            else $pool->status = $status;
        }
        foreach (['maxVms' => 'maxVms', 'vcpuLimit' => 'vcpuLimit', 'memoryGiBLimit' => 'memoryGiBLimit'] as $field => $errorKey) {
            if (!array_key_exists($field, $input)) continue;
            $value = (int) $input[$field];
            if ($value < 0 || $value > 10000000) $errors[$errorKey] = 'Value must be between 0 and 10000000.';
            else $pool->{$field} = $value;
        }
        if (array_key_exists('description', $input)) {
            $pool->description = trim((string) $input['description']);
            if (mb_strlen($pool->description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $pool->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $pool->updatedAt = Dates::now();
        $this->repo->saveVmPool($pool);
        $this->publish($ctx, 'vm_pool.updated', ['vmPoolId' => $pool->id, 'vmPoolName' => $pool->name, 'siteId' => $pool->siteId ?? '', 'status' => $pool->status, 'maxVms' => $pool->maxVms], 'vm-pool-updated-' . $pool->id . '-' . $pool->updatedAt);
        return $this->vmPoolView($ctx, $pool);
    }

    /** @return array<string, mixed> */
    public function deleteVmPool(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_vm_pool', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $pool = $this->findVmPoolOrFail($ctx, $id);
        foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
            if ($vm->vmPoolId === $pool->id && $vm->state !== 'deleted') throw HttpException::conflict('Virtual machines still reference this Skywriter VM pool.', 'skywriter_vm_pool_in_use');
        }
        $this->repo->deleteVmPool($tenantId, $pool->id);
        $this->publish($ctx, 'vm_pool.deleted', ['vmPoolId' => $pool->id, 'vmPoolName' => $pool->name, 'siteId' => $pool->siteId ?? '', 'status' => 'deleted'], 'vm-pool-deleted-' . $pool->id);
        return ['id' => $pool->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listIsos(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_iso', 'read', 'isos');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->isosForTenant($ctx->tenant->id) as $iso) {
            if ($search !== '' && !str_contains(strtolower($iso->name . ' ' . $iso->version . ' ' . $iso->description . ' ' . $iso->checksum), $search)) continue;
            $items[] = $this->isoView($ctx, $iso);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['search' => $search], 'permissions' => ['canManageVms' => SkywriterPolicies::vmTenantMutable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showIso(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_iso', 'read', trim($id));
        return $this->isoView($ctx, $this->findIsoOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createIso(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_iso', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors, 'name');
        $this->assertUniqueVmName($tenantId, 'iso', $name, null, $errors);
        $data = $this->validateIsoData($input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $iso = new SkywriterIsoDTO(Ids::new('swiso'), $tenantId, $name, $data['version'], $data['sourceUrl'], $data['checksum'], $data['sizeGiB'], $data['description'], $data['active'], $actorId, $actorId, $now, $now);
        $this->repo->saveIso($iso);
        $this->publish($ctx, 'iso.created', ['isoId' => $iso->id, 'isoName' => $iso->name, 'version' => $iso->version, 'active' => $iso->active], 'iso-created-' . $iso->id);
        return $this->isoView($ctx, $iso);
    }

    /** @return array<string, mixed> */
    public function updateIso(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_iso', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $iso = $this->findIsoOrFail($ctx, $id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $iso->name = trim((string) $input['name']);
            $this->validateVmName($iso->name, $errors, 'name');
            $this->assertUniqueVmName($tenantId, 'iso', $iso->name, $iso->id, $errors);
        }
        $data = $this->validateIsoData(array_merge($iso->toArray(), $input), $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $iso->version = $data['version']; $iso->sourceUrl = $data['sourceUrl']; $iso->checksum = $data['checksum'];
        $iso->sizeGiB = $data['sizeGiB']; $iso->description = $data['description']; $iso->active = $data['active'];
        $iso->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $iso->updatedAt = Dates::now();
        $this->repo->saveIso($iso);
        $this->publish($ctx, 'iso.updated', ['isoId' => $iso->id, 'isoName' => $iso->name, 'version' => $iso->version, 'active' => $iso->active], 'iso-updated-' . $iso->id . '-' . $iso->updatedAt);
        return $this->isoView($ctx, $iso);
    }

    /** @return array<string, mixed> */
    public function deleteIso(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_iso', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $iso = $this->findIsoOrFail($ctx, $id);
        $this->repo->deleteIso($tenantId, $iso->id);
        $this->publish($ctx, 'iso.deleted', ['isoId' => $iso->id, 'isoName' => $iso->name, 'version' => $iso->version, 'active' => false], 'iso-deleted-' . $iso->id);
        return ['id' => $iso->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function listGuestImages(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanGuestImage($ctx, 'read', 'tenant', 'guest-images');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $scopeFilter = strtolower(trim((string) ($filters['scope'] ?? '')));
        $distroFilter = strtolower(trim((string) ($filters['distro'] ?? '')));
        $formatFilter = strtolower(trim((string) ($filters['format'] ?? '')));
        $archFilter = strtolower(trim((string) ($filters['architecture'] ?? '')));
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $activeFilter = array_key_exists('active', $filters) ? (($filters['active'] ?? true) !== false && (string) ($filters['active'] ?? '') !== '0' && strtolower((string) ($filters['active'] ?? '')) !== 'false') : null;
        $items = [];
        $all = $this->guestImageCatalog($ctx->tenant->id);
        foreach ($all as $image) {
            if ($scopeFilter !== '' && $image->scope !== $scopeFilter) continue;
            if ($distroFilter !== '' && $image->distro !== $distroFilter) continue;
            if ($formatFilter !== '' && $image->format !== $formatFilter) continue;
            if ($archFilter !== '' && $image->architecture !== $archFilter) continue;
            if ($statusFilter !== '' && $image->status !== $statusFilter) continue;
            if ($activeFilter !== null && ($image->status === 'active') !== $activeFilter) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$image->id, $image->name, $image->description, $image->distro, $image->version, $image->release, $image->architecture, $image->format, $image->defaultUser])), $search)) continue;
            $items[] = $this->guestImageView($ctx, $image);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'scope' => $scopeFilter, 'distro' => $distroFilter, 'format' => $formatFilter, 'architecture' => $archFilter, 'status' => $statusFilter],
            'permissions' => [
                'canManageVms' => SkywriterPolicies::vmTenantMutable($ctx),
                'canManagePlatform' => SkywriterPolicies::fleetMutable($ctx),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showGuestImage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $image = $this->findGuestImageForContext($ctx, $id);
        if ($image === null) throw HttpException::notFound('Skywriter guest image not found.', 'skywriter_guest_image_not_found');
        $this->assertCanGuestImage($ctx, 'read', $image->scope, $image->id);
        return $this->guestImageView($ctx, $image);
    }

    /** @return array<string, mixed> */
    public function createGuestImage(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $scope = strtolower(trim((string) ($input['scope'] ?? 'tenant')));
        if (!in_array($scope, $this->configIds('guestImageScopes', SkywriterGuestImageDTO::SCOPES), true)) {
            throw HttpException::validation(['scope' => 'Select a valid guest image scope.']);
        }
        $this->assertCanGuestImage($ctx, 'create', $scope, 'new');
        $limits = $this->config()['guestImageLimits'] ?? [];
        $max = $scope === 'platform' ? max(1, (int) ($limits['maxPlatform'] ?? 50)) : max(1, (int) ($limits['maxPerTenant'] ?? 100));
        $count = $scope === 'platform' ? count($this->repo->platformGuestImages()) : count($this->repo->guestImagesForTenant($ctx->tenant->id));
        if ($count >= $max) {
            throw HttpException::conflict('The guest image catalog has reached its configured limit.', 'skywriter_guest_image_limit', ['scope' => $scope, 'limit' => $max]);
        }
        $errors = [];
        $data = $this->validateGuestImageData($input, $ctx, null, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now();
        $actor = $ctx->actorId() ?? $ctx->actorName();
        $image = new SkywriterGuestImageDTO(
            id: Ids::new('swgimg'), tenantId: $scope === 'tenant' ? $ctx->tenant->id : '', scope: $scope,
            name: $data['name'], description: $data['description'], distro: $data['distro'],
            version: $data['version'], release: $data['release'], architecture: $data['architecture'],
            format: $data['format'], sourceType: $data['sourceType'], sourceLocator: $data['sourceLocator'],
            registryDigest: $data['registryDigest'], checksum: $data['checksum'], sizeBytes: $data['sizeBytes'],
            firmwares: $data['firmwares'], virtioDrivers: $data['virtioDrivers'], cloudInit: $data['cloudInit'],
            guestTools: $data['guestTools'], defaultUser: $data['defaultUser'], provisioningModes: $data['provisioningModes'],
            status: $data['status'], metadata: $data['metadata'], createdBy: $actor, updatedBy: $actor,
            createdAt: $now, updatedAt: $now,
        );
        if ($scope === 'platform') $this->repo->savePlatformGuestImage($image); else $this->repo->saveGuestImage($image);
        $this->publish($ctx, 'guest_image.created', $this->guestImageEventPayload($image), 'guest-image-created-' . $image->id);
        return $this->guestImageView($ctx, $image);
    }

    /** @return array<string, mixed> */
    public function updateGuestImage(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $existing = $this->findGuestImageForContext($ctx, $id);
        if ($existing === null) throw HttpException::notFound('Skywriter guest image not found.', 'skywriter_guest_image_not_found');
        $this->assertCanGuestImage($ctx, 'update', $existing->scope, $existing->id);
        $errors = [];
        if (array_key_exists('scope', $input) && strtolower(trim((string) $input['scope'])) !== $existing->scope) {
            $errors['scope'] = 'Guest image scope cannot be changed.';
        }
        $merged = array_merge($existing->toArray(), $input);
        if (array_key_exists('active', $input) && !array_key_exists('status', $input)) {
            $merged['status'] = ($input['active'] ?? true) !== false ? 'active' : 'disabled';
        }
        $data = $this->validateGuestImageData($merged, $ctx, $existing, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        foreach (['name','description','distro','version','release','architecture','format','sourceType','sourceLocator','registryDigest','checksum','sizeBytes','firmwares','virtioDrivers','cloudInit','guestTools','defaultUser','provisioningModes','status','metadata'] as $field) {
            $existing->{$field} = $data[$field];
        }
        $existing->updatedBy = $ctx->actorId() ?? $ctx->actorName();
        $existing->updatedAt = Dates::now();
        if ($existing->scope === 'platform') $this->repo->savePlatformGuestImage($existing); else $this->repo->saveGuestImage($existing);
        $this->publish($ctx, 'guest_image.updated', $this->guestImageEventPayload($existing), 'guest-image-updated-' . $existing->id . '-' . $existing->updatedAt);
        return $this->guestImageView($ctx, $existing);
    }

    /** @return array<string, mixed> */
    public function deleteGuestImage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $image = $this->findGuestImageForContext($ctx, $id);
        if ($image === null) throw HttpException::notFound('Skywriter guest image not found.', 'skywriter_guest_image_not_found');
        $this->assertCanGuestImage($ctx, 'delete', $image->scope, $image->id);
        $tenantId = $ctx->tenant->id;
        foreach ($this->repo->templatesForTenant($tenantId) as $template) {
            if ($template->guestImageId === $image->id || (($template->config['guestImageId'] ?? '') === $image->id)) {
                throw HttpException::conflict('A virtual machine template still references this Skywriter guest image.', 'skywriter_guest_image_in_use', ['guestImageId' => $image->id, 'templateId' => $template->id]);
            }
        }
        foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
            if ($vm->state !== 'deleted' && $vm->guestImageId === $image->id) {
                throw HttpException::conflict('A virtual machine still references this Skywriter guest image.', 'skywriter_guest_image_in_use', ['guestImageId' => $image->id, 'vmId' => $vm->id]);
            }
        }
        if ($image->scope === 'platform') $this->repo->deletePlatformGuestImage($image->id); else $this->repo->deleteGuestImage($image->tenantId, $image->id);
        $this->publish($ctx, 'guest_image.deleted', $this->guestImageEventPayload($image) + ['status' => 'deleted'], 'guest-image-deleted-' . $image->id);
        return ['id' => $image->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function previewCloudInitSeed(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanGuestImage($ctx, 'read', 'tenant', 'cloud-init-preview');
        $errors = [];
        $guestImage = null;
        $guestImageId = trim((string) ($input['guestImageId'] ?? ''));
        if ($guestImageId === '') {
            $errors['guestImageId'] = 'Choose an existing guest image.';
        } else {
            $guestImage = $this->findGuestImageRecord($ctx->tenant->id, $guestImageId);
            if ($guestImage === null) $errors['guestImageId'] = 'Choose an existing guest image.';
            elseif ($guestImage->status !== 'active') $errors['guestImageId'] = 'Choose an active guest image.';
        }
        $rawCi = [];
        if (is_array($input['cloudInit'] ?? null)) $rawCi = $input['cloudInit'];
        $allowedPreviewKeys = ['guestImageId', 'cloudInit', 'hostname', 'sshAuthorizedKeys', 'networkConfig', 'consolePassword', 'consolePasswordHash', 'enableSerialConsole', 'provisioningMode', 'vmId', 'vmName'];
        foreach ($input as $inputKey => $inputValue) {
            $name = (string) $inputKey;
            if (!in_array($name, $allowedPreviewKeys, true) && preg_match('/(?:secretvalue|secretkey|private_?key|passphrase|credential|token|password|api_?key|access_?key)/i', $name) === 1) {
                $errors['cloudInit'] = 'Secret fields are not accepted in cloud-init preview input.';
                break;
            }
        }
        foreach (['hostname','sshAuthorizedKeys','networkConfig','consolePassword','consolePasswordHash','enableSerialConsole','provisioningMode'] as $key) {
            if (array_key_exists($key, $input)) $rawCi[$key] = $input[$key];
        }
        $ciErrors = [];
        $options = SkywriterCloudInit::normalizeOptions($rawCi, $this->config, $ciErrors);
        foreach ($ciErrors as $key => $message) {
            $normalized = str_starts_with($key, 'cloudInit.') ? substr($key, 10) : $key;
            $errors[$normalized] = $message;
        }
        if ($guestImage !== null) {
            if (!in_array($options['provisioningMode'], $guestImage->provisioningModes, true)) $errors['provisioningMode'] = 'The selected guest image does not support this provisioning mode.';
            if (!$guestImage->cloudInit && ($options['sshAuthorizedKeys'] !== [] || $options['consolePasswordHash'] !== '' || $options['networkConfig'] !== null || $options['hostname'] !== '' || $options['provisioningMode'] === 'cloud_init')) {
                $errors['guestImageId'] = 'The selected guest image does not support cloud-init first-boot configuration.';
            }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $profile = SkywriterCloudInit::buildProfile($options, $ctx->tenant->id, 'preview-' . trim((string) ($input['vmId'] ?? 'vm')), trim((string) ($input['vmName'] ?? $options['hostname'] ?? 'preview-vm')), $guestImage);
        return [
            'guestImageId' => $guestImage?->id ?? '',
            'profile' => SkywriterCloudInit::publicView($profile),
            'seedFiles' => SkywriterCloudInit::seedFiles($profile, $guestImage),
            'containsSecrets' => false,
            'metadataOnly' => true,
        ];
    }

    /** @return array<string, mixed> */
    public function listTemplates(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'read', 'templates');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->templatesForTenant($ctx->tenant->id) as $template) {
            if ($status !== '' && $template->status !== $status) continue;
            if ($search !== '' && !str_contains(strtolower($template->name . ' ' . $template->description), $search)) continue;
            $items[] = $this->templateView($ctx, $template);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['search' => $search, 'status' => $status], 'permissions' => ['canManageVms' => SkywriterPolicies::vmTenantMutable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showTemplate(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'read', trim($id));
        return $this->templateView($ctx, $this->findTemplateOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function createTemplate(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'template', $name, null, $errors);
        $config = $this->validateVmConfig($input, $ctx, $errors);
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        if (!in_array($status, SkywriterTemplateDTO::STATUSES, true)) $errors['status'] = 'Select a valid template status.';
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $template = new SkywriterTemplateDTO(Ids::new('swtmpl'), $tenantId, $name, trim((string) ($input['description'] ?? '')), $config['siteId'], null, null, $config, $status, 'pending', 1, 0, null, null, $actorId, $actorId, $now, $now, $config['guestImageId'] ?? null, is_array($config['cloudInit'] ?? null) ? $config['cloudInit'] : []);
        $this->repo->saveTemplate($template);
        $this->publish($ctx, 'template.created', ['templateId' => $template->id, 'templateName' => $template->name, 'siteId' => $template->siteId, 'guestImageId' => $template->guestImageId ?? '', 'status' => $template->status, 'desiredGeneration' => $template->desiredGeneration], 'template-created-' . $template->id);
        $operation = $this->recordOperation($ctx, ['type' => 'template.create', 'siteId' => $template->siteId, 'resourceType' => 'template', 'resourceId' => $template->id, 'desiredGeneration' => $template->desiredGeneration, 'idempotencyKey' => 'template-create-' . $template->id, 'input' => ['name' => $template->name, 'siteId' => $template->siteId]], false);
        $fresh = $this->repo->findTemplate($tenantId, $template->id) ?? $template;
        return $this->templateView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateTemplate(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $template = $this->findTemplateOrFail($ctx, $id);
        $errors = [];
        $merged = array_merge($template->config, $input);
        if (array_key_exists('cloudInit', $input) && is_array($input['cloudInit'])) {
            $merged['cloudInit'] = array_merge(is_array($merged['cloudInit'] ?? null) ? $merged['cloudInit'] : [], $input['cloudInit']);
        }
        foreach (['hostname', 'sshAuthorizedKeys', 'networkConfig', 'consolePassword', 'consolePasswordHash', 'enableSerialConsole', 'provisioningMode'] as $ciKey) {
            if (array_key_exists($ciKey, $input)) {
                if (!is_array($merged['cloudInit'] ?? null)) $merged['cloudInit'] = [];
                $merged['cloudInit'][$ciKey] = $input[$ciKey];
            }
        }
        if (array_key_exists('name', $input)) {
            $template->name = trim((string) $input['name']);
            $this->validateVmName($template->name, $errors, 'name');
            $this->assertUniqueVmName($tenantId, 'template', $template->name, $template->id, $errors);
        }
        $config = $this->validateVmConfig($merged, $ctx, $errors);
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, SkywriterTemplateDTO::STATUSES, true)) $errors['status'] = 'Select a valid template status.';
            else $template->status = $status;
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $template->description = array_key_exists('description', $input) ? trim((string) $input['description']) : $template->description;
        $template->siteId = $config['siteId']; $template->config = $config;
        $template->guestImageId = $config['guestImageId'] ?? null;
        $template->cloudInit = is_array($config['cloudInit'] ?? null) ? $config['cloudInit'] : [];
        $template->desiredGeneration++; $template->providerStatus = 'pending'; $template->lastError = null;
        $template->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $template->updatedAt = Dates::now();
        $this->repo->saveTemplate($template);
        $this->publish($ctx, 'template.updated', ['templateId' => $template->id, 'templateName' => $template->name, 'siteId' => $template->siteId, 'guestImageId' => $template->guestImageId ?? '', 'status' => $template->status, 'desiredGeneration' => $template->desiredGeneration], 'template-updated-' . $template->id . '-g' . $template->desiredGeneration);
        $operation = $this->recordOperation($ctx, ['type' => 'template.update', 'siteId' => $template->siteId, 'resourceType' => 'template', 'resourceId' => $template->id, 'desiredGeneration' => $template->desiredGeneration, 'idempotencyKey' => 'template-update-' . $template->id . '-g' . $template->desiredGeneration, 'input' => ['name' => $template->name, 'siteId' => $template->siteId, 'status' => $template->status]], false);
        $fresh = $this->repo->findTemplate($tenantId, $template->id) ?? $template;
        return $this->templateView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteTemplate(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $template = $this->findTemplateOrFail($ctx, $id);
        $clones = array_values(array_filter($this->repo->vmsForTenant($tenantId), static fn (SkywriterVirtualMachineDTO $vm): bool => $vm->templateId === $template->id && $vm->state !== 'deleted'));
        $force = ($input['force'] ?? false) === true;
        $approvalRef = trim((string) ($input['approvalRef'] ?? ''));
        if ($clones !== []) $this->assertInUseDestructive($input, 'templateDelete', 'skywriter_template_in_use', 'Virtual machines still reference this Skywriter template.', ['templateId' => $template->id]);
        $operation = $this->recordOperation($ctx, ['type' => 'template.delete', 'siteId' => $template->siteId, 'resourceType' => 'template', 'resourceId' => $template->id, 'desiredGeneration' => $template->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'template-delete-' . $template->id, 'input' => ['name' => $template->name, 'force' => $force, 'approvalRef' => $approvalRef], 'approvalRef' => $approvalRef], false);
        if (($operation['status'] ?? '') === 'succeeded') {
            if ($force) foreach ($clones as $clone) { $clone->templateId = null; $clone->updatedAt = Dates::now(); $this->repo->saveVm($clone); }
            $this->repo->deleteTemplate($tenantId, $template->id);
            $this->publish($ctx, 'template.deleted', ['templateId' => $template->id, 'templateName' => $template->name, 'siteId' => $template->siteId, 'status' => 'deleted'], 'template-deleted-' . $template->id);
        }
        return ['id' => $template->id, 'deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function convertVmToTemplate(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'convert', trim($id));
        $tenantId = $ctx->tenant->id;
        $vm = $this->findVmOrFail($ctx, $id);
        if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot be converted to templates.', 'skywriter_vm_deleted');
        $approvalRef = $this->assertVmGate($ctx, $input, 'template', ['operationType' => 'template.convert', 'siteId' => $vm->siteId, 'resourceType' => 'template', 'resourceId' => '', 'desiredGeneration' => $vm->desiredGeneration, 'input' => ['sourceVmId' => $vm->id]]);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ($vm->name . ' template')));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'template', $name, null, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $config = $this->vmConfigFromVm($vm);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $template = new SkywriterTemplateDTO(Ids::new('swtmpl'), $tenantId, $name, trim((string) ($input['description'] ?? $vm->description)), $vm->siteId, $vm->id, $vm->vmSpecId, $config, 'active', 'pending', 1, 0, null, null, $actorId, $actorId, $now, $now, $config['guestImageId'] ?? null, is_array($config['cloudInit'] ?? null) ? $config['cloudInit'] : []);
        $this->repo->saveTemplate($template);
        $this->publish($ctx, 'template.created', ['templateId' => $template->id, 'templateName' => $template->name, 'siteId' => $template->siteId, 'guestImageId' => $template->guestImageId ?? '', 'status' => $template->status, 'desiredGeneration' => 1], 'template-created-' . $template->id);
        $operation = $this->recordOperation($ctx, ['type' => 'template.convert', 'siteId' => $template->siteId, 'resourceType' => 'template', 'resourceId' => $template->id, 'desiredGeneration' => 1, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'template-convert-' . $vm->id . '-' . $template->id, 'input' => ['sourceVmId' => $vm->id, 'name' => $template->name], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findTemplate($tenantId, $template->id) ?? $template;
        return $this->templateView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function cloneVmFromTemplate(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_template', 'clone', trim($id));
        $tenantId = $ctx->tenant->id;
        $template = $this->findTemplateOrFail($ctx, $id);
        if ($template->status !== 'active') throw HttpException::conflict('Only active Skywriter templates can be cloned.', 'skywriter_template_inactive');
        $approvalRef = $this->assertVmGate($ctx, $input, 'clone', ['operationType' => 'template.clone', 'siteId' => $template->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => '', 'desiredGeneration' => 1, 'input' => ['templateId' => $template->id, 'name' => trim((string) ($input['name'] ?? ''))]]);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'vm', $name, null, $errors);
        $poolId = trim((string) ($input['vmPoolId'] ?? ''));
        $pool = $poolId !== '' ? $this->repo->findVmPool($tenantId, $poolId) : null;
        if ($poolId !== '' && $pool === null) $errors['vmPoolId'] = 'Choose an existing Skywriter VM pool.';
        $config = $template->config;
        if (!isset($config['guestImageId']) && $template->guestImageId !== null) $config['guestImageId'] = $template->guestImageId;
        if (!isset($config['cloudInit']) && $template->cloudInit !== []) $config['cloudInit'] = $template->cloudInit;
        $config['ciId'] = null;
        $config['siteId'] = $config['siteId'] ?? $template->siteId;
        $this->validateVmConfig($config, $ctx, $errors);
        $this->assertVmQuotaAllows($ctx, $config, null);
        if ($pool !== null) $this->assertVmPoolLimit($ctx, $pool, $config, null);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $vm = $this->makeVmShell($tenantId, $name, trim((string) ($input['description'] ?? '')), $config, $actorId, $now, $pool?->id, $template->id, null, null);
        $vm->templateId = $template->id;
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.created', $this->vmEventPayload($vm), 'virtual-machine-created-' . $vm->id);
        $operation = $this->recordOperation($ctx, ['type' => 'template.clone', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'template-clone-' . $template->id . '-' . $vm->id, 'input' => ['templateId' => $template->id, 'name' => $vm->name, 'currentState' => 'defined'] + $this->vmOperationInput($vm, 'defined'), 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        if (($operation['status'] ?? '') === 'succeeded' && $fresh->state === 'pending') { $fresh->state = 'defined'; $fresh->updatedAt = Dates::now(); $this->repo->saveVm($fresh); }
        $this->syncCmdbVm($ctx, $fresh, 'virtual_machine.clone', true, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function listVms(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'read', 'vms');
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $vmPoolId = trim((string) ($filters['vmPoolId'] ?? ''));
        $state = trim((string) ($filters['state'] ?? ''));
        $observedState = trim((string) ($filters['observedState'] ?? ''));
        $items = [];
        foreach ($this->repo->vmsForTenant($ctx->tenant->id) as $vm) {
            if ($siteId !== '' && $vm->siteId !== $siteId) continue;
            if ($vmPoolId !== '' && (string) $vm->vmPoolId !== $vmPoolId) continue;
            if ($state !== '' && $vm->state !== $state) continue;
            if ($observedState !== '' && $vm->observedState !== $observedState) continue;
            if ($search !== '' && !str_contains(strtolower($vm->name . ' ' . $vm->description), $search)) continue;
            $items[] = $this->vmView($ctx, $vm);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['search' => $search, 'siteId' => $siteId, 'vmPoolId' => $vmPoolId, 'state' => $state, 'observedState' => $observedState], 'permissions' => ['canManageVms' => SkywriterPolicies::vmTenantMutable($ctx), 'canUseConsole' => SkywriterPolicies::consoleUsable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showVm(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'read', trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        $tenantId = $ctx->tenant->id;
        $view = $this->vmView($ctx, $vm);
        $view['operations'] = array_map(fn (SkywriterOperationDTO $op): array => $this->operationView($ctx, $op), array_values(array_filter($this->repo->operationsForTenant($tenantId), static fn (SkywriterOperationDTO $op): bool => $op->resourceType === 'virtual_machine' && $op->resourceId === $vm->id)));
        $view['observations'] = array_map(fn (SkywriterObservationDTO $row): array => $this->observationView($ctx, $row), $this->repo->observationsForTenant($tenantId, ['resourceType' => 'virtual_machine', 'resourceId' => $vm->id]));
        $latest = $this->repo->findLatestObservationForResource($tenantId, 'virtual_machine', $vm->id);
        $view['latestObservation'] = $latest !== null ? $this->observationView($ctx, $latest) : null;
        $view['consoleSessions'] = array_values(array_map(fn (SkywriterConsoleSessionDTO $session): array => $this->consoleSessionView($ctx, $session), array_filter($this->repo->consoleSessionsForTenant($tenantId), static fn (SkywriterConsoleSessionDTO $session): bool => $session->vmId === $vm->id)));
        return $view;
    }

    /** @return array<string, mixed> */
    public function createVm(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'create', 'new');
        $tenantId = $ctx->tenant->id;
        $approvalRef = $this->assertVmGate($ctx, $input, 'create', ['operationType' => 'virtual_machine.create', 'siteId' => trim((string) ($input['siteId'] ?? '')), 'resourceType' => 'virtual_machine', 'resourceId' => '', 'desiredGeneration' => 1, 'input' => ['name' => trim((string) ($input['name'] ?? ''))]]);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'vm', $name, null, $errors);
        $vmSpecId = trim((string) ($input['vmSpecId'] ?? ''));
        $spec = $vmSpecId !== '' ? $this->repo->findVmSpec($tenantId, $vmSpecId) : null;
        if ($vmSpecId !== '' && $spec === null) $errors['vmSpecId'] = 'Choose an existing Skywriter VM spec.';
        $templateId = trim((string) ($input['templateId'] ?? ''));
        $template = $templateId !== '' ? $this->repo->findTemplate($tenantId, $templateId) : null;
        if ($templateId !== '' && $template === null) $errors['templateId'] = 'Choose an existing Skywriter template.';
        $base = $spec !== null ? array_merge(['siteId' => $spec->siteId, 'clusterId' => $spec->clusterId, 'hostId' => $spec->hostId, 'cpuCores' => $spec->cpuCores, 'memoryGiB' => $spec->memoryGiB, 'numaEnabled' => $spec->numaEnabled, 'firmware' => $spec->firmware, 'tpmEnabled' => $spec->tpmEnabled, 'bootOrder' => $spec->bootOrder, 'disks' => $spec->disks, 'nics' => $spec->nics]) : ($template !== null ? $template->config : []);
        $configInput = array_merge($base, $input);
        $config = $this->validateVmConfig($configInput, $ctx, $errors);
        $poolId = trim((string) ($input['vmPoolId'] ?? ''));
        $pool = $poolId !== '' ? $this->repo->findVmPool($tenantId, $poolId) : null;
        if ($poolId !== '' && $pool === null) $errors['vmPoolId'] = 'Choose an existing Skywriter VM pool.';
        if ($pool !== null && $pool->status !== 'active') $errors['vmPoolId'] = 'Choose an active Skywriter VM pool.';
        if ($pool !== null && $pool->siteId !== null && $pool->siteId !== '' && $config['siteId'] !== $pool->siteId) $errors['vmPoolId'] = 'The VM pool belongs to a different Skywriter site.';
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertVmQuotaAllows($ctx, $config, null);
        if ($pool !== null) $this->assertVmPoolLimit($ctx, $pool, $config, null);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $vm = $this->makeVmShell($tenantId, $name, trim((string) ($input['description'] ?? '')), $config, $actorId, $now, $pool?->id, $template?->id, $spec?->id, null);
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.created', $this->vmEventPayload($vm), 'virtual-machine-created-' . $vm->id);
        $this->syncVmDesired($ctx, $vm);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.create', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'vm-create-' . $vm->id, 'input' => $this->vmOperationInput($vm, 'defined') + ['approvalRef' => $approvalRef], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        if (($operation['status'] ?? '') === 'succeeded' && $fresh->state === 'pending') {
            $fresh->state = 'defined'; $fresh->updatedAt = Dates::now(); $this->repo->saveVm($fresh);
            $this->publish($ctx, 'virtual_machine.transitioned', ['virtualMachineId' => $fresh->id, 'virtualMachineName' => $fresh->name, 'siteId' => $fresh->siteId, 'previousState' => 'pending', 'state' => 'defined', 'operationType' => 'virtual_machine.create', 'desiredGeneration' => $fresh->desiredGeneration, 'observedGeneration' => $fresh->observedGeneration], 'vm-transitioned-' . $fresh->id . '-g' . $fresh->desiredGeneration);
        }
        $this->syncCmdbVm($ctx, $fresh, 'virtual_machine.create', true, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function updateVm(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'update', trim($id));
        $tenantId = $ctx->tenant->id;
        $vm = $this->findVmOrFail($ctx, $id);
        $previousCiId = $vm->ciId;
        if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot be updated.', 'skywriter_vm_deleted');
        $cloudInitInputKeys = ['hostname', 'sshAuthorizedKeys', 'networkConfig', 'consolePassword', 'consolePasswordHash', 'enableSerialConsole', 'provisioningMode'];
        $configKeys = array_merge(['siteId', 'clusterId', 'hostId', 'cpuCores', 'memoryGiB', 'numaEnabled', 'firmware', 'tpmEnabled', 'bootOrder', 'disks', 'nics', 'antiAffinityTags', 'ciId', 'vmPoolId', 'guestImageId', 'cloudInit'], $cloudInitInputKeys);
        if ($vm->state === 'running') {
            foreach ($configKeys as $key) if (array_key_exists($key, $input)) throw HttpException::conflict('Stop the virtual machine before changing its configuration.', 'skywriter_vm_running');
        }
        $errors = [];
        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : $vm->name;
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'vm', $name, $vm->id, $errors);
        $merged = $this->vmConfigFromVm($vm);
        foreach (['siteId', 'clusterId', 'hostId', 'cpuCores', 'memoryGiB', 'numaEnabled', 'firmware', 'tpmEnabled', 'bootOrder', 'disks', 'nics', 'antiAffinityTags', 'ciId', 'guestImageId'] as $key) {
            if (array_key_exists($key, $input)) $merged[$key] = $input[$key];
        }
        if (array_key_exists('cloudInit', $input) && is_array($input['cloudInit'])) {
            $merged['cloudInit'] = array_merge(is_array($merged['cloudInit'] ?? null) ? $merged['cloudInit'] : [], $input['cloudInit']);
        }
        foreach ($cloudInitInputKeys as $ciKey) {
            if (array_key_exists($ciKey, $input)) {
                if (!is_array($merged['cloudInit'] ?? null)) $merged['cloudInit'] = [];
                $merged['cloudInit'][$ciKey] = $input[$ciKey];
            }
        }
        $oldConfig = $this->vmConfigFromVm($vm);
        $config = $this->validateVmConfig($merged, $ctx, $errors);
        $poolId = array_key_exists('vmPoolId', $input) ? trim((string) ($input['vmPoolId'] ?? '')) : (string) ($vm->vmPoolId ?? '');
        $pool = $poolId !== '' ? $this->repo->findVmPool($tenantId, $poolId) : null;
        if ($poolId !== '' && $pool === null) $errors['vmPoolId'] = 'Choose an existing Skywriter VM pool.';
        if ($pool !== null && $pool->siteId !== null && $pool->siteId !== '' && $config['siteId'] !== $pool->siteId) $errors['vmPoolId'] = 'The VM pool belongs to a different Skywriter site.';
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertVmQuotaDelta($ctx, $oldConfig, $config, $vm);
        $vm->name = $name;
        if (array_key_exists('description', $input)) $vm->description = trim((string) $input['description']);
        $this->applyVmConfig($vm, $config);
        $vm->vmPoolId = $pool?->id;
        $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null;
        $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.updated', $this->vmEventPayload($vm), 'virtual-machine-updated-' . $vm->id . '-g' . $vm->desiredGeneration);
        $this->syncVmDesired($ctx, $vm);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.update', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-update-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $vm->state)], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        if ($previousCiId !== $fresh->ciId && $previousCiId !== null && $previousCiId !== '' && $this->cmdb !== null) {
            try {
                $this->cmdb->unlinkForResourceInternal($ctx, 'virtual_machine', $fresh->id);
            } catch (\Throwable) {
            }
        }
        $this->syncCmdbVm($ctx, $fresh, 'virtual_machine.update', true, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function deleteVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'delete', trim($id));
        $tenantId = $ctx->tenant->id;
        $vm = $this->findVmOrFail($ctx, $id);
        if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Virtual machine is already deleting or deleted.', 'skywriter_vm_deleted');
        $approvalRef = $this->assertVmGate($ctx, $input, 'delete', ['operationType' => 'virtual_machine.delete', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration + 1, 'input' => ['name' => $vm->name]]);
        $previous = $vm->state;
        $vm->state = 'deleting'; $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null;
        $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.transitioned', ['virtualMachineId' => $vm->id, 'virtualMachineName' => $vm->name, 'siteId' => $vm->siteId, 'previousState' => $previous, 'state' => 'deleting', 'operationType' => 'virtual_machine.delete', 'desiredGeneration' => $vm->desiredGeneration, 'observedGeneration' => $vm->observedGeneration], 'vm-transitioned-' . $vm->id . '-g' . $vm->desiredGeneration);
        $this->syncVmDesired($ctx, $vm);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.delete', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'vm-delete-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, 'deleted') + ['approvalRef' => $approvalRef], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        if (($operation['status'] ?? '') === 'succeeded') {
            $fresh->state = 'deleted'; $fresh->observedState = 'deleted'; $fresh->providerStatus = 'succeeded'; $fresh->updatedAt = Dates::now();
            $this->repo->saveVm($fresh);
            $this->publish($ctx, 'virtual_machine.deleted', $this->vmEventPayload($fresh), 'virtual-machine-deleted-' . $fresh->id);
        }
        $this->syncCmdbVm($ctx, $fresh, 'virtual_machine.delete', false, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['deleted' => ($operation['status'] ?? '') === 'succeeded', 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function startVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->vmAction($ctx, $id, 'start', $input);
    }

    /** @return array<string, mixed> */
    public function stopVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->vmAction($ctx, $id, 'stop', $input);
    }

    /** @return array<string, mixed> */
    public function restartVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        return $this->vmAction($ctx, $id, 'restart', $input);
    }

    /** @return array<string, mixed> */
    public function cloneVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'clone', trim($id));
        $tenantId = $ctx->tenant->id;
        $source = $this->findVmOrFail($ctx, $id);
        if (in_array($source->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot be cloned.', 'skywriter_vm_deleted');
        $approvalRef = $this->assertVmGate($ctx, $input, 'clone', ['operationType' => 'virtual_machine.clone', 'siteId' => $source->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => '', 'desiredGeneration' => 1, 'input' => ['sourceVmId' => $source->id]]);
        $errors = [];
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        $this->assertUniqueVmName($tenantId, 'vm', $name, null, $errors);
        $config = $this->vmConfigFromVm($source);
        $config['ciId'] = null;
        $poolId = array_key_exists('vmPoolId', $input) ? trim((string) ($input['vmPoolId'] ?? '')) : (string) ($source->vmPoolId ?? '');
        $pool = $poolId !== '' ? $this->repo->findVmPool($tenantId, $poolId) : null;
        if ($poolId !== '' && $pool === null) $errors['vmPoolId'] = 'Choose an existing Skywriter VM pool.';
        $this->validateVmConfig($config, $ctx, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $this->assertVmQuotaAllows($ctx, $config, null);
        if ($pool !== null) $this->assertVmPoolLimit($ctx, $pool, $config, null);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $vm = $this->makeVmShell($tenantId, $name, trim((string) ($input['description'] ?? $source->description)), $config, $actorId, $now, $pool?->id, $source->templateId, $source->vmSpecId, $source->id);
        $vm->attachedVolumeIds = [];
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.created', $this->vmEventPayload($vm), 'virtual-machine-created-' . $vm->id);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.clone', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'vm-clone-' . $source->id . '-' . $vm->id, 'input' => ['sourceVmId' => $source->id, 'name' => $vm->name, 'currentState' => 'defined'] + $this->vmOperationInput($vm, 'defined'), 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        if (($operation['status'] ?? '') === 'succeeded' && $fresh->state === 'pending') { $fresh->state = 'defined'; $fresh->updatedAt = Dates::now(); $this->repo->saveVm($fresh); }
        $this->syncCmdbVm($ctx, $fresh, 'virtual_machine.clone', true, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function snapshotVm(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'snapshot', trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        if (!in_array($vm->state, ['defined', 'running', 'stopped'], true)) throw HttpException::conflict('Only defined, running or stopped virtual machines can be snapshotted.', 'invalid_vm_transition', ['from' => $vm->state, 'to' => 'snapshot']);
        $approvalRef = $this->assertVmGate($ctx, $input, 'snapshot', ['operationType' => 'virtual_machine.snapshot', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'input' => ['name' => trim((string) ($input['name'] ?? ''))]]);
        $snapshotName = trim((string) ($input['name'] ?? ($vm->name . ' snapshot')));
        if (mb_strlen($snapshotName) < 2 || mb_strlen($snapshotName) > 120) throw HttpException::validation(['name' => 'Snapshot name must be between 2 and 120 characters.']);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.snapshot', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: 'vm-snapshot-' . $vm->id . '-' . bin2hex(random_bytes(4)), 'input' => ['vmName' => $vm->name, 'snapshotName' => $snapshotName, 'volumeIds' => $vm->attachedVolumeIds, 'currentState' => $vm->state, 'approvalRef' => $approvalRef], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $this->publish($ctx, 'virtual_machine.snapshot_requested', ['virtualMachineId' => $vm->id, 'virtualMachineName' => $vm->name, 'siteId' => $vm->siteId, 'snapshotName' => $snapshotName, 'operationId' => (string) ($operation['id'] ?? '')], 'vm-snapshot-requested-' . $vm->id . '-' . (string) ($operation['id'] ?? ''));
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function attachVmVolume(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'attach_volume', trim($id));
        $tenantId = $ctx->tenant->id;
        $vm = $this->findVmOrFail($ctx, $id);
        if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot attach volumes.', 'skywriter_vm_deleted');
        $errors = [];
        $volumeId = trim((string) ($input['volumeId'] ?? ''));
        $volume = $volumeId !== '' ? $this->repo->findVolume($tenantId, $volumeId) : null;
        if ($volume === null) $errors['volumeId'] = 'Choose an existing Skywriter volume.';
        if ($volume !== null && in_array($volume->status, ['deleting', 'deleted'], true)) $errors['volumeId'] = 'The volume is deleted or deleting.';
        if (in_array($volumeId, $vm->attachedVolumeIds, true)) $errors['volumeId'] = 'The volume is already attached to this virtual machine.';
        foreach ($this->repo->vmsForTenant($tenantId) as $other) {
            if ($other->id !== $vm->id && in_array($volumeId, $other->attachedVolumeIds, true)) { $errors['volumeId'] = 'The volume is attached to another virtual machine.'; break; }
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $vm->attachedVolumeIds[] = $volumeId;
        $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null; $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.updated', $this->vmEventPayload($vm), 'vm-volume-attach-' . $vm->id . '-g' . $vm->desiredGeneration);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.attach_volume', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-attach-volume-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $vm->state) + ['volumeId' => $volumeId]], false);
        $fresh = $this->repo->findVm($tenantId, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function detachVmVolume(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'detach_volume', trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        $volumeId = trim((string) ($input['volumeId'] ?? ''));
        if ($volumeId === '' || !in_array($volumeId, $vm->attachedVolumeIds, true)) throw HttpException::validation(['volumeId' => 'Choose a volume attached to this virtual machine.']);
        $vm->attachedVolumeIds = array_values(array_filter($vm->attachedVolumeIds, static fn (string $v): bool => $v !== $volumeId));
        $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null; $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.updated', $this->vmEventPayload($vm), 'vm-volume-detach-' . $vm->id . '-g' . $vm->desiredGeneration);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.detach_volume', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-detach-volume-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $vm->state) + ['volumeId' => $volumeId]], false);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function attachVmNetwork(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'attach_network', trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        if (in_array($vm->state, ['deleting', 'deleted'], true)) throw HttpException::conflict('Deleted or deleting virtual machines cannot attach networks.', 'skywriter_vm_deleted');
        $errors = [];
        $networkId = trim((string) ($input['networkId'] ?? ''));
        $network = $networkId !== '' ? $this->repo->findNetwork($networkId) : null;
        if ($network === null) $errors['networkId'] = 'Choose an existing Skywriter network.';
        elseif ($network->siteId !== $vm->siteId) $errors['networkId'] = 'The network belongs to a different Skywriter site.';
        $subnetId = trim((string) ($input['subnetId'] ?? ''));
        if ($subnetId !== '') {
            $subnet = $this->repo->findSubnet($subnetId);
            if ($subnet === null) $errors['subnetId'] = 'Choose an existing Skywriter subnet.';
            elseif ($network !== null && $subnet->networkId !== $network->id) $errors['subnetId'] = 'The subnet belongs to a different Skywriter network.';
        }
        $model = strtolower(trim((string) ($input['model'] ?? 'virtio')));
        if (!in_array($model, $this->configIds('vmNicModels', ['virtio', 'e1000']), true)) $errors['model'] = 'Select a valid NIC model.';
        if (count($vm->nics) >= 8) $errors['networkId'] = 'A virtual machine can have at most 8 network interfaces.';
        foreach ($vm->nics as $nic) if (($nic['networkId'] ?? '') === $networkId) { $errors['networkId'] = 'The network is already attached to this virtual machine.'; break; }
        if ($errors !== []) throw HttpException::validation($errors);
        $nic = ['networkId' => $networkId, 'model' => $model];
        if ($subnetId !== '') $nic['subnetId'] = $subnetId;
        $vm->nics[] = $nic;
        $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null; $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.updated', $this->vmEventPayload($vm), 'vm-network-attach-' . $vm->id . '-g' . $vm->desiredGeneration);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.attach_network', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-attach-network-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $vm->state) + $nic], false);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function detachVmNetwork(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', 'detach_network', trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        $networkId = trim((string) ($input['networkId'] ?? ''));
        $index = null;
        foreach ($vm->nics as $i => $nic) if (($nic['networkId'] ?? '') === $networkId) { $index = $i; break; }
        if ($networkId === '' || $index === null) throw HttpException::validation(['networkId' => 'Choose a network attached to this virtual machine.']);
        array_splice($vm->nics, $index, 1);
        $vm->nics = array_values($vm->nics);
        $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null; $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.updated', $this->vmEventPayload($vm), 'vm-network-detach-' . $vm->id . '-g' . $vm->desiredGeneration);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.detach_network', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-detach-network-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $vm->state) + ['networkId' => $networkId]], false);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    public function requestConsole(AuthContextDTO $ctx, string $vmId, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_console_session', 'create', 'new');
        $vm = $this->findVmOrFail($ctx, $vmId);
        if ($vm->observedState !== 'running') throw HttpException::conflict('The virtual machine must be observed running before opening a console.', 'skywriter_vm_not_running', ['vmId' => $vm->id, 'observedState' => $vm->observedState, 'state' => $vm->state]);
        $approvalRef = $this->assertVmGate($ctx, $input, 'console', ['operationType' => 'virtual_machine.console', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'input' => ['vmId' => $vm->id]]);
        $protocol = strtolower(trim((string) ($input['protocol'] ?? 'vnc')));
        if (!in_array($protocol, $this->configIds('consoleProtocols', SkywriterConsoleSessionDTO::PROTOCOLS), true)) throw HttpException::validation(['protocol' => 'Select a supported console protocol.']);
        $console = is_array($this->config()['console'] ?? null) ? $this->config()['console'] : [];
        $gatewayUrl = trim((string) ($console['gatewayUrl'] ?? ''));
        if ($gatewayUrl === '') throw new HttpException(503, 'console_not_configured', 'The Skywriter console gateway URL is not configured.');
        $ttl = max(30, min((int) ($console['maxTtlSeconds'] ?? 900), (int) ($console['sessionTtlSeconds'] ?? 300)));
        $signingKey = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
        if ($signingKey !== null && $signingKey->status !== 'active') {
            throw HttpException::conflict('The Skywriter console signing key is not active.', 'console_signing_key_inactive', ['status' => $signingKey->status]);
        }
        $token = bin2hex(random_bytes(24));
        $now = Dates::now();
        $leaderContext = $this->leaderContext($ctx);
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $session = new SkywriterConsoleSessionDTO(Ids::new('swcon'), $ctx->tenant->id, $vm->id, $vm->siteId, $protocol, $gatewayUrl, hash('sha256', $token), 'requested', $expiresAt, null, null, null, null, $ctx->actorId(), $ctx->actorName(), $now, $now, $signingKey?->keyId ?? '', $signingKey?->keyVersion ?? 0);
        $this->repo->saveConsoleSession($session);
        $this->publish($ctx, 'console_session.requested', ['sessionId' => $session->id, 'vmId' => $vm->id, 'siteId' => $vm->siteId, 'protocol' => $protocol, 'expiresAt' => $expiresAt], 'console-session-requested-' . $session->id);
        $operation = $this->recordOperation($ctx, ['type' => 'virtual_machine.console', 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => 'vm-console-' . $session->id, 'input' => ['vmId' => $vm->id, 'sessionId' => $session->id, 'protocol' => $protocol, 'gatewayUrl' => $gatewayUrl, 'currentState' => $vm->observedState, 'approvalRef' => $approvalRef], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findConsoleSession($ctx->tenant->id, $session->id) ?? $session;
        return [
            'session' => $this->consoleSessionView($ctx, $fresh),
            'token' => $token,
            'gateway' => ['url' => $fresh->gatewayUrl, 'protocol' => $fresh->protocol, 'originRequired' => true, 'expiresAt' => $fresh->expiresAt],
            'operation' => $operation,
        ];
    }

    /** @return array<string, mixed> */
    public function listConsoleSessions(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_console_session', 'read', 'sessions');
        $vmId = trim((string) ($filters['vmId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->consoleSessionsForTenant($ctx->tenant->id) as $session) {
            if ($vmId !== '' && $session->vmId !== $vmId) continue;
            if ($status !== '' && $session->status !== $status) continue;
            $items[] = $this->consoleSessionView($ctx, $session);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['vmId' => $vmId, 'status' => $status], 'permissions' => ['canUseConsole' => SkywriterPolicies::consoleUsable($ctx)]];
    }

    /** @return array<string, mixed> */
    public function showConsoleSession(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantVm($ctx, 'skywriter_console_session', 'read', trim($id));
        return $this->consoleSessionView($ctx, $this->findConsoleSessionOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function startConsoleSession(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_console_session', 'start', trim($id));
        $session = $this->findConsoleSessionOrFail($ctx, $id);
        if (in_array($session->status, ['active', 'ended'], true)) throw HttpException::conflict('This console session token has already been redeemed.', 'console_token_replayed', ['sessionId' => $session->id, 'status' => $session->status]);
        if ($session->status === 'expired' || ($session->expiresAt !== '' && strtotime($session->expiresAt) <= time())) {
            $session->status = 'expired'; $session->updatedAt = Dates::now(); $this->repo->saveConsoleSession($session);
            throw HttpException::conflict('This console session token has expired.', 'console_token_expired', ['sessionId' => $session->id, 'expiresAt' => $session->expiresAt]);
        }
        $token = trim((string) ($input['token'] ?? ''));
        if ($token === '' || !hash_equals($session->tokenHash, hash('sha256', $token))) throw HttpException::forbidden('The console session token is invalid.', 'console_token_invalid');
        if ($session->signingKeyId !== '') {
            $currentKey = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
            if ($currentKey === null || $currentKey->status !== 'active' || $currentKey->keyId !== $session->signingKeyId || ($session->signingKeyVersion > 0 && $currentKey->keyVersion !== $session->signingKeyVersion)) {
                throw HttpException::conflict('This console session was signed with a rotated or revoked signing key.', 'console_signing_key_stale', ['sessionId' => $session->id, 'keyId' => $session->signingKeyId]);
            }
        }
        $origin = trim((string) ($input['origin'] ?? ''));
        $allowed = is_array($this->config()['console']['allowedOrigins'] ?? null) ? $this->config()['console']['allowedOrigins'] : [];
        if ($origin === '' || !in_array($origin, $allowed, true)) throw HttpException::forbidden('The console WebSocket origin is not allowed.', 'console_origin_forbidden', ['origin' => $origin]);
        $now = Dates::now();
        $session->status = 'active'; $session->startedAt = $now; $session->origin = $origin; $session->updatedAt = $now;
        $this->repo->saveConsoleSession($session);
        $this->publish($ctx, 'console_session.started', ['sessionId' => $session->id, 'vmId' => $session->vmId, 'siteId' => $session->siteId, 'protocol' => $session->protocol, 'origin' => $origin, 'startedAt' => $now], 'console-session-started-' . $session->id);
        return $this->consoleSessionView($ctx, $session);
    }

    /** @return array<string, mixed> */
    public function endConsoleSession(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantVm($ctx, 'skywriter_console_session', 'end', trim($id));
        $session = $this->findConsoleSessionOrFail($ctx, $id);
        if ($session->status === 'ended') return $this->consoleSessionView($ctx, $session);
        $now = Dates::now();
        $session->status = 'ended'; $session->endedAt = $now; $session->endedBy = $ctx->actorId(); $session->updatedAt = $now;
        $this->repo->saveConsoleSession($session);
        $this->publish($ctx, 'console_session.ended', ['sessionId' => $session->id, 'vmId' => $session->vmId, 'siteId' => $session->siteId, 'protocol' => $session->protocol, 'endedAt' => $now], 'console-session-ended-' . $session->id);
        return $this->consoleSessionView($ctx, $session);
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function approvalParent(AuthContextDTO $ctx, string $operationId): array
    {
        $operation = $this->repo->findOperation($ctx->tenant->id, trim($operationId));
        if ($operation === null) throw HttpException::notFound('Skywriter operation not found.', 'skywriter_operation_not_found');
        return [
            'type' => 'skywriter_operation',
            'id' => $operation->id,
            'reference' => $operation->type . ' ' . $operation->id,
            'title' => 'Skywriter operation ' . $operation->type . ($operation->resourceId !== '' ? ' on ' . $operation->resourceType . ' ' . $operation->resourceId : ''),
            'createdById' => $operation->requestedBy !== '' ? $operation->requestedBy : null,
        ];
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function planApprovalParent(AuthContextDTO $ctx, string $planId): array
    {
        if ($this->plans === null) {
            throw HttpException::notFound('Skywriter plan not found.', 'skywriter_plan_not_found');
        }
        return $this->plans->approvalParent($ctx, $planId);
    }

    /** @return array<string, mixed> */
    public function decideOperationApproval(AuthContextDTO $ctx, string $operationId, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $operation = $this->findOperationOrFail($ctx, $operationId);
        $canManage = $this->authorization->can($ctx, 'skywriter_operation', 'manage', ['id' => $operation->id, 'tenantId' => $ctx->tenant->id]);
        $canApprove = $ctx->tokenAllows('app:skywriter:approve') && $ctx->can('app:skywriter:approve');
        if (!$canManage && !$canApprove) throw HttpException::forbidden('You do not have permission to manage or approve Skywriter operations.');
        if ($operation->approvalId === '') throw HttpException::conflict('This Skywriter operation has no approval request.', 'approval_not_found');
        if ($this->approvals === null) throw new HttpException(503, 'approval_service_unavailable', 'The shared approval service is not available.');
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject'], true)) throw HttpException::validation(['action' => 'Select approve or reject.']);
        $decisionInput = ['action' => $action, 'note' => trim((string) ($input['note'] ?? $input['decisionNote'] ?? ''))];
        if ($action === 'reject' && mb_strlen($decisionInput['note']) < 3) throw HttpException::validation(['note' => 'Enter a short reason for rejecting this approval.']);
        $detail = $this->approvals->decide($ctx, $operation->approvalId, $decisionInput);
        $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
        $status = (string) ($approval['status'] ?? 'pending');
        $now = Dates::now();
        if ($status === 'approved') {
            $operation->status = 'approved'; $operation->providerStatus = 'approved'; $operation->lastError = null;
            $this->publish($ctx, 'operation.approved', $this->operationEventPayload($operation), 'operation-approved-' . $operation->id);
        } elseif ($status === 'rejected') {
            $operation->status = 'cancelled'; $operation->providerStatus = 'rejected'; $operation->error = 'Approval rejected.';
            $operation->completedAt = $now;
            $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-rejected-' . $operation->id);
        }
        $operation->updatedAt = $now;
        $this->repo->saveOperation($operation);
        $this->publish($ctx, 'approval.decided', [
            'operationId' => $operation->id, 'operationType' => $operation->type, 'approvalId' => $operation->approvalId,
            'gate' => 'operation', 'status' => $status, 'decision' => $action, 'siteId' => $operation->siteId,
        ], 'skywriter-approval-decided-' . $operation->approvalId . '-' . $status . '-' . $now);
        return ['operation' => $this->operationView($ctx, $operation), 'approval' => $approval];
    }

    /** @return array<string, mixed> */
    public function listLeases(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantLease($ctx, 'read', 'leases');
        $operationId = trim((string) ($filters['operationId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $items = [];
        foreach ($this->repo->leasesForTenant($ctx->tenant->id) as $lease) {
            if ($operationId !== '' && $lease->operationId !== $operationId) continue;
            if ($siteId !== '' && $lease->siteId !== $siteId) continue;
            if ($status !== '' && $lease->status !== $status) continue;
            $items[] = $this->leaseView($ctx, $lease);
        }
        return ['items' => $items, 'total' => count($items), 'filters' => ['operationId' => $operationId, 'siteId' => $siteId, 'status' => $status], 'permissions' => ['canManageLeases' => $this->authorization->can($ctx, 'skywriter_operation', 'manage', ['id' => 'operations', 'tenantId' => $ctx->tenant->id])]];
    }

    /** @return array<string, mixed> */
    public function showLease(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanTenantLease($ctx, 'read', trim($id));
        return $this->leaseView($ctx, $this->findLeaseOrFail($ctx, $id));
    }

    /** @return array<string, mixed> */
    public function acquireLease(AuthContextDTO $ctx, string $operationId, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $this->assertCanTenantOperation($ctx, 'manage', trim($operationId));
        $operation = $this->findOperationOrFail($ctx, $operationId);
        $this->assertOperationLeaderFence($ctx, $operation);
        if ($operation->resourceType === 'host') {
            $host = $this->repo->findHost($operation->resourceId);
            if ($host !== null) $this->assertHostEpochPayload($host, $input);
        }
        $this->assertResourceNotFenced($operation->siteId, $operation->resourceType === 'host' ? $operation->resourceId : '', $operation->resourceType, $operation->resourceId);
        if ($this->identity !== null) $this->identity->assertOperationNotRevoked($operation);
        if (!in_array($operation->status, ['approved', 'queued'], true)) {
            throw HttpException::conflict('Only approved or queued Skywriter operations can be leased.', 'invalid_operation_status', ['status' => $operation->status]);
        }
        if ($operation->status === 'queued' && $operation->approvalId !== '') {
            throw HttpException::conflict('The Skywriter operation approval has not been approved.', 'approval_not_approved', ['approvalId' => $operation->approvalId]);
        }
        $config = is_array($this->config()['leases'] ?? null) ? $this->config()['leases'] : [];
        $min = max(5, (int) ($config['minTtlSeconds'] ?? 30));
        $max = max($min, (int) ($config['maxTtlSeconds'] ?? 3600));
        $ttl = max($min, min($max, (int) ($input['ttlSeconds'] ?? ($config['ttlSeconds'] ?? 300))));
        $maxEpoch = 0;
        foreach ($this->repo->leasesForTenant($ctx->tenant->id) as $existing) {
            if ($existing->operationId === $operation->id || ($operation->siteId !== '' && $existing->siteId === $operation->siteId)) {
                $maxEpoch = max($maxEpoch, $existing->epoch);
            }
        }
        $epoch = max($maxEpoch + 1, $operation->epoch + 1);
        $token = bin2hex(random_bytes(24));
        $now = Dates::now();
        $leaderContext = $this->leaderContext($ctx);
        $cache = [
            'operationId' => $operation->id, 'type' => $operation->type, 'siteId' => $operation->siteId,
            'resourceType' => $operation->resourceType, 'resourceId' => $operation->resourceId,
            'desiredGeneration' => $operation->desiredGeneration, 'input' => $operation->input,
        ];
        $lease = new SkywriterLeaseDTO(
            id: Ids::new('swlease'), tenantId: $ctx->tenant->id, operationId: $operation->id, siteId: $operation->siteId,
            epoch: $epoch, holder: trim((string) ($input['holder'] ?? $ctx->actorName())) ?: $ctx->actorName(),
            tokenHash: hash('sha256', $token), desiredGeneration: $operation->desiredGeneration,
            snapshotHash: hash('sha256', (string) json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            status: 'active', expiresAt: gmdate('Y-m-d\TH:i:s\Z', time() + $ttl),
            createdBy: $ctx->actorId(), createdByName: $ctx->actorName(), createdAt: $now, updatedAt: $now,
            leaderEpoch: $leaderContext['leaderEpoch'], fencingToken: $leaderContext['fencingToken'],
        );
        $this->repo->saveLease($lease);
        $operation->status = 'leased'; $operation->providerStatus = 'leased';
        $operation->leaseId = $lease->id; $operation->epoch = $epoch; $operation->updatedAt = $now;
        $this->repo->saveOperation($operation);
        $this->publish($ctx, 'lease.acquired', $this->leaseEventPayload($lease), 'lease-acquired-' . $lease->id);
        $this->publish($ctx, 'operation.leased', $this->operationEventPayload($operation), 'operation-leased-' . $operation->id . '-e' . $epoch);
        return ['lease' => $this->leaseView($ctx, $lease), 'token' => $token, 'operation' => $this->operationView($ctx, $operation)];
    }

    /** @return array<string, mixed> */
    public function renewLease(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneAvailable($ctx);
        $this->assertCanTenantLease($ctx, 'manage', trim($id));
        $lease = $this->findLeaseOrFail($ctx, $id);
        $this->assertLeaseUsable($ctx, $lease, trim((string) ($input['token'] ?? '')));
        $config = is_array($this->config()['leases'] ?? null) ? $this->config()['leases'] : [];
        $min = max(5, (int) ($config['minTtlSeconds'] ?? 30));
        $max = max($min, (int) ($config['maxTtlSeconds'] ?? 3600));
        $ttl = max($min, min($max, (int) ($input['ttlSeconds'] ?? ($config['ttlSeconds'] ?? 300))));
        $lease->expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + $ttl);
        $lease->updatedAt = Dates::now();
        $this->repo->saveLease($lease);
        $this->publish($ctx, 'lease.renewed', $this->leaseEventPayload($lease), 'lease-renewed-' . $lease->id . '-' . $lease->expiresAt);
        return $this->leaseView($ctx, $lease);
    }

    /** @return array<string, mixed> */
    public function releaseLease(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanTenantLease($ctx, 'manage', trim($id));
        $lease = $this->findLeaseOrFail($ctx, $id);
        if ($lease->status === 'released') return $this->leaseView($ctx, $lease);
        $now = Dates::now();
        $lease->status = 'released'; $lease->releasedAt = $now; $lease->updatedAt = $now;
        $this->repo->saveLease($lease);
        $operation = $this->repo->findOperation($ctx->tenant->id, $lease->operationId);
        if ($operation !== null && $operation->leaseId === $lease->id && in_array($operation->status, ['leased', 'approved'], true)) {
            $operation->status = 'approved'; $operation->providerStatus = 'approved'; $operation->leaseId = ''; $operation->updatedAt = $now;
            $this->repo->saveOperation($operation);
            $this->publish($ctx, 'operation.approved', $this->operationEventPayload($operation), 'operation-released-' . $operation->id . '-e' . $lease->epoch);
        }
        $this->publish($ctx, 'lease.released', $this->leaseEventPayload($lease) + ['reason' => trim((string) ($input['reason'] ?? ''))], 'lease-released-' . $lease->id);
        return $this->leaseView($ctx, $lease);
    }

    /** @return array<string, mixed> */
    public function listSecretRefs(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadSecretRefs($ctx);
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $provider = trim((string) ($filters['provider'] ?? ''));
        $purpose = trim((string) ($filters['purpose'] ?? ''));
        $scopeFilter = trim((string) ($filters['scope'] ?? ''));
        $activeFilter = (string) ($filters['active'] ?? '');
        $platformAdmin = $this->isPlatformSecretAdmin($ctx);
        $items = [];
        foreach ($this->repo->secretRefsForTenant($ctx->tenant->id) as $ref) {
            if (!$platformAdmin && $ref->scope !== 'tenant') continue;
            if ($provider !== '' && $ref->provider !== $provider) continue;
            if ($purpose !== '' && $ref->purpose !== $purpose) continue;
            if ($scopeFilter !== '' && $ref->scope !== $scopeFilter) continue;
            if ($activeFilter === '1' || strtolower($activeFilter) === 'true') { if (!$ref->active) continue; }
            elseif ($activeFilter === '0' || strtolower($activeFilter) === 'false') { if ($ref->active) continue; }
            $haystack = $ref->name . ' ' . $ref->description . ' ' . $ref->provider . ' ' . $ref->purpose . ($platformAdmin ? ' ' . $ref->path . ' ' . $ref->key : '');
            if ($search !== '' && !str_contains(strtolower($haystack), $search)) continue;
            $items[] = $this->secretRefView($ctx, $ref);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['search' => $search, 'provider' => $provider, 'purpose' => $purpose, 'scope' => $scopeFilter, 'active' => $activeFilter],
            'permissions' => ['canManageSecrets' => $this->isPlatformSecretAdmin($ctx)],
        ];
    }

    /** @return array<string, mixed> */
    public function showSecretRef(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadSecretRefs($ctx);
        $ref = $this->findSecretRefOrFail($ctx, $id);
        if ($ref->scope !== 'tenant' && !$this->isPlatformSecretAdmin($ctx)) throw HttpException::notFound('Skywriter secret reference not found.');
        return $this->secretRefView($ctx, $ref);
    }

    /** @return array<string, mixed> */
    public function createSecretRef(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSecretRefs($ctx, 'create');
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $this->assertNoSecretInput($input, $errors);
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        foreach ($this->repo->secretRefsForTenant($tenantId) as $existing) {
            if ($name !== '' && strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A secret reference with this display name already exists.'; break; }
        }
        $data = $this->validateSecretRefData($input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now(); $actorId = $ctx->actorId();
        $ref = new SkywriterSecretRefDTO(
            id: Ids::new('swsec'), tenantId: $tenantId, name: $name, provider: $data['provider'], purpose: $data['purpose'],
            scope: $data['scope'], path: $data['path'], key: $data['key'], version: $data['version'],
            description: $data['description'], siteId: $data['siteId'], hostId: $data['hostId'],
            rotationPolicyDays: $data['rotationPolicyDays'], expiresAt: $data['expiresAt'],
            lastResolvedAt: $data['lastResolvedAt'], lastRotatedAt: $data['lastRotatedAt'], active: $data['active'],
            metadata: $data['metadata'], createdBy: $actorId, updatedBy: $actorId, createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveSecretRef($ref);
        $this->publish($ctx, 'secret_ref.created', $this->secretRefEventPayload($ref), 'secret-ref-created-' . $ref->id);
        return $this->secretRefView($ctx, $ref);
    }

    /** @return array<string, mixed> */
    public function updateSecretRef(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSecretRefs($ctx, 'update');
        $tenantId = $ctx->tenant->id;
        $ref = $this->findSecretRefOrFail($ctx, $id);
        $errors = [];
        $this->assertNoSecretInput($input, $errors);
        $merged = $ref->toArray();
        foreach (['name', 'provider', 'purpose', 'scope', 'path', 'key', 'version', 'description', 'siteId', 'hostId', 'rotationPolicyDays', 'expiresAt', 'lastResolvedAt', 'lastRotatedAt', 'active', 'metadata'] as $key) {
            if (array_key_exists($key, $input)) $merged[$key] = $input[$key];
        }
        $name = trim((string) ($merged['name'] ?? ''));
        $this->validateVmName($name, $errors);
        foreach ($this->repo->secretRefsForTenant($tenantId) as $existing) {
            if ($existing->id !== $ref->id && $name !== '' && strcasecmp($existing->name, $name) === 0) { $errors['name'] = 'A secret reference with this display name already exists.'; break; }
        }
        $data = $this->validateSecretRefData($merged, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $wasActive = $ref->active;
        $ref->name = $name; $ref->provider = $data['provider']; $ref->purpose = $data['purpose']; $ref->scope = $data['scope'];
        $ref->path = $data['path']; $ref->key = $data['key']; $ref->version = $data['version']; $ref->description = $data['description'];
        $ref->siteId = $data['siteId']; $ref->hostId = $data['hostId']; $ref->rotationPolicyDays = $data['rotationPolicyDays'];
        $ref->expiresAt = $data['expiresAt']; $ref->lastResolvedAt = $data['lastResolvedAt']; $ref->lastRotatedAt = $data['lastRotatedAt'];
        $ref->active = $data['active']; $ref->metadata = $data['metadata'];
        $ref->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $ref->updatedAt = Dates::now();
        $this->repo->saveSecretRef($ref);
        $event = $wasActive && !$ref->active ? 'secret_ref.deactivated' : 'secret_ref.updated';
        $this->publish($ctx, $event, $this->secretRefEventPayload($ref), str_replace('secret_ref.', 'secret-ref-', $event) . '-' . $ref->id . '-' . $ref->updatedAt);
        return $this->secretRefView($ctx, $ref);
    }

    /** @return array<string, mixed> */
    public function deactivateSecretRef(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertCanManageSecretRefs($ctx, 'deactivate');
        $ref = $this->findSecretRefOrFail($ctx, $id);
        if ($ref->active) {
            $ref->active = false; $ref->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $ref->updatedAt = Dates::now();
            $this->repo->saveSecretRef($ref);
            $this->publish($ctx, 'secret_ref.deactivated', $this->secretRefEventPayload($ref), 'secret-ref-deactivated-' . $ref->id . '-' . $ref->updatedAt);
        }
        return $this->secretRefView($ctx, $ref);
    }

    /** @return array<string, mixed> */
    public function listUsage(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadUsage($ctx);
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $projectId = trim((string) ($filters['projectId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $resourceType = strtolower(trim((string) ($filters['resourceType'] ?? '')));
        $resourceId = trim((string) ($filters['resourceId'] ?? ''));
        $metric = strtolower(trim((string) ($filters['metric'] ?? '')));
        $source = strtolower(trim((string) ($filters['source'] ?? '')));
        $periodStartRaw = trim((string) ($filters['periodStart'] ?? $filters['from'] ?? ''));
        $periodEndRaw = trim((string) ($filters['periodEnd'] ?? $filters['to'] ?? ''));
        $errors = [];
        if ($resourceType !== '' && !in_array($resourceType, $this->usageResourceTypeIds(), true)) {
            $errors['resourceType'] = 'Select a valid Skywriter usage resource type.';
        }
        if ($metric !== '' && !in_array($metric, $this->usageMetricIds(), true)) {
            $errors['metric'] = 'Select a valid Skywriter usage metric.';
        }
        if ($source !== '' && !in_array($source, $this->usageSourceIds(), true)) {
            $errors['source'] = 'Select a valid Skywriter usage source.';
        }
        $periodStart = $periodStartRaw !== '' ? $this->normalizeUsagePeriodValue($periodStartRaw, false) : '';
        $periodEnd = $periodEndRaw !== '' ? $this->normalizeUsagePeriodValue($periodEndRaw, true) : '';
        if ($periodStartRaw !== '' && $periodStart === null) $errors['periodStart'] = 'Enter a valid ISO usage period start.';
        if ($periodEndRaw !== '' && $periodEnd === null) $errors['periodEnd'] = 'Enter a valid ISO usage period end.';
        if ($periodStart !== null && $periodEnd !== null && $periodStart !== '' && $periodEnd !== '' && strtotime($periodEnd) < strtotime($periodStart)) {
            $errors['periodEnd'] = 'Period end must be on or after period start.';
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        if (isset($filters['page']) && !isset($filters['offset'])) {
            $offset = (max(1, (int) $filters['page']) - 1) * $limit;
        } else {
            $offset = max(0, min(100000, (int) ($filters['offset'] ?? 0)));
        }
        $matched = [];
        foreach ($this->repo->usageRollupsForTenant($ctx->tenant->id) as $rollup) {
            if ($projectId !== '' && (string) ($rollup->projectId ?? '') !== $projectId) continue;
            if ($siteId !== '' && (string) ($rollup->siteId ?? '') !== $siteId) continue;
            if ($resourceType !== '' && $rollup->resourceType !== $resourceType) continue;
            if ($resourceId !== '' && $rollup->resourceId !== $resourceId) continue;
            if ($metric !== '' && $rollup->metric !== $metric) continue;
            if ($source !== '' && !in_array($source, $rollup->sources, true)) continue;
            if (is_string($periodStart) && $periodStart !== '' && $rollup->periodEnd <= $periodStart) continue;
            if (is_string($periodEnd) && $periodEnd !== '' && $rollup->periodStart >= $periodEnd) continue;
            if ($search !== '') {
                $metricLabel = (string) ($this->usageMetricMeta($rollup->metric)['label'] ?? '');
                $haystack = strtolower(implode(' ', [
                    $rollup->metric, $metricLabel, $rollup->resourceType, $rollup->resourceId,
                    $rollup->projectId ?? '', $rollup->siteId ?? '', $rollup->unit, implode(',', $rollup->sources),
                ]));
                if (!str_contains($haystack, $search)) continue;
            }
            $matched[] = $rollup;
        }
        $totals = [];
        foreach ($matched as $rollup) {
            $key = $rollup->metric . '|' . $rollup->unit;
            if (!isset($totals[$key])) {
                $totals[$key] = [
                    'metric' => $rollup->metric,
                    'metricLabel' => (string) ($this->usageMetricMeta($rollup->metric)['label'] ?? $rollup->metric),
                    'unit' => $rollup->unit,
                    'quantity' => 0.0,
                    'recordCount' => 0,
                    'billableCandidate' => $rollup->billableCandidate,
                ];
            }
            $totals[$key]['quantity'] += $rollup->quantity;
            $totals[$key]['recordCount'] += $rollup->recordCount;
            $totals[$key]['billableCandidate'] = $totals[$key]['billableCandidate'] || $rollup->billableCandidate;
        }
        $total = count($matched);
        $items = array_map(
            fn (SkywriterUsageRollupDTO $rollup): array => $this->usageRollupView($ctx, $rollup),
            array_slice($matched, $offset, $limit)
        );
        $totalsRows = array_values(array_map(static function (array $row): array {
            $row['quantity'] = round($row['quantity'], 6);
            return $row;
        }, $totals));
        usort($totalsRows, static fn (array $a, array $b): int => strcmp((string) $a['metric'], (string) $b['metric']));
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $billingMode = (string) ($settings['billingMode'] ?? $this->config()['defaultBillingMode'] ?? 'disabled');
        return [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'hasMore' => ($offset + $limit) < $total,
            'totals' => $totalsRows,
            'filters' => [
                'search' => $search, 'projectId' => $projectId, 'siteId' => $siteId,
                'resourceType' => $resourceType, 'resourceId' => $resourceId, 'metric' => $metric,
                'source' => $source, 'periodStart' => $periodStartRaw, 'periodEnd' => $periodEndRaw,
                'limit' => $limit, 'offset' => $offset,
            ],
            'billing' => [
                'mode' => $billingMode,
                'enabled' => false,
                'chargingDisabled' => true,
                'metrics' => $this->config()['metrics'] ?? [],
            ],
            'usageSources' => $this->config()['usageSources'] ?? [],
            'usageResourceTypes' => $this->config()['usageResourceTypes'] ?? [],
            'permissions' => [
                'canView' => true,
                'canIngest' => $this->authorization->can($ctx, 'skywriter_usage', 'ingest', ['id' => 'usage', 'tenantId' => $ctx->tenant->id]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showUsageRollup(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanReadUsage($ctx);
        $rollup = $this->repo->findUsageRollup($ctx->tenant->id, trim($id));
        if ($rollup === null) {
            throw HttpException::notFound('Skywriter usage summary not found.');
        }
        return $this->usageRollupView($ctx, $rollup);
    }

    /**
     * Validate, deduplicate and roll up bounded usage records. Provider
     * callbacks pass an actorless scoped context; local demo/tooling callers
     * need Skywriter work permission.
     *
     * @param array<int, array<string, mixed>> $records
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function ingestUsageRecords(AuthContextDTO $ctx, array $records, array $options = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        if (!$ctx->isAppToken()) {
            $this->assertCanIngestUsage($ctx);
        }
        $tenantId = $ctx->tenant->id;
        $limits = $this->usageLimits();
        $maxRecordsPerCall = max(1, min(500, (int) ($this->config()['callbacks']['usageMaxRecords'] ?? 200)));
        if (count($records) > $maxRecordsPerCall) {
            throw HttpException::validation(['records' => 'At most ' . $maxRecordsPerCall . ' usage records are accepted per call.']);
        }
        if ($records !== [] && !array_is_list($records)) {
            throw HttpException::validation(['records' => 'Provide a records list.']);
        }
        $validated = [];
        foreach (array_values($records) as $index => $raw) {
            if (!is_array($raw)) {
                throw HttpException::validation(['records' => 'Usage record at index ' . $index . ' must be an object.']);
            }
            $errors = [];
            $data = $this->validateUsageRecordInput($ctx, $raw, $options, $index, $errors);
            if ($errors !== []) {
                throw HttpException::validation($errors);
            }
            $validated[] = $data;
        }
        $existingKeys = [];
        foreach ($this->repo->usageRecordsForTenant($tenantId) as $existingRecord) {
            if ($existingRecord->idempotencyKey !== '') $existingKeys[$existingRecord->idempotencyKey] = true;
        }
        $existingRollups = [];
        foreach ($this->repo->usageRollupsForTenant($tenantId) as $existingRollup) {
            $existingRollups[$existingRollup->dimensionKey()] = $existingRollup;
        }
        $maxRollups = max(1, (int) ($limits['maxRollups'] ?? 2000));
        $newRecords = [];
        $newKeys = [];
        $touched = [];
        $duplicateCount = 0;
        $now = Dates::now();
        try {
            foreach ($validated as $data) {
                $recordKey = $data['idempotencyKey'];
                if (isset($existingKeys[$recordKey]) || isset($newKeys[$recordKey])) {
                    $duplicateCount++;
                    continue;
                }
                $newKeys[$recordKey] = true;
                $newRecords[] = new SkywriterUsageRecordDTO(
                    id: Ids::new('swuse'),
                    tenantId: $tenantId,
                    projectId: $data['projectId'],
                    siteId: $data['siteId'],
                    resourceType: $data['resourceType'],
                    resourceId: $data['resourceId'],
                    metric: $data['metric'],
                    quantity: $data['quantity'],
                    unit: $data['unit'],
                    periodStart: $data['periodStart'],
                    periodEnd: $data['periodEnd'],
                    source: $data['source'],
                    idempotencyKey: $recordKey,
                    billableCandidate: $data['billableCandidate'],
                    metadata: $data['metadata'],
                    ingestedAt: $now,
                );
                $dimensionKey = SkywriterUsageRollupDTO::keyFor(
                    $tenantId, $data['projectId'], $data['siteId'], $data['resourceType'], $data['resourceId'],
                    $data['metric'], $data['unit'], $data['periodStart'], $data['periodEnd']
                );
                if (isset($touched[$dimensionKey])) {
                    $rollup = $touched[$dimensionKey];
                } elseif (isset($existingRollups[$dimensionKey])) {
                    $rollup = $existingRollups[$dimensionKey];
                } else {
                    if (count($existingRollups) + count($touched) >= $maxRollups) {
                        throw HttpException::validation(['records' => 'Usage rollup capacity for this tenant is full; aggregate or reduce the period/series before ingesting more records.']);
                    }
                    $rollup = new SkywriterUsageRollupDTO(
                        id: Ids::new('swroll'),
                        tenantId: $tenantId,
                        projectId: $data['projectId'],
                        siteId: $data['siteId'],
                        resourceType: $data['resourceType'],
                        resourceId: $data['resourceId'],
                        metric: $data['metric'],
                        unit: $data['unit'],
                        periodStart: $data['periodStart'],
                        periodEnd: $data['periodEnd'],
                        quantity: 0.0,
                        recordCount: 0,
                        billableCandidate: $data['billableCandidate'],
                        sources: [],
                        lastIngestedAt: $now,
                        createdAt: $now,
                        updatedAt: $now,
                    );
                }
                $rollup->quantity += $data['quantity'];
                $rollup->recordCount++;
                $rollup->billableCandidate = $rollup->billableCandidate || $data['billableCandidate'];
                if (!in_array($data['source'], $rollup->sources, true)) {
                    $rollup->sources[] = $data['source'];
                }
                $rollup->lastIngestedAt = $now;
                $rollup->updatedAt = $now;
                $touched[$dimensionKey] = $rollup;
            }
        } catch (\Throwable $error) {
            if ($error instanceof HttpException) throw $error;
            throw $error;
        }
        $maxStoredRecords = max(1, (int) ($limits['maxStoredRecords'] ?? 1000));
        $this->repo->applyUsageBatch($tenantId, $newRecords, array_values($touched), $maxStoredRecords);
        $ingestedCount = count($newRecords);
        $periodStart = $validated[0]['periodStart'] ?? (string) ($options['periodStart'] ?? '');
        $periodEnd = $validated[0]['periodEnd'] ?? (string) ($options['periodEnd'] ?? '');
        $metricList = [];
        foreach ($validated as $data) {
            if (!in_array($data['metric'], $metricList, true)) $metricList[] = $data['metric'];
            if ($data['periodStart'] !== '' && ($periodStart === '' || $data['periodStart'] < $periodStart)) $periodStart = $data['periodStart'];
            if ($data['periodEnd'] !== '' && ($periodEnd === '' || $data['periodEnd'] > $periodEnd)) $periodEnd = $data['periodEnd'];
        }
        $batchId = Ids::new('swub');
        if ($ingestedCount > 0) {
            $metricRef = count($metricList) === 1 ? $metricList[0] : 'multiple';
            $this->publish($ctx, 'usage.recorded', [
                'usageId' => $batchId, 'usageMetric' => $metricRef, 'metricCount' => count($metricList),
                'recordCount' => count($records), 'ingestedCount' => $ingestedCount,
                'duplicateCount' => $duplicateCount, 'rollupCount' => count($touched),
                'periodStart' => $periodStart, 'periodEnd' => $periodEnd,
            ], 'usage-recorded-' . $batchId);
            $this->publish($ctx, 'usage.rolled_up', [
                'rollupId' => $batchId, 'usageMetric' => $metricRef, 'metricCount' => count($metricList),
                'rollupCount' => count($touched), 'recordCount' => $ingestedCount,
                'periodStart' => $periodStart, 'periodEnd' => $periodEnd,
            ], 'usage-rolled-up-' . $batchId);
        }
        return [
            'accepted' => true,
            'recordCount' => count($records),
            'ingestedCount' => $ingestedCount,
            'duplicateCount' => $duplicateCount,
            'rollupCount' => count($touched),
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'batchId' => $batchId,
        ];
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

    /**
     * Internal hand-off for domain services that already enforced their own
     * platform/tenant permission before requesting a typed provider operation.
     *
     * @return array<string, mixed>
     */
    public function createInternalOperation(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        return $this->recordOperation($ctx, $input, false);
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

    /**
     * Assert that the configured provider supports the shared contract and a
     * required stage 2 feature flag. Later slices call this before issuing
     * feature-specific operations; mismatches fail with stable provider_* codes.
     */
    public function requireProviderFeature(AuthContextDTO $ctx, string $feature): void
    {
        $this->requireEnabled($ctx);
        $capabilities = $this->providerFor($ctx)->capabilities();
        SkywriterProviderContract::requireFeature($capabilities, $feature);
    }

    /** @return array<string, mixed> */
    public function settings(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $result = $this->appSettings->get($ctx, self::SETTINGS_ID);
        $result['providerModes'] = $this->config()['providerModes'] ?? [];
        $result['haModes'] = $this->config()['haModes'] ?? [];
        $result['deploymentModes'] = $this->config()['deploymentModes'] ?? [];
        $result['billingModes'] = $this->config()['billingModes'] ?? [];
        $billingMode = (string) ($result['settings']['billingMode'] ?? $this->config()['defaultBillingMode'] ?? 'disabled');
        $result['billing'] = [
            'mode' => $billingMode,
            'enabled' => $billingMode !== 'disabled' && ($result['settings']['billingAckFinanceReview'] ?? false) === true,
            'chargingDisabled' => true,
            'metrics' => $this->config()['metrics'] ?? [],
            'unitCatalog' => $this->config()['units'] ?? [],
        ];
        $result['provider'] = $this->providerHealthSummary($ctx);
        $result['controlPlane'] = $this->controlPlaneView($ctx);
        $result['deploymentMode'] = (string) ($result['settings']['deploymentMode'] ?? 'development');
        if ($this->identity !== null) {
            try { $result['productionReadiness'] = $this->identity->productionReadiness($ctx); } catch (\Throwable) {}
        }
        return $result;
    }

    /** @return array<string, mixed> */
    public function saveSettings(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $before = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $beforeMode = trim((string) ($before['deploymentMode'] ?? 'development'));
        $prospective = array_merge($before, $input);
        $nextMode = trim((string) ($prospective['deploymentMode'] ?? $beforeMode));
        if (!in_array($nextMode, $this->configIds('deploymentModes', ['development', 'production']), true)) {
            throw HttpException::validation(['deploymentMode' => 'Select development or production mode.']);
        }
        if ($nextMode === 'production') {
            $platformManage = SkywriterPolicies::platformPermission($ctx, 'app:skywriter:settings.manage')
                || ($ctx->isMasterAdmin() && $ctx->tokenAllows('app:skywriter:settings.manage'));
            if (!$platformManage) throw HttpException::forbidden('Production mode can only be enabled by a platform administrator.', 'production_mode_platform_admin_required');
            if ($this->identity !== null) {
                $readiness = $this->identity->productionReadiness($ctx, $input);
                if (($readiness['ready'] ?? false) !== true) {
                    throw HttpException::conflict('Skywriter production readiness gates are not met.', 'production_readiness_failed', ['mode' => 'production', 'failed' => $readiness['failed'] ?? [], 'checks' => $readiness['checks'] ?? []]);
                }
            }
        }
        $saved = $this->appSettings->save($ctx, self::SETTINGS_ID, $input);
        $afterMode = trim((string) ($saved['settings']['deploymentMode'] ?? $saved['deploymentMode'] ?? $nextMode));
        if ($beforeMode !== $afterMode) {
            $this->publish($ctx, 'deployment_mode.changed', ['previousMode' => $beforeMode, 'mode' => $afterMode], 'deployment-mode-changed-' . $ctx->tenant->id . '-' . $afterMode . '-' . Dates::now());
        }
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
    private function recordOperation(AuthContextDTO $ctx, array $input, bool $checkPermission, array $internal = []): array
    {
        $tenantId = $ctx->tenant->id;
        $this->assertControlPlaneAvailable($ctx);
        $errors = [];
        $retryExistingId = trim((string) ($internal['retryOperationId'] ?? ''));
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
        if ($type === 'host.resolve_ila') {
            if ($host === null) {
                $errors['resourceId'] = 'Choose an existing Skywriter host.';
            } elseif ($checkPermission && !$this->authorization->can($ctx, 'skywriter_kvm_host', 'resolve_ila', SkywriterPolicies::fleetObject($host->toArray()))) {
                throw HttpException::forbidden('You do not have permission to resolve Skywriter ILA metadata.');
            }
            $ilaInput = is_array($input['input'] ?? null) ? $input['input'] : [];
            $ilaId = is_scalar($ilaInput['ilaRefId'] ?? null) ? trim((string) $ilaInput['ilaRefId']) : '';
            if ($ilaId === '' || !is_array($host?->ilaRef) || trim((string) ($host->ilaRef['id'] ?? '')) !== $ilaId) {
                $errors['ilaRefId'] = 'The operation must target the current ILA pointer of the host.';
            }
            if (array_key_exists('simulate', $ilaInput)) {
                $simulateMode = is_scalar($ilaInput['simulate']) ? strtolower(trim((string) $ilaInput['simulate'])) : null;
                if ($simulateMode === null || !in_array($simulateMode, ['', 'ila_unavailable', 'ila_malformed', 'fail', 'timeout'], true)) {
                    $errors['simulate'] = 'Select a supported ILA resolution simulation mode.';
                }
            }
        }
        if ($siteId !== '' && !isset($errors['siteId']) && $this->repo->findSite($siteId) === null) {
            $errors['siteId'] = 'Choose an existing Skywriter site.';
        }
        $approvalId = trim((string) ($input['approvalId'] ?? ''));
        if (mb_strlen($approvalId) > 80) {
            $errors['approvalId'] = 'Approval ID must be 80 characters or fewer.';
        }
        if ($approvalId !== '' && $this->approvals !== null && ($internal['approvalVerified'] ?? false) !== true) {
            $approvalDetail = $this->approvals->show($ctx, $approvalId);
            $approvalRow = is_array($approvalDetail['approval'] ?? null) ? $approvalDetail['approval'] : [];
            if (($approvalRow['status'] ?? '') !== 'approved') {
                throw HttpException::conflict('The Skywriter operation approval has not been approved.', 'approval_not_approved', ['approvalId' => $approvalId, 'status' => (string) ($approvalRow['status'] ?? '')]);
            }
        }
        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if (mb_strlen($idempotencyKey) > 200) {
            $errors['idempotencyKey'] = 'Idempotency key must be 200 characters or fewer.';
        }
        $rawInput = is_array($input['input'] ?? null) ? $input['input'] : [];
        $safeInput = DomainEventSanitizer::sanitizePayload($rawInput);
        if (isset($rawInput['secretRefId']) && is_scalar($rawInput['secretRefId'])) {
            $secretRefMetadata = trim((string) $rawInput['secretRefId']);
            if ($secretRefMetadata !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,120}$/', $secretRefMetadata) === 1) {
                $safeInput['secretRefId'] = $secretRefMetadata;
            }
        }
        if (strlen((string) json_encode($safeInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) {
            $errors['input'] = 'Operation input is too large.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $existingRetry = null;
        if ($retryExistingId !== '') {
            $existingRetry = $this->repo->findOperation($tenantId, $retryExistingId);
            if ($existingRetry === null) {
                throw HttpException::notFound('Skywriter operation not found.');
            }
        } elseif ($idempotencyKey !== '') {
            $existing = $this->repo->findOperationByIdempotencyKey($tenantId, $idempotencyKey);
            if ($existing !== null) {
                $view = $this->operationView($ctx, $existing);
                $view['idempotentReplay'] = true;
                return $view;
            }
        }
        $site = $siteId !== '' ? $this->repo->findSite($siteId) : null;
        $this->assertResourceNotFenced($siteId, $resourceType === 'host' ? $resourceId : '', $resourceType, $resourceId);
        $leaderContext = $this->leaderContext($ctx);
        $desiredGeneration = max(1, (int) ($input['desiredGeneration'] ?? ($host?->desiredGeneration ?? ($site?->desiredGeneration ?? 1))));
        $now = Dates::now();
        $operationId = Ids::new('swop');
        if ($idempotencyKey === '') {
            $idempotencyKey = 'auto-' . $operationId;
        }
        $attempts = max(1, (int) ($internal['attempts'] ?? 1));
        $requestedBy = $ctx->actorId() ?? trim((string) ($internal['requestedBy'] ?? ''));
        $requestedByName = $ctx->user !== null ? $ctx->actorName() : (trim((string) ($internal['requestedByName'] ?? '')) ?: $ctx->actorName());
        if ($existingRetry !== null) {
            $operation = $existingRetry;
            $operation->type = $type;
            $operation->siteId = $siteId;
            $operation->resourceType = $resourceType;
            $operation->resourceId = $resourceId;
            $operation->desiredGeneration = $desiredGeneration;
            $operation->idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : ($operation->idempotencyKey !== '' ? $operation->idempotencyKey : 'auto-' . $operation->id);
            $operation->status = $approvalId !== '' ? 'approved' : 'queued';
            $operation->providerStatus = $approvalId !== '' ? 'approved' : 'queued';
            $operation->error = '';
            $operation->completedAt = null;
            $operation->attempts = $attempts;
            $operation->approvalId = $approvalId;
            $operation->leaseId = trim((string) ($internal['leaseId'] ?? ''));
            $operation->epoch = max(0, (int) ($internal['epoch'] ?? 0));
            $operation->input = $safeInput;
            $operation->leaderEpoch = $leaderContext['leaderEpoch'];
            $operation->fencingToken = $leaderContext['fencingToken'];
            $operation->updatedAt = $now;
            $this->repo->saveOperation($operation);
            $this->publish($ctx, 'operation.retried', $this->operationEventPayload($operation) + ['previousOperationId' => $operation->id], 'operation-retried-' . $operation->id . '-a' . $attempts);
        } else {
            $operation = new SkywriterOperationDTO(
                id: $operationId,
                tenantId: $tenantId,
                type: $type,
                siteId: $siteId,
                resourceType: $resourceType,
                resourceId: $resourceId,
                status: $approvalId !== '' ? 'approved' : 'queued',
                desiredGeneration: $desiredGeneration,
                observedGeneration: 0,
                providerStatus: $approvalId !== '' ? 'approved' : 'queued',
                idempotencyKey: $idempotencyKey,
                requestedBy: $requestedBy,
                requestedByName: $requestedByName,
                input: $safeInput,
                createdAt: $now,
                updatedAt: $now,
                approvalId: $approvalId,
                leaseId: trim((string) ($internal['leaseId'] ?? '')),
                epoch: max(0, (int) ($internal['epoch'] ?? 0)),
                attempts: $attempts,
                leaderEpoch: $leaderContext['leaderEpoch'],
                fencingToken: $leaderContext['fencingToken'],
            );
            $this->repo->saveOperation($operation);
            $this->publish($ctx, 'operation.created', $this->operationEventPayload($operation), 'operation-created-' . $operation->id);
            if ($operation->type === 'host.resolve_ila') {
                $this->publish($ctx, 'host.ila_resolution_requested', [
                    'hostId' => $operation->resourceId,
                    'hostName' => $this->repo->findHost($operation->resourceId)?->name ?? '',
                    'siteId' => $operation->siteId,
                    'ilaRefId' => (string) ($safeInput['ilaRefId'] ?? ''),
                    'operationId' => $operation->id,
                ], 'host-ila-resolution-requested-' . $operation->id);
            }
            if ($approvalId !== '') {
                $this->publish($ctx, 'operation.approved', $this->operationEventPayload($operation), 'operation-approved-' . $operation->id);
            }
        }
        $operation->status = 'running';
        $operation->providerStatus = 'running';
        $operation->attempts = $attempts;
        $operation->startedAt = $now;
        $operation->updatedAt = Dates::now();
        $this->repo->saveOperation($operation);
        if ($approvalId !== '' || ($internal['planId'] ?? '') !== '') {
            $this->publish($ctx, 'operation.running', $this->operationEventPayload($operation), 'operation-running-' . $operation->id . '-a' . $attempts);
        }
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
                'approvalRef' => $approvalId !== '' ? $approvalId : trim((string) ($input['approvalRef'] ?? '')),
                'approvalId' => $approvalId,
                'leaseId' => $operation->leaseId,
                'epoch' => $operation->epoch,
                'leaseToken' => trim((string) ($internal['leaseToken'] ?? '')),
                'planId' => trim((string) ($internal['planId'] ?? '')),
                'stepId' => trim((string) ($internal['stepId'] ?? '')),
                'stepKey' => trim((string) ($internal['stepKey'] ?? '')),
                'leaderEpoch' => $leaderContext['leaderEpoch'],
                'fencingToken' => $leaderContext['fencingToken'],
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
        $operation->completedAt = in_array($operation->status, ['succeeded', 'failed', 'cancelled'], true) ? $completedAt : null;
        $operation->updatedAt = $completedAt;
        $this->repo->saveOperation($operation);

        if ($operation->type === 'host.resolve_ila') {
            if ($operation->status === 'succeeded') {
                try {
                    $this->applyIlaResolutionOutcome($ctx, $operation, 'succeeded', $result);
                } catch (\Throwable $e) {
                    $operation->status = 'failed';
                    $operation->providerStatus = 'ila_invalid_response';
                    $operation->error = mb_substr($e->getMessage(), 0, 500);
                    $operation->completedAt = Dates::now();
                    $operation->updatedAt = Dates::now();
                    $this->repo->saveOperation($operation);
                    $this->applyIlaResolutionOutcome($ctx, $operation, 'failed', []);
                }
            } else {
                $this->applyIlaResolutionOutcome($ctx, $operation, $operation->status, []);
            }
        }

        $observedPayload = null;
        if ($operation->status === 'succeeded' && $operation->type !== 'host.resolve_ila') {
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
        } elseif (($internal['planId'] ?? '') !== '') {
            if ($operation->status === 'running') {
                $this->publish($ctx, 'operation.running', $this->operationEventPayload($operation), 'operation-running-' . $operation->id . '-a' . $operation->attempts . '-s');
            } elseif ($operation->status === 'cancelled') {
                $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-cancelled-' . $operation->id);
            }
        }
        $this->applyMobilityProjection($ctx, $operation, $operation->status, ['observed' => $observedPayload, 'result' => $result]);
        return $this->operationView($ctx, $operation);
    }

    /**
     * Internal hand-off used by SkywriterPlanService for one plan step. The
     * plan service owns plan permission checks, approval/lease state and
     * step-level retry semantics; this helper reuses the canonical operation
     * validation, provider call, observation and audit/hand-off path.
     *
     * @return array<string, mixed>
     */
    public function createPlanStepOperation(
        AuthContextDTO $ctx,
        SkywriterPlanDTO $plan,
        SkywriterPlanStepDTO $step,
        string $leaseId,
        int $epoch,
        string $leaseToken = '',
        bool $retryExisting = false,
    ): array {
        $operationType = $step->operationType !== ''
            ? $step->operationType
            : ($this->planStepKindMeta($step->type)['operationType'] ?? 'operation.sync');
        $resourceType = $step->resourceType !== '' ? $step->resourceType : $plan->resourceType;
        $resourceId = $step->resourceId !== '' ? $step->resourceId : $plan->resourceId;
        $siteId = $step->siteId !== '' ? $step->siteId : $plan->siteId;
        $stepInput = DomainEventSanitizer::sanitizePayload($step->input);
        $stepInput['planId'] = $plan->id;
        $stepInput['stepKey'] = $step->key;
        $idempotencyKey = 'plan-' . $plan->id . '-' . $step->key;
        return $this->recordOperation($ctx, [
            'type' => $operationType,
            'siteId' => $siteId,
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'desiredGeneration' => max(1, $plan->desiredGeneration),
            'idempotencyKey' => $idempotencyKey,
            'input' => $stepInput,
            'approvalId' => $plan->approvalId,
        ], false, [
            'retryOperationId' => $retryExisting ? $step->operationId : '',
            'leaseId' => $leaseId,
            'epoch' => $epoch,
            'leaseToken' => $leaseToken,
            'attempts' => max(1, $step->attempts),
            'approvalVerified' => true,
            'requestedBy' => $plan->requestedBy,
            'requestedByName' => $plan->requestedByName,
            'planId' => $plan->id,
            'stepId' => $step->id,
            'stepKey' => $step->key,
        ]);
    }

    /** @return array{operationType?:string, resourceType?:string} */
    private function planStepKindMeta(string $kind): array
    {
        foreach (($this->config()['planStepKinds'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $kind) {
                return [
                    'operationType' => is_string($row['operationType'] ?? null) ? $row['operationType'] : '',
                    'resourceType' => is_string($row['resourceType'] ?? null) ? $row['resourceType'] : '',
                ];
            }
        }
        return [];
    }

    /** @return array<string, mixed> */
    public function cancelPlanStepOperation(AuthContextDTO $ctx, string $operationId): array
    {
        $operation = $this->repo->findOperation($ctx->tenant->id, trim($operationId));
        if ($operation === null) {
            throw HttpException::notFound('Skywriter operation not found.');
        }
        if (in_array($operation->status, ['succeeded', 'failed', 'cancelled'], true)) {
            return $this->operationView($ctx, $operation);
        }
        $provider = $this->providerFor($ctx);
        $result = $this->safeProviderCall(
            fn (): array => $provider->cancelOperation($operation->providerOperationId !== '' ? $operation->providerOperationId : $operation->id),
            ['status' => 'cancelled', 'cancelled' => true]
        );
        $now = Dates::now();
        $status = (string) ($result['status'] ?? 'cancelled');
        $operation->status = $status === 'succeeded' ? 'succeeded' : 'cancelled';
        $operation->providerStatus = $operation->status;
        $operation->completedAt = $now;
        $operation->updatedAt = $now;
        $this->repo->saveOperation($operation);
        if ($operation->status === 'cancelled') {
            $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-cancelled-' . $operation->id);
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
            ] + $this->leaderContext($ctx));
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
        if (!in_array($kind, ['observed', 'operations', 'plans', 'usage', 'heartbeat'], true)) {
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
        $rawLeaseToken = isset($payload['leaseToken']) && is_scalar($payload['leaseToken']) ? trim((string) $payload['leaseToken']) : '';
        $rawFencingToken = isset($payload['fencingToken']) && is_scalar($payload['fencingToken']) ? trim((string) $payload['fencingToken']) : '';
        $safePayload = $this->sanitizeCallbackData($payload);
        // Lease proof is secret-bearing and never persisted in receipts/results, but the operation callback validator must see it.
        if ($rawLeaseToken !== '') $safePayload['leaseToken'] = $rawLeaseToken;
        // Fencing token is safe non-secret contract metadata; preserve it for leader-epoch validation.
        if ($rawFencingToken !== '') $safePayload['fencingToken'] = $rawFencingToken;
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
        $this->assertControlPlaneCallback($ctx, $safePayload, $idempotencyKey);
        $result = match ($kind) {
            'observed' => $this->applyProviderObservedCallback($ctx, $safePayload),
            'operations' => $this->applyProviderOperationCallback($ctx, $safePayload),
            'plans' => $this->applyProviderPlanCallback($ctx, $safePayload),
            'usage' => $this->applyProviderUsageCallback($ctx, $safePayload, $callbackConfig),
            'heartbeat' => $this->applyProviderHeartbeatCallback($ctx, $safePayload),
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
        if ($kind === 'plans') {
            return $result;
        }
        if ($kind === 'usage') {
            $this->publish($ctx, 'provider.usage_received', [
                'receiptId' => $receiptId,
                'scope' => $scope,
                'recordCount' => (int) ($result['recordCount'] ?? 0),
                'ingestedCount' => (int) ($result['ingestedCount'] ?? 0),
                'duplicateCount' => (int) ($result['duplicateCount'] ?? 0),
                'rollupCount' => (int) ($result['rollupCount'] ?? 0),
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
    private function triggerHealingSignal(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $siteId = ''): void
    {
        if ($this->healing === null || $this->readOnly) return;
        try {
            $this->healing->handleSignal($ctx, $resourceType, $resourceId, $siteId);
        } catch (\Throwable) {
            // Healing projections must never make observation ingestion fail.
        }
    }

    private function triggerObservabilitySignal(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $siteId = ''): void
    {
        if ($this->observability === null || $this->readOnly) return;
        try {
            $this->observability->evaluateFromCallback($ctx, $resourceType, $resourceId, $siteId);
        } catch (\Throwable) {
            // Alert projections must never make observation ingestion fail.
        }
    }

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
        if ($resourceType === 'storage_cluster' && $this->repo->findStorageCluster($resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter storage cluster.']);
        }
        if ($resourceType === 'storage_pool' && $this->repo->findStoragePool($resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter storage pool.']);
        }
        if ($resourceType === 'network' && $this->repo->findNetwork($resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter network.']);
        }
        if ($resourceType === 'subnet' && $this->repo->findSubnet($resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter subnet.']);
        }
        if ($resourceType === 'volume' && $this->repo->findVolume($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter volume.']);
        }
        if ($resourceType === 'snapshot' && $this->repo->findSnapshot($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter snapshot.']);
        }
        if ($resourceType === 'quota' && $this->repo->findQuota($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter quota.']);
        }
        if ($resourceType === 'ip_allocation' && $this->repo->findIpAllocation($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter IP allocation.']);
        }
        if ($resourceType === 'network_acl' && $this->repo->findNetworkAcl($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter network ACL.']);
        }
        if ($resourceType === 'virtual_machine' && $this->repo->findVm($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter virtual machine.']);
        }
        if ($resourceType === 'template' && $this->repo->findTemplate($ctx->tenant->id, $resourceId) === null) {
            throw HttpException::validation(['resourceId' => 'Choose an existing Skywriter template.']);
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
        if ($resourceType === 'host') {
            $observedHost = $this->repo->findHost($resourceId);
            if ($observedHost !== null) $this->assertHostEpochPayload($observedHost, $payload);
        }
        $this->assertResourceNotFenced($siteId, $resourceType === 'host' ? $resourceId : '', $resourceType, $resourceId);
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
        $this->triggerHealingSignal($ctx, $resourceType, $resourceId, $siteId);
        $this->triggerObservabilitySignal($ctx, $resourceType, $resourceId, $siteId);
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
        $this->assertOperationLeaderFence($ctx, $operation);
        if ($operation->resourceType === 'host') {
            $callbackHost = $this->repo->findHost($operation->resourceId);
            if ($callbackHost !== null) $this->assertHostEpochPayload($callbackHost, $payload);
        } elseif (in_array($operation->type, ['virtual_machine.migrate', 'virtual_machine.evict'], true)) {
            $sourceHostId = trim((string) ($operation->input['sourceHostId'] ?? ''));
            $sourceHost = $sourceHostId !== '' ? $this->repo->findHost($sourceHostId) : null;
            if ($sourceHost !== null) $this->assertHostEpochPayload($sourceHost, $payload);
        }
        $this->assertResourceNotFenced($operation->siteId, $operation->resourceType === 'host' ? $operation->resourceId : '', $operation->resourceType, $operation->resourceId);
        if ($this->identity !== null) $this->identity->assertOperationNotRevoked($operation);
        $status = $this->optionalString($payload, 'status', $this->optionalString($payload, 'providerStatus', ''));
        if (!in_array($status, SkywriterOperationDTO::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Select a valid Skywriter operation status.']);
        }
        $transitions = [
            'requested' => ['requested', 'approved', 'cancelled', 'failed'],
            'approved' => ['approved', 'leased', 'running', 'succeeded', 'failed', 'cancelled'],
            'leased' => ['leased', 'running', 'succeeded', 'failed', 'cancelled'],
            'queued' => ['queued', 'approved', 'leased', 'running', 'succeeded', 'failed', 'cancelled'],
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
            if ($observedGeneration < $operation->observedGeneration) {
                throw HttpException::conflict('The provider callback observed generation is older than the recorded operation state.', 'stale_generation', [
                    'latestObservedGeneration' => $operation->observedGeneration,
                    'receivedObservedGeneration' => $observedGeneration,
                ]);
            }
        }
        if (array_key_exists('desiredGeneration', $payload)) {
            $callbackDesired = max(0, (int) $payload['desiredGeneration']);
            if ($callbackDesired > 0 && $callbackDesired < $operation->desiredGeneration) {
                throw HttpException::conflict('The provider callback desired generation is older than the recorded operation state.', 'stale_generation', [
                    'latestDesiredGeneration' => $operation->desiredGeneration,
                    'receivedDesiredGeneration' => $callbackDesired,
                ]);
            }
        }
        $this->validateLeaseForCallback($ctx, $operation, $payload);
        $resultData = is_array($payload['result'] ?? null) ? $this->sanitizeCallbackData($payload['result']) : [];
        if (strlen((string) json_encode($resultData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) {
            throw HttpException::validation(['result' => 'Operation result is too large.']);
        }
        $error = $this->optionalString($payload, 'error', '');
        if (strlen($error) > 500) {
            throw HttpException::validation(['error' => 'Operation error must be 500 characters or fewer.']);
        }
        if ($this->identity !== null) {
            $callbackPayload = $payload;
            $callbackPayload['result'] = $resultData;
            $this->identity->applyProviderOperationCallback($ctx, $operation, $callbackPayload, $status);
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
        if ($status === 'running') {
            $operation->attempts = max(1, $operation->attempts);
        }
        $this->plans?->validateOperationCallback($ctx, $operation, $status, $payload);
        if ($operation->type === 'host.resolve_ila') {
            $this->applyIlaResolutionOutcome($ctx, $operation, $status, ['ilaRef' => $resultData['ilaRef'] ?? ($payload['ilaRef'] ?? null)]);
        }
        $this->repo->saveOperation($operation);
        if ($status === 'approved') {
            $this->publish($ctx, 'operation.approved', $this->operationEventPayload($operation), 'operation-approved-' . $operation->id);
        } elseif ($status === 'leased') {
            $this->publish($ctx, 'operation.leased', $this->operationEventPayload($operation), 'operation-leased-' . $operation->id);
        } elseif ($status === 'running') {
            $this->publish($ctx, 'operation.running', $this->operationEventPayload($operation), 'operation-running-' . $operation->id . '-a' . $operation->attempts);
        } elseif ($status === 'failed') {
            $this->publish($ctx, 'operation.failed', $this->operationEventPayload($operation), 'operation-failed-' . $operation->id);
        } elseif ($status === 'succeeded') {
            $this->publish($ctx, 'operation.succeeded', $this->operationEventPayload($operation), 'operation-succeeded-' . $operation->id);
        } elseif ($status === 'cancelled') {
            $this->publish($ctx, 'operation.cancelled', $this->operationEventPayload($operation), 'operation-cancelled-' . $operation->id);
        }
        if (in_array($status, ['succeeded', 'failed', 'cancelled'], true) && $operation->leaseId !== '') {
            $lease = $this->repo->findLease($ctx->tenant->id, $operation->leaseId);
            if ($lease !== null && $lease->status === 'active' && $lease->operationId === $operation->id) {
                $lease->status = 'released'; $lease->releasedAt = $now; $lease->updatedAt = $now;
                $this->repo->saveLease($lease);
                $this->publish($ctx, 'lease.released', $this->leaseEventPayload($lease) + ['reason' => 'operation_' . $status], 'lease-released-' . $lease->id);
            }
        }
        $this->applyMobilityProjection($ctx, $operation, $status, $payload);
        if (in_array($status, ['failed', 'cancelled'], true)) {
            $this->triggerHealingSignal($ctx, $operation->resourceType, $operation->resourceId, $operation->siteId);
            $this->triggerObservabilitySignal($ctx, $operation->resourceType, $operation->resourceId, $operation->siteId);
        }
        $planSummary = $this->plans?->applyOperationCallback($ctx, $operation, $status, $payload);
        $response = [
            'accepted' => true,
            'operationId' => $operation->id,
            'status' => $operation->status,
            'observedGeneration' => $operation->observedGeneration,
        ];
        if (is_array($planSummary) && $planSummary !== []) {
            $response['plan'] = $planSummary;
        }
        return $response;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProviderPlanCallback(AuthContextDTO $ctx, array $payload): array
    {
        if ($this->plans === null) {
            throw HttpException::conflict('Skywriter plan orchestration is not available.', 'plan_service_unavailable');
        }
        return $this->plans->ingestProviderPlanCallback($ctx, $payload);
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $callbackConfig @return array<string, mixed> */
    private function applyProviderUsageCallback(AuthContextDTO $ctx, array $payload, array $callbackConfig): array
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
        return $this->ingestUsageRecords($ctx, $safeRecords, [
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'source' => 'provider',
        ]);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyProviderHeartbeatCallback(AuthContextDTO $ctx, array $payload): array
    {
        $siteId = $this->optionalString($payload, 'siteId', '');
        if (strlen($siteId) > 160) {
            throw HttpException::validation(['siteId' => 'Site identifier must be 160 characters or fewer.']);
        }
        $cellId = $this->optionalString($payload, 'cellId', '');
        if (strlen($cellId) > 120) {
            throw HttpException::validation(['cellId' => 'Site-cell identifier must be 120 characters or fewer.']);
        }
        if ($siteId !== '' && ($site = $this->repo->findSite($siteId)) !== null && $site->fenced) {
            throw HttpException::conflict('The Skywriter site is fenced; heartbeats are rejected.', 'site_fenced', ['siteId' => $siteId, 'fencingEpoch' => $site->fencingEpoch]);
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
        $safeExtra = [];
        foreach (['cellId', 'lastLocalReconcileAt', 'bufferedEvents', 'lastRelayStatus', 'relayLagSeconds', 'lastError'] as $key) {
            if (array_key_exists($key, $payload)) {
                $safeExtra[$key] = $payload[$key];
            }
        }
        $cellSummary = null;
        if ($this->siteCells !== null) {
            $heartbeatPayload = [
                'siteId' => $siteId,
                'cellId' => $cellId !== '' ? $cellId : $this->optionalString($payload, 'cellId', ''),
                'status' => $status,
                'observedAt' => $observedAt,
                'details' => $details,
            ] + $safeExtra;
            $cellSummary = $this->siteCells->applyProviderHeartbeat($ctx, $heartbeatPayload);
        }
        $result = [
            'accepted' => true,
            'siteId' => $siteId,
            'status' => $status,
            'observedAt' => $observedAt,
            'serverTime' => Dates::now(),
        ];
        if (is_array($cellSummary)) {
            $result['siteCell'] = $cellSummary;
        }
        $this->triggerHealingSignal($ctx, 'site_cell', $cellId !== '' ? $cellId : $siteId, $siteId);
        $this->triggerObservabilitySignal($ctx, 'site_cell', $cellId !== '' ? $cellId : $siteId, $siteId);
        return $result;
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
                $observedDrain = strtolower(trim((string) ($observation->observed['drainState'] ?? '')));
                if (in_array($observedDrain, ['none', 'draining', 'drained', 'evacuating', 'evacuated', 'failed'], true)) {
                    $host->drainState = $observedDrain;
                }
                $host->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveHost($host);
                if ($host->ciId !== null && $host->ciId !== '') {
                    $this->syncCmdbHost($ctx, $host, 'observation', ['siteId' => $host->siteId, 'clusterId' => (string) ($host->clusterId ?? ''), 'hostId' => $host->id, 'status' => $observation->state !== '' ? $observation->state : $host->observedState]);
                }
            }
        } elseif ($observation->resourceType === 'storage_cluster') {
            $row = $this->repo->findStorageCluster($observation->resourceId);
            if ($row !== null) {
                $this->applyFleetObservation($row, $observation);
                $this->repo->saveStorageCluster($row);
            }
        } elseif ($observation->resourceType === 'storage_pool') {
            $row = $this->repo->findStoragePool($observation->resourceId);
            if ($row !== null) {
                $this->applyFleetObservation($row, $observation);
                $this->repo->saveStoragePool($row);
            }
        } elseif ($observation->resourceType === 'network') {
            $row = $this->repo->findNetwork($observation->resourceId);
            if ($row !== null) {
                $this->applyFleetObservation($row, $observation);
                $this->repo->saveNetwork($row);
            }
        } elseif ($observation->resourceType === 'subnet') {
            $row = $this->repo->findSubnet($observation->resourceId);
            if ($row !== null) {
                $this->applyFleetObservation($row, $observation);
                $this->repo->saveSubnet($row);
            }
        } elseif ($observation->resourceType === 'volume') {
            $row = $this->repo->findVolume($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $stateStatus = match ($observation->state) {
                    'ready', 'active', 'available' => 'available',
                    'attached' => 'attached',
                    'maintenance' => 'maintenance',
                    'failed', 'error' => 'error',
                    'deleted', 'retired' => 'deleted',
                    'deleting' => 'deleting',
                    'pending', 'provisioning', 'cloning' => 'pending',
                    default => null,
                };
                if ($stateStatus !== null) $row->status = $stateStatus;
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveVolume($row);
            }
        } elseif ($observation->resourceType === 'snapshot') {
            $row = $this->repo->findSnapshot($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $stateStatus = match ($observation->state) {
                    'ready', 'active', 'available' => 'available',
                    'failed', 'error' => 'error',
                    'deleted', 'retired' => 'deleted',
                    'deleting' => 'deleting',
                    'pending', 'provisioning' => 'pending',
                    default => null,
                };
                if ($stateStatus !== null) $row->status = $stateStatus;
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveSnapshot($row);
            }
        } elseif ($observation->resourceType === 'quota') {
            $row = $this->repo->findQuota($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveQuota($row);
            }
        } elseif ($observation->resourceType === 'ip_allocation') {
            $row = $this->repo->findIpAllocation($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $stateStatus = match ($observation->state) {
                    'allocated' => 'allocated',
                    'reserved' => 'reserved',
                    'released', 'deleted', 'retired' => 'released',
                    default => null,
                };
                if ($stateStatus !== null && $row->status !== 'released') $row->status = $stateStatus;
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveIpAllocation($row);
            }
        } elseif ($observation->resourceType === 'network_acl') {
            $row = $this->repo->findNetworkAcl($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveNetworkAcl($row);
            }
        } elseif ($observation->resourceType === 'virtual_machine') {
            $row = $this->repo->findVm($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $observedState = $observation->state === 'failed' ? 'error' : $observation->state;
                if (in_array($observedState, SkywriterVirtualMachineDTO::OBSERVED_STATES, true)) $row->observedState = $observedState;
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->observed = $observation->observed;
                if (isset($observation->observed['observedHostId']) && is_scalar($observation->observed['observedHostId'])) {
                    $row->observedHostId = trim((string) $observation->observed['observedHostId']);
                }
                if (is_array($observation->observed['migration'] ?? null)) {
                    $migration = $observation->observed['migration'];
                    $migrationState = strtolower(trim((string) ($migration['state'] ?? '')));
                    if ($migrationState === 'migrating') $row->migrationState = 'migrating';
                    elseif ($migrationState === 'migrated') { $row->migrationState = 'migrated'; $row->migrationProgress = 100; }
                    elseif ($migrationState === 'failed') $row->migrationState = 'failed';
                    if (isset($migration['mode']) && is_scalar($migration['mode'])) $row->migrationMode = trim((string) $migration['mode']);
                    if (isset($migration['sourceHostId']) && is_scalar($migration['sourceHostId'])) $row->migrationSourceHostId = trim((string) $migration['sourceHostId']) ?: $row->migrationSourceHostId;
                    if (isset($migration['targetHostId']) && is_scalar($migration['targetHostId'])) $row->migrationTargetHostId = trim((string) $migration['targetHostId']) ?: $row->migrationTargetHostId;
                    if (isset($migration['progress'])) $row->migrationProgress = max(0, min(100, (int) $migration['progress']));
                }
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveVm($row);
                $this->syncCmdbVm($ctx, $row, 'observation', false, ['siteId' => $row->siteId, 'clusterId' => (string) ($row->clusterId ?? ''), 'hostId' => $row->observedHostId !== '' ? $row->observedHostId : (string) ($row->hostId ?? ''), 'status' => $row->state]);
            }
        } elseif ($observation->resourceType === 'template') {
            $row = $this->repo->findTemplate($observation->tenantId, $observation->resourceId);
            if ($row !== null) {
                $row->providerStatus = $observation->providerStatus;
                $row->observedGeneration = $observation->observedGeneration;
                $row->lastObservedAt = $observation->observedAt;
                $row->lastError = $observation->lastError;
                $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
                $this->repo->saveTemplate($row);
            }
        }
    }

    private function applyFleetObservation(object $row, SkywriterObservationDTO $observation): void
    {
        $row->providerStatus = $observation->providerStatus;
        $row->observedGeneration = $observation->observedGeneration;
        $row->lastObservedAt = $observation->observedAt;
        $row->lastError = $observation->lastError;
        $row->updatedAt = $observation->updatedAt !== '' ? $observation->updatedAt : Dates::now();
    }

    private function assertOperationLeaderFence(AuthContextDTO $ctx, SkywriterOperationDTO $operation): void
    {
        $controlPlane = $this->controlPlaneSnapshot($ctx);
        if ($operation->leaderEpoch > 0 && $operation->leaderEpoch !== $controlPlane->leaderEpoch) {
            $this->publish($ctx, 'control_plane.stale_callback_rejected', [
                'reason' => 'stale_leader_epoch',
                'operationId' => $operation->id,
                'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                'receivedLeaderEpoch' => $operation->leaderEpoch,
                'leaderEpoch' => $controlPlane->leaderEpoch,
            ], 'stale-operation-leader-' . $operation->id . '-' . $controlPlane->leaderEpoch);
            throw HttpException::conflict('The Skywriter operation belongs to an older control-plane leader epoch and must be retried.', 'stale_leader_epoch', [
                'operationId' => $operation->id,
                'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                'receivedLeaderEpoch' => $operation->leaderEpoch,
            ]);
        }
        if ($operation->fencingToken !== '' && !hash_equals($controlPlane->fencingToken, $operation->fencingToken)) {
            $this->publish($ctx, 'control_plane.stale_callback_rejected', [
                'reason' => 'stale_fencing_token',
                'operationId' => $operation->id,
                'leaderEpoch' => $controlPlane->leaderEpoch,
            ], 'stale-operation-fence-' . $operation->id . '-' . $controlPlane->leaderEpoch);
            throw HttpException::conflict('The Skywriter operation fencing token is stale.', 'stale_fencing_token', [
                'operationId' => $operation->id,
                'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
            ]);
        }
    }

    private function assertLeaseLeaderFence(AuthContextDTO $ctx, SkywriterLeaseDTO $lease): void
    {
        $controlPlane = $this->controlPlaneSnapshot($ctx);
        $epochStale = $lease->leaderEpoch > 0 && $lease->leaderEpoch !== $controlPlane->leaderEpoch;
        $tokenStale = $lease->fencingToken !== '' && !hash_equals($controlPlane->fencingToken, $lease->fencingToken);
        if (!$epochStale && !$tokenStale) {
            return;
        }
        if ($lease->status === 'active') {
            $lease->status = 'expired';
            $lease->releasedAt = Dates::now();
            $lease->updatedAt = Dates::now();
            $this->repo->saveLease($lease);
            $this->publish($ctx, 'lease.expired', $this->leaseEventPayload($lease) + ['reason' => 'leader_changed'], 'lease-expired-leader-' . $lease->id . '-' . $controlPlane->leaderEpoch);
        }
        $reason = $epochStale ? 'stale_leader_epoch' : 'stale_fencing_token';
        $this->publish($ctx, 'control_plane.stale_callback_rejected', [
            'reason' => $reason,
            'leaseId' => $lease->id,
            'leaderEpoch' => $controlPlane->leaderEpoch,
            'receivedLeaderEpoch' => $lease->leaderEpoch,
        ], 'stale-lease-leader-' . $lease->id . '-' . $controlPlane->leaderEpoch);
        throw HttpException::conflict('The Skywriter lease belongs to an older control-plane leader epoch.', $reason, [
            'leaseId' => $lease->id,
            'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
            'receivedLeaderEpoch' => $lease->leaderEpoch,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function assertControlPlaneCallback(AuthContextDTO $ctx, array $payload, string $idempotencyKey): void
    {
        $controlPlane = $this->controlPlaneSnapshot($ctx);
        $reason = SkywriterControlPlaneService::writeBlockReason($controlPlane);
        if ($reason !== '') {
            $this->publish($ctx, 'control_plane.callback_rejected', [
                'reason' => $reason,
                'leaderEpoch' => $controlPlane->leaderEpoch,
                'readiness' => $controlPlane->readiness,
            ], 'control-plane-callback-blocked-' . $idempotencyKey);
            throw HttpException::conflict(
                $reason === 'fenced' ? 'The Skywriter control plane is fenced; callbacks are rejected.' : 'The Skywriter control plane is not ready for callbacks.',
                $reason === 'fenced' ? 'control_plane_fenced' : 'control_plane_not_ready',
                ['readiness' => $controlPlane->readiness, 'leaderEpoch' => $controlPlane->leaderEpoch]
            );
        }
        if (array_key_exists('leaderEpoch', $payload) && $payload['leaderEpoch'] !== null && $payload['leaderEpoch'] !== '') {
            $received = SkywriterProviderContract::normaliseLeaderEpoch($payload['leaderEpoch']);
            if ($received !== $controlPlane->leaderEpoch) {
                $this->publish($ctx, 'control_plane.stale_callback_rejected', [
                    'reason' => 'stale_leader_epoch',
                    'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                    'receivedLeaderEpoch' => $received,
                    'leaderEpoch' => $controlPlane->leaderEpoch,
                ], 'control-plane-stale-epoch-' . $idempotencyKey);
                throw HttpException::conflict('The provider callback leader epoch is stale.', 'stale_leader_epoch', [
                    'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                    'receivedLeaderEpoch' => $received,
                ]);
            }
        }
        if (array_key_exists('fencingToken', $payload) && $payload['fencingToken'] !== null && trim((string) $payload['fencingToken']) !== '') {
            $receivedToken = SkywriterProviderContract::normaliseFencingToken($payload['fencingToken']);
            if (!hash_equals($controlPlane->fencingToken, $receivedToken)) {
                $this->publish($ctx, 'control_plane.stale_callback_rejected', [
                    'reason' => 'stale_fencing_token',
                    'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                    'leaderEpoch' => $controlPlane->leaderEpoch,
                ], 'control-plane-stale-token-' . $idempotencyKey);
                throw HttpException::conflict('The provider callback fencing token is stale.', 'stale_fencing_token', [
                    'expectedLeaderEpoch' => $controlPlane->leaderEpoch,
                ]);
            }
        }
    }

    private function assertResourceNotFenced(string $siteId, string $hostId, string $resourceType = '', string $resourceId = ''): void
    {
        if ($siteId !== '') {
            $site = $this->repo->findSite($siteId);
            if ($site !== null && $site->fenced) {
                throw HttpException::conflict('The Skywriter site is fenced; mutations and stale agent updates are blocked.', 'site_fenced', [
                    'siteId' => $site->id,
                    'fencingEpoch' => $site->fencingEpoch,
                    'fencingReason' => $site->fencingReason,
                ]);
            }
        }
        if ($hostId !== '') {
            $host = $this->repo->findHost($hostId);
            if ($host !== null && $host->fenced) {
                throw HttpException::conflict('The Skywriter host is fenced; mutations and stale agent updates are blocked.', 'host_fenced', [
                    'hostId' => $host->id,
                    'fencingEpoch' => $host->fencingEpoch,
                    'fencingReason' => $host->fencingReason,
                ]);
            }
        }
        if ($resourceType === 'site_cell' && $resourceId !== '') {
            $cell = $this->repo->findSiteCell($resourceId);
            if ($cell !== null && $cell->status === 'revoked') {
                throw HttpException::conflict('The Skywriter site cell has been revoked; stale updates are blocked.', 'site_cell_revoked', ['cellId' => $cell->id, 'revokedAt' => $cell->revokedAt]);
            }
        }
        if ($resourceType === 'identity' && $resourceId !== '') {
            $credential = $this->repo->findIdentityCredential($resourceId);
            if ($credential !== null && in_array($credential->status, ['revoked', 'expired'], true)) {
                throw HttpException::conflict('The Skywriter identity credential is revoked or expired; stale updates are blocked.', 'identity_revoked', ['credentialId' => $credential->id, 'status' => $credential->status]);
            }
        }
    }

    private function providerFor(AuthContextDTO $ctx): SkywriterProviderInterface
    {
        $settings = $this->appSettings->read($ctx->tenant->id, self::SETTINGS_ID);
        $mode = (string) ($settings['providerMode'] ?? 'local');
        $deploymentMode = (string) ($settings['deploymentMode'] ?? 'development');
        if ($deploymentMode === 'production' && $mode !== 'http') {
            throw HttpException::conflict('Skywriter production mode requires the remote HTTP provider; the local mock provider is blocked.', 'production_provider_required', ['deploymentMode' => $deploymentMode, 'providerMode' => $mode]);
        }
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
        if ($provider instanceof HttpSkywriterProvider) {
            $provider->setDefaultContext($this->leaderContext($ctx));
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
            return $fallback + [
                'error' => $e instanceof HttpException ? $e->getMessage() : 'The Skywriter provider request failed.',
                'errorCode' => $e instanceof HttpException ? $e->errorCode : 'provider_call_failed',
            ];
        }
    }

    /** @return array<string, mixed> */
    private function performHostAction(AuthContextDTO $ctx, SkywriterKvmHostDTO $host, string $operationType, string $targetState, array $input, ?string $gateKey): array
    {
        if ($host->fenced) {
            throw HttpException::conflict('The Skywriter host is fenced; host actions are blocked until it is unfenced.', 'host_fenced', [
                'hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch, 'fencingReason' => $host->fencingReason,
            ]);
        }
        $gateApprovalId = $gateKey !== null ? $this->assertApprovalGate($ctx, 'hostGates', $gateKey, $input, [
            'operationType' => $operationType, 'siteId' => $host->siteId, 'resourceType' => 'host',
            'resourceId' => $host->id, 'desiredGeneration' => $host->desiredGeneration + 1,
            'input' => ['name' => $host->name, 'state' => $targetState],
        ]) : '';
        $approvalRef = trim((string) ($input['approvalRef'] ?? '')) ?: $gateApprovalId;
        $previousState = $host->state;
        $host->state = $targetState;
        $host->desiredGeneration++;
        $host->providerStatus = 'pending';
        $host->lastError = null;
        $host->updatedBy = ($ctx->actorId() ?? $ctx->actorName());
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
            'approvalId' => $gateApprovalId,
        ], false);
        $fresh = $this->repo->findHost($host->id) ?? $host;
        if ($fresh->ciId !== null && $fresh->ciId !== '') {
            $this->syncCmdbHost($ctx, $fresh, $operationType, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->id, 'status' => $fresh->state]);
        }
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
            ] + $this->leaderContext($ctx));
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
     * Apply a provider-delivered ILA resolution outcome. Only display metadata
     * (label and lastResolvedAt) may change; host identity, URL, desired state,
     * observed state, generations and epochs stay untouched. Stale or mismatched
     * responses are rejected before persistence. Failed/unavailable lookups emit
     * a metadata-only event and never mutate the host or block host edits.
     *
     * @param array<string, mixed> $payload
     */
    private function applyIlaResolutionOutcome(AuthContextDTO $ctx, SkywriterOperationDTO $operation, string $status, array $payload): bool
    {
        if ($operation->type !== 'host.resolve_ila') {
            return false;
        }
        $host = $this->repo->findHost($operation->resourceId);
        $expectedId = trim((string) ($operation->input['ilaRefId'] ?? ''));
        if ($status !== 'succeeded') {
            $reason = $operation->error !== '' ? $operation->error : 'provider_operation_' . $status;
            $this->publish($ctx, 'host.ila_resolution_failed', [
                'hostId' => $operation->resourceId,
                'hostName' => $host?->name ?? '',
                'siteId' => $operation->siteId,
                'ilaRefId' => $expectedId,
                'operationId' => $operation->id,
                'reason' => mb_substr($reason, 0, 200),
            ], 'host-ila-resolution-failed-' . $operation->id . '-' . ($operation->updatedAt !== '' ? $operation->updatedAt : Dates::now()));
            return false;
        }
        if ($host === null) {
            throw HttpException::notFound('Skywriter host not found.', 'skywriter_host_not_found');
        }
        if ($expectedId === '' || !is_array($host->ilaRef) || trim((string) ($host->ilaRef['id'] ?? '')) !== $expectedId) {
            throw HttpException::conflict('The ILA pointer changed after this resolution was requested.', 'ila_ref_stale', [
                'hostId' => $host->id,
                'expectedIlaRefId' => $expectedId,
                'currentIlaRefId' => (string) ($host->ilaRef['id'] ?? ''),
            ]);
        }
        $raw = $payload['ilaRef'] ?? (is_array($payload['result'] ?? null) ? ($payload['result']['ilaRef'] ?? null) : null);
        if (!is_array($raw)) {
            throw HttpException::validation(['ilaRef' => 'The provider must return ILA display metadata.']);
        }
        $errors = [];
        $normalized = $this->normalizeIlaRef($raw, $errors);
        if ($errors !== [] || $normalized === null) {
            if ($errors === []) {
                $errors['ilaRef'] = 'The provider returned invalid ILA display metadata.';
            }
            throw HttpException::validation($errors);
        }
        if ($normalized['id'] !== $expectedId) {
            throw HttpException::conflict('The resolved ILA record does not match the host pointer.', 'ila_ref_mismatch', [
                'hostId' => $host->id,
                'expectedIlaRefId' => $expectedId,
                'resolvedIlaRefId' => $normalized['id'],
            ]);
        }
        $now = Dates::now();
        $updated = $host->ilaRef;
        if (array_key_exists('label', $normalized)) {
            $updated['label'] = $normalized['label'];
        }
        $resolvedAt = $normalized['lastResolvedAt'] ?? $now;
        $updated['lastResolvedAt'] = $resolvedAt;
        $host->ilaRef = $updated;
        $host->updatedAt = $now;
        $this->repo->saveHost($host);
        $this->publish($ctx, 'host.ila_resolved', [
            'hostId' => $host->id,
            'hostName' => $host->name,
            'siteId' => $host->siteId,
            'ilaRefId' => $expectedId,
            'label' => (string) ($updated['label'] ?? ''),
            'lastResolvedAt' => $resolvedAt,
            'operationId' => $operation->id,
        ], 'host-ila-resolved-' . $host->id . '-' . $operation->id);
        return true;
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
        $raw['fencingState'] = $host->fenced ? 'fenced' : 'unfenced';
        $raw['fencingStateLabel'] = $this->labelFor('fencingStates', $raw['fencingState']);
        $raw['fencingReasonLabel'] = $host->fencingReason !== null && $host->fencingReason !== '' ? $this->labelFor('fencingReasons', $host->fencingReason) : '';
        $raw['drainStateLabel'] = $this->labelFor('hostDrainStates', $host->drainState);
        $raw['maintenanceReasonLabel'] = $host->maintenanceReason !== '' ? $this->labelFor('maintenanceReasons', $host->maintenanceReason) : '';
        $raw['replacesHostName'] = $host->replacesHostId !== null ? ($this->repo->findHost($host->replacesHostId)?->name ?? '') : '';
        $raw['replacedByHostName'] = $host->replacedByHostId !== null ? ($this->repo->findHost($host->replacedByHostId)?->name ?? '') : '';
        $raw['permissions'] = [
            'canFence' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'fence', SkywriterPolicies::fleetObject($host->toArray())),
            'canUnfence' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'unfence', SkywriterPolicies::fleetObject($host->toArray())),
            'canDrain' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'drain', SkywriterPolicies::fleetObject($host->toArray())),
            'canEvacuate' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'evacuate', SkywriterPolicies::fleetObject($host->toArray())),
            'canResume' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'resume', SkywriterPolicies::fleetObject($host->toArray())),
            'canReplace' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'replace', SkywriterPolicies::fleetObject($host->toArray())),
            'canResolveIla' => $this->authorization->can($ctx, 'skywriter_kvm_host', 'resolve_ila', SkywriterPolicies::fleetObject($host->toArray())),
            'canManageCmdb' => $this->authorization->can($ctx, 'skywriter_cmdb_link', 'link', ['id' => 'cmdb-links', 'tenantId' => '', 'scope' => 'platform', 'resourceType' => 'host']),
        ];
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_kvm_host', SkywriterPolicies::fleetObject($host->toArray()));
        if ($this->cmdb !== null && $mutable) {
            $link = $this->cmdb->linkForResource($ctx, 'host', $host->id);
            if ($link !== null) $raw['cmdbLink'] = $link;
        }
        if (!$mutable) {
            unset($raw['ilaRef'], $raw['observed'], $raw['createdBy'], $raw['updatedBy'], $raw['ciId']);
            $raw['redactedFields'] = ['ilaRef', 'observed', 'createdBy', 'updatedBy', 'ciId'];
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

    private function assertCanReadStorageFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_storage_pool'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'read', SkywriterPolicies::fleetObject(['id' => 'storage']))) {
            throw HttpException::forbidden('You do not have permission to view the Skywriter storage fleet.');
        }
    }

    private function assertCanManageStorageFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_storage_pool'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'manage', SkywriterPolicies::fleetObject(['id' => 'storage']))) {
            throw HttpException::forbidden('Platform storage authority is required to manage the Skywriter storage fleet.');
        }
    }

    private function assertCanReadNetworkFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_network'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'read', SkywriterPolicies::fleetObject(['id' => 'network']))) {
            throw HttpException::forbidden('You do not have permission to view the Skywriter network fleet.');
        }
    }

    private function assertCanManageNetworkFleet(AuthContextDTO $ctx, string $objectType = 'skywriter_network'): void
    {
        if (!$this->authorization->can($ctx, $objectType, 'manage', SkywriterPolicies::fleetObject(['id' => 'network']))) {
            throw HttpException::forbidden('Platform network authority is required to manage the Skywriter network fleet.');
        }
    }

    private function assertCanTenantStorage(AuthContextDTO $ctx, string $objectType, string $operation, string $id): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, ['id' => $id, 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter storage records.');
        }
    }

    private function assertCanTenantNetwork(AuthContextDTO $ctx, string $objectType, string $operation, string $id): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, ['id' => $id, 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter network records.');
        }
    }

    private function canManageTenantStorage(AuthContextDTO $ctx): bool
    {
        return $this->authorization->can($ctx, 'skywriter_volume', 'manage', ['id' => 'volumes', 'tenantId' => $ctx->tenant->id]);
    }

    private function canManageTenantNetwork(AuthContextDTO $ctx): bool
    {
        return $this->authorization->can($ctx, 'skywriter_ip_allocation', 'manage', ['id' => 'allocations', 'tenantId' => $ctx->tenant->id]);
    }

    /** @return array<string, string> */
    private function siteNameMap(): array
    {
        $map = [];
        foreach ($this->repo->sites() as $site) {
            $map[$site->id] = $site->name;
        }
        return $map;
    }

    /** @param string[] $fallback @return string[] */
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

    private function storagePoolSiteId(SkywriterStoragePoolDTO $pool): ?string
    {
        $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
        return $cluster?->siteId;
    }

    private function findStorageClusterOrFail(string $id): SkywriterStorageClusterDTO
    {
        $row = $this->repo->findStorageCluster(trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter storage cluster not found.');
        return $row;
    }

    private function findStoragePoolOrFail(string $id): SkywriterStoragePoolDTO
    {
        $row = $this->repo->findStoragePool(trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter storage pool not found.');
        return $row;
    }

    private function findFabricProfileOrFail(string $id): SkywriterFabricProfileDTO
    {
        $row = $this->repo->findFabricProfile(trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter fabric profile not found.');
        return $row;
    }

    private function findNetworkOrFail(string $id): SkywriterNetworkDTO
    {
        $row = $this->repo->findNetwork(trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter network not found.');
        return $row;
    }

    private function findSubnetOrFail(string $id): SkywriterSubnetDTO
    {
        $row = $this->repo->findSubnet(trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter subnet not found.');
        return $row;
    }

    private function findVolumeOrFail(AuthContextDTO $ctx, string $id): SkywriterVolumeDTO
    {
        $row = $this->repo->findVolume($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter volume not found.');
        return $row;
    }

    private function findSnapshotOrFail(AuthContextDTO $ctx, string $id): SkywriterSnapshotDTO
    {
        $row = $this->repo->findSnapshot($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter snapshot not found.');
        return $row;
    }

    private function findQuotaOrFail(AuthContextDTO $ctx, string $id): SkywriterQuotaDTO
    {
        $row = $this->repo->findQuota($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter quota not found.');
        return $row;
    }

    private function findIpAllocationOrFail(AuthContextDTO $ctx, string $id): SkywriterIpAllocationDTO
    {
        $row = $this->repo->findIpAllocation($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter IP allocation not found.');
        return $row;
    }

    private function findNetworkAclOrFail(AuthContextDTO $ctx, string $id): SkywriterNetworkAclDTO
    {
        $row = $this->repo->findNetworkAcl($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter network ACL not found.');
        return $row;
    }

    /** @return array<string, mixed> */
    private function storageClusterView(AuthContextDTO $ctx, SkywriterStorageClusterDTO $cluster): array
    {
        $raw = $cluster->toArray();
        $raw['siteName'] = $this->repo->findSite($cluster->siteId)?->name ?? '';
        $raw['statusLabel'] = $this->optionLabel('storageStatuses', $cluster->status);
        $raw['backendLabel'] = $this->optionLabel('storageBackends', $cluster->backend);
        $raw['poolCount'] = count(array_filter($this->repo->storagePools(), static fn (SkywriterStoragePoolDTO $p): bool => $p->storageClusterId === $cluster->id));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_storage_cluster', SkywriterPolicies::fleetObject($cluster->toArray()));
        if (!SkywriterPolicies::storageFleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function storagePoolView(AuthContextDTO $ctx, SkywriterStoragePoolDTO $pool): array
    {
        $raw = $pool->toArray();
        $cluster = $this->repo->findStorageCluster($pool->storageClusterId);
        $raw['storageClusterName'] = $cluster?->name ?? '';
        $raw['siteId'] = $cluster?->siteId ?? '';
        $raw['siteName'] = $cluster !== null ? ($this->repo->findSite($cluster->siteId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('storageStatuses', $pool->status);
        $raw['deviceClassLabel'] = $this->optionLabel('storageDeviceClasses', $pool->deviceClass);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_storage_pool', SkywriterPolicies::fleetObject(['id' => $pool->id, 'siteId' => $raw['siteId'], 'state' => $pool->status]));
        if (!SkywriterPolicies::storageFleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function fabricProfileView(AuthContextDTO $ctx, SkywriterFabricProfileDTO $profile): array
    {
        $raw = $profile->toArray();
        $raw['providerLabel'] = $this->optionLabel('fabricProviders', $profile->provider);
        $raw['statusLabel'] = $this->optionLabel('networkStatuses', $profile->status);
        $raw['networkCount'] = count(array_filter($this->repo->networks(), static fn (SkywriterNetworkDTO $n): bool => $n->fabricProfileId === $profile->id));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_fabric_profile', SkywriterPolicies::fleetObject(['id' => $profile->id, 'state' => $profile->status]));
        if (!SkywriterPolicies::networkFleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function networkView(AuthContextDTO $ctx, SkywriterNetworkDTO $network): array
    {
        $raw = $network->toArray();
        $raw['siteName'] = $this->repo->findSite($network->siteId)?->name ?? '';
        $raw['fabricProfileName'] = $network->fabricProfileId !== null ? ($this->repo->findFabricProfile($network->fabricProfileId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('networkStatuses', $network->status);
        $raw['subnetCount'] = count(array_filter($this->repo->subnets(), static fn (SkywriterSubnetDTO $s): bool => $s->networkId === $network->id));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_network', SkywriterPolicies::fleetObject($network->toArray()));
        if (!SkywriterPolicies::networkFleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function subnetView(AuthContextDTO $ctx, SkywriterSubnetDTO $subnet): array
    {
        $raw = $subnet->toArray();
        $network = $this->repo->findNetwork($subnet->networkId);
        $raw['networkName'] = $network?->name ?? '';
        $raw['siteId'] = $network?->siteId ?? '';
        $raw['siteName'] = $network !== null ? ($this->repo->findSite($network->siteId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('networkStatuses', $subnet->status);
        $raw['allocationCount'] = count(array_filter(
            $this->repo->ipAllocationsForTenant($ctx->tenant->id),
            static fn (SkywriterIpAllocationDTO $a): bool => $a->subnetId === $subnet->id && $a->status !== 'released'
        ));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_subnet', SkywriterPolicies::fleetObject(['id' => $subnet->id, 'siteId' => $raw['siteId'], 'state' => $subnet->status]));
        if (!SkywriterPolicies::networkFleetMutable($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function volumeView(AuthContextDTO $ctx, SkywriterVolumeDTO $volume): array
    {
        $raw = $volume->toArray();
        $pool = $this->repo->findStoragePool($volume->storagePoolId);
        $cluster = $pool !== null ? $this->repo->findStorageCluster($pool->storageClusterId) : null;
        $raw['storagePoolName'] = $pool?->name ?? '';
        $raw['storageClusterName'] = $cluster?->name ?? '';
        $raw['siteName'] = $volume->siteId !== null ? ($this->repo->findSite($volume->siteId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('volumeStatuses', $volume->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_volume', ['id' => $volume->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->canManageTenantStorage($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function snapshotView(AuthContextDTO $ctx, SkywriterSnapshotDTO $snapshot): array
    {
        $raw = $snapshot->toArray();
        $volume = $this->repo->findVolume($ctx->tenant->id, $snapshot->volumeId);
        $raw['volumeName'] = $volume?->name ?? '';
        $raw['storagePoolId'] = $volume?->storagePoolId ?? '';
        $raw['siteId'] = $volume?->siteId ?? '';
        $raw['siteName'] = $volume?->siteId !== null ? ($this->repo->findSite($volume->siteId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('snapshotStatuses', $snapshot->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_snapshot', ['id' => $snapshot->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->canManageTenantStorage($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function quotaView(AuthContextDTO $ctx, SkywriterQuotaDTO $quota): array
    {
        $raw = $quota->toArray();
        $meta = $this->quotaTypeMeta($quota->resourceType);
        $current = $this->quotaCurrentUsage($ctx, $quota->resourceType, $quota->siteId);
        $raw['resourceTypeLabel'] = $meta['label'];
        $raw['unit'] = $meta['unit'];
        $raw['statusLabel'] = $this->optionLabel('quotaStatuses', $quota->status);
        $raw['siteName'] = $quota->siteId !== null ? ($this->repo->findSite($quota->siteId)?->name ?? '') : '';
        $raw['currentUsage'] = $current;
        $raw['remaining'] = max(0, $quota->limitValue - $current);
        $raw['exceeded'] = $current > $quota->limitValue;
        $warnPercent = max(1, min(99, (int) ($this->config()['quotaWarningPercent'] ?? 80)));
        $raw['usagePercent'] = $quota->limitValue > 0
            ? round(min(100.0, ($current / $quota->limitValue) * 100), 1)
            : ($current > 0 ? 100.0 : 0.0);
        $raw['nearLimit'] = $raw['exceeded'] || ($quota->limitValue > 0 && $current >= ($quota->limitValue * $warnPercent / 100));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_quota', ['id' => $quota->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->canManageTenantStorage($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function ipAllocationView(AuthContextDTO $ctx, SkywriterIpAllocationDTO $allocation): array
    {
        $raw = $allocation->toArray();
        $subnet = $this->repo->findSubnet($allocation->subnetId);
        $network = $subnet !== null ? $this->repo->findNetwork($subnet->networkId) : null;
        $raw['subnetName'] = $subnet?->name ?? '';
        $raw['subnetCidr'] = $subnet?->cidr ?? '';
        $raw['subnetGateway'] = $subnet?->gateway ?? '';
        $raw['networkName'] = $network?->name ?? '';
        $raw['siteId'] = $network?->siteId ?? '';
        $raw['siteName'] = $network !== null ? ($this->repo->findSite($network->siteId)?->name ?? '') : '';
        $resourceDisplay = ($allocation->resourceType ?? '') !== '' || ($allocation->resourceId ?? '') !== ''
            ? $this->resourceDisplay($ctx, (string) ($allocation->resourceType ?? ''), (string) ($allocation->resourceId ?? ''), $raw['siteId'])
            : null;
        $raw['resourceTypeLabel'] = $resourceDisplay['resourceTypeLabel'] ?? '';
        $raw['resourceName'] = $resourceDisplay['resourceName'] ?? '';
        $raw['statusLabel'] = $this->optionLabel('ipAllocationStatuses', $allocation->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_ip_allocation', ['id' => $allocation->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->canManageTenantNetwork($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function networkAclView(AuthContextDTO $ctx, SkywriterNetworkAclDTO $acl): array
    {
        $raw = $acl->toArray();
        $network = $this->repo->findNetwork($acl->networkId);
        $raw['networkName'] = $network?->name ?? '';
        $raw['siteId'] = $network?->siteId ?? '';
        $raw['siteName'] = $network !== null ? ($this->repo->findSite($network->siteId)?->name ?? '') : '';
        $raw['directionLabel'] = $this->optionLabel('aclDirections', $acl->direction);
        $raw['actionLabel'] = $this->optionLabel('aclActions', $acl->action);
        $raw['protocolLabel'] = $this->optionLabel('aclProtocols', $acl->protocol);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_network_acl', ['id' => $acl->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->canManageTenantNetwork($ctx)) {
            unset($raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy'];
        }
        return $raw;
    }

    private function optionLabel(string $listKey, string $id): string
    {
        foreach (($this->config()[$listKey] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row['label'] ?? $id);
            }
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    /** @return array{label:string, unit:string} */
    private function quotaTypeMeta(string $resourceType): array
    {
        foreach (($this->config()['quotaResourceTypes'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $resourceType) {
                return ['label' => (string) ($row['label'] ?? $resourceType), 'unit' => (string) ($row['unit'] ?? '')];
            }
        }
        return ['label' => $resourceType, 'unit' => ''];
    }

    private function quotaCurrentUsage(AuthContextDTO $ctx, string $resourceType, ?string $siteId = null): int
    {
        $tenantId = $ctx->tenant->id;
        if (in_array($resourceType, ['storage_gib', 'volume_count', 'vcpu', 'memory_gib', 'vm_count'], true)) {
            $total = 0;
            if (in_array($resourceType, ['storage_gib', 'volume_count'], true)) {
                foreach ($this->repo->volumesForTenant($tenantId) as $volume) {
                    if (in_array($volume->status, ['deleted', 'deleting'], true)) continue;
                    if ($siteId !== null && $siteId !== '' && $volume->siteId !== $siteId) continue;
                    $total += $resourceType === 'storage_gib' ? $volume->sizeGiB : 1;
                }
            }
            if (in_array($resourceType, ['storage_gib', 'vcpu', 'memory_gib', 'vm_count'], true)) {
                foreach ($this->repo->vmsForTenant($tenantId) as $vm) {
                    if (in_array($vm->state, ['deleted', 'deleting'], true)) continue;
                    if ($siteId !== null && $siteId !== '' && $vm->siteId !== $siteId) continue;
                    if ($resourceType === 'vcpu') $total += $vm->cpuCores;
                    elseif ($resourceType === 'memory_gib') $total += $vm->memoryGiB;
                    elseif ($resourceType === 'vm_count') $total += 1;
                    else { foreach ($vm->disks as $disk) $total += max(0, (int) ($disk['sizeGiB'] ?? 0)); }
                }
            }
            return $total;
        }
        if (in_array($resourceType, ['snapshot_gib', 'snapshot_count'], true)) {
            $total = 0;
            foreach ($this->repo->snapshotsForTenant($tenantId) as $snapshot) {
                if (in_array($snapshot->status, ['deleted', 'deleting'], true)) continue;
                if ($siteId !== null && $siteId !== '') {
                    $volume = $this->repo->findVolume($tenantId, $snapshot->volumeId);
                    if (($volume?->siteId ?? '') !== $siteId) continue;
                }
                $total += $resourceType === 'snapshot_gib' ? $snapshot->sizeGiB : 1;
            }
            return $total;
        }
        if ($resourceType === 'ip_address') {
            $total = 0;
            foreach ($this->repo->ipAllocationsForTenant($tenantId) as $allocation) {
                if ($allocation->status === 'released') continue;
                if ($siteId !== null && $siteId !== '') {
                    $subnet = $this->repo->findSubnet($allocation->subnetId);
                    $network = $subnet !== null ? $this->repo->findNetwork($subnet->networkId) : null;
                    if (($network?->siteId ?? '') !== $siteId) continue;
                }
                $total++;
            }
            return $total;
        }
        return 0;
    }

    private function assertQuotaAllows(AuthContextDTO $ctx, string $resourceType, int $delta, ?string $siteId = null): void
    {
        if ($delta <= 0) return;
        foreach ($this->repo->quotasForTenant($ctx->tenant->id) as $quota) {
            if ($quota->status !== 'active' || $quota->resourceType !== $resourceType) continue;
            if ($quota->siteId !== null && $quota->siteId !== '' && $quota->siteId !== $siteId) continue;
            $current = $this->quotaCurrentUsage($ctx, $resourceType, $quota->siteId);
            if ($current + $delta > $quota->limitValue) {
                $this->publish($ctx, 'quota.threshold_reached', [
                    'quotaId' => $quota->id, 'quotaName' => $quota->name,
                    'resourceType' => $quota->resourceType, 'limitValue' => $quota->limitValue,
                    'currentUsage' => $current, 'requested' => $delta, 'projected' => $current + $delta,
                    'siteId' => $quota->siteId ?? '', 'status' => 'exceeded',
                ], 'quota-threshold-' . $quota->id . '-' . $current . '-' . $delta);
                throw HttpException::conflict('This request would exceed the configured Skywriter quota.', 'skywriter_quota_exceeded', [
                    'quotaId' => $quota->id,
                    'quotaName' => $quota->name,
                    'resourceType' => $resourceType,
                    'limit' => $quota->limitValue,
                    'currentUsage' => $current,
                    'requested' => $delta,
                    'projected' => $current + $delta,
                    'siteId' => $siteId ?? '',
                ]);
            }
        }
    }

    /** @param array<string, mixed> $details */
    private function assertInUseDestructive(array $input, string $gateKey, string $conflictCode, string $message, array $details = []): void
    {
        if (($input['force'] ?? false) !== true) {
            throw HttpException::conflict($message, $conflictCode, $details + ['forceAllowedWithApproval' => true]);
        }
        $approvalRef = trim((string) ($input['approvalRef'] ?? ''));
        if ($approvalRef === '') {
            throw HttpException::conflict('Approval is required before forcing this destructive Skywriter action.', 'approval_required', $details + ['gate' => $gateKey]);
        }
    }

    /** @param array<string, mixed> $data
     *  @param array<string, mixed> $errors
     *  @return array{cidr:string}
     */
    private function validateSubnetFields(array $data, ?string $ignoreId, array &$errors): array
    {
        $cidr = trim((string) ($data['cidr'] ?? ''));
        $info = $this->parseCidr($cidr);
        if ($info === null) {
            $errors['cidr'] = 'Enter a canonical IPv4 or IPv6 CIDR such as 10.0.0.0/24 or fd00:10::/64.';
        }
        $gateway = trim((string) ($data['gateway'] ?? ''));
        if ($info !== null && $gateway !== '') {
            if (!$this->isValidIp($gateway) || !$this->cidrContains($info, $gateway) || $this->isNetworkOrBroadcast($info, $gateway)) {
                $errors['gateway'] = 'Gateway must be a usable IP address inside the subnet CIDR.';
            }
        }
        $dns = is_array($data['dnsServers'] ?? null) ? array_values($data['dnsServers']) : [];
        if (count($dns) > 8) $errors['dnsServers'] = 'At most 8 DNS servers can be configured.';
        else {
            foreach ($dns as $server) {
                if (!is_string($server) || !$this->isValidIp($server)) {
                    $errors['dnsServers'] = 'Enter valid IPv4 or IPv6 DNS server addresses.';
                    break;
                }
            }
        }
        if ($info !== null) {
            foreach (['allocationStart' => 'allocationStart', 'allocationEnd' => 'allocationEnd'] as $field => $errorKey) {
                $value = trim((string) ($data[$field] ?? ''));
                if ($value === '') continue;
                if (!$this->isValidIp($value) || !$this->cidrContains($info, $value) || $this->isNetworkOrBroadcast($info, $value)) {
                    $errors[$errorKey] = 'Allocation range addresses must be usable IPs inside the subnet CIDR.';
                }
            }
            $start = trim((string) ($data['allocationStart'] ?? ''));
            $end = trim((string) ($data['allocationEnd'] ?? ''));
            if ($start !== '' && $end !== '' && !isset($errors['allocationStart']) && !isset($errors['allocationEnd'])) {
                $startBin = inet_pton($start);
                $endBin = inet_pton($end);
                if (is_string($startBin) && is_string($endBin) && strcmp($startBin, $endBin) > 0) {
                    $errors['allocationEnd'] = 'Allocation range end must be at or after the start address.';
                }
            }
            $networkId = trim((string) ($data['networkId'] ?? ''));
            if ($networkId !== '') {
                foreach ($this->repo->subnets() as $existing) {
                    if ($existing->id === $ignoreId || $existing->networkId !== $networkId) continue;
                    $existingInfo = $this->parseCidr($existing->cidr);
                    if ($existingInfo !== null && $this->cidrsOverlap($info, $existingInfo)) {
                        $errors['cidr'] = 'Subnet CIDR overlaps existing subnet ' . $existing->name . ' (' . $existing->cidr . ').';
                        break;
                    }
                }
            }
        }
        return ['cidr' => $cidr];
    }

    /** @return array{cidr:string, family:int, prefix:int, binary:string, network:string, mask:string, broadcast:string}|null */
    private function parseCidr(string $cidr): ?array
    {
        $cidr = trim($cidr);
        if ($cidr === '' || substr_count($cidr, '/') !== 1) return null;
        [$ip, $prefixStr] = explode('/', $cidr, 2);
        if (!preg_match('/^\d{1,3}$/', $prefixStr)) return null;
        $prefix = (int) $prefixStr;
        $binary = @inet_pton($ip);
        if (!is_string($binary)) return null;
        $length = strlen($binary);
        $family = $length === 4 ? 4 : ($length === 16 ? 6 : 0);
        if ($family === 0) return null;
        $max = $family === 4 ? 32 : 128;
        if ($prefix < 0 || $prefix > $max) return null;
        $mask = $this->cidrMask($family, $prefix);
        $network = $binary & $mask;
        if ($network !== $binary) return null;
        $broadcast = $network;
        if ($family === 4 && $prefix < 31) {
            $broadcast = $network | ~$mask;
        } elseif ($family === 6 && $prefix < 128) {
            $broadcast = $network | ~$mask;
        }
        return [
            'cidr' => $cidr, 'family' => $family, 'prefix' => $prefix,
            'binary' => $binary, 'network' => $network, 'mask' => $mask, 'broadcast' => $broadcast,
        ];
    }

    private function cidrMask(int $family, int $prefix): string
    {
        $max = $family === 4 ? 32 : 128;
        $bytes = intdiv($max, 8);
        $mask = '';
        for ($i = 0; $i < $bytes; $i++) {
            $bits = max(0, min(8, $prefix - ($i * 8)));
            $mask .= chr($bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF);
        }
        return $mask;
    }

    private function isValidIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false && @inet_pton($ip) !== false;
    }

    /** @param array{cidr:string, family:int, prefix:int, binary:string, network:string, mask:string, broadcast:string} $info */
    private function cidrContains(array $info, string $ip): bool
    {
        $binary = @inet_pton($ip);
        if (!is_string($binary) || strlen($binary) !== ($info['family'] === 4 ? 4 : 16)) return false;
        return ($binary & $info['mask']) === $info['network'];
    }

    /** @param array{cidr:string, family:int, prefix:int, binary:string, network:string, mask:string, broadcast:string} $info */
    private function isNetworkOrBroadcast(array $info, string $ip): bool
    {
        $binary = @inet_pton($ip);
        if (!is_string($binary)) return true;
        if ($info['family'] === 4) {
            if ($info['prefix'] >= 31) return false;
            return $binary === $info['network'] || $binary === $info['broadcast'];
        }
        return $info['prefix'] < 128 ? $binary === $info['network'] : false;
    }

    /** @param array{cidr:string, family:int, prefix:int, binary:string, network:string, mask:string, broadcast:string} $a
     *  @param array{cidr:string, family:int, prefix:int, binary:string, network:string, mask:string, broadcast:string} $b
     */
    private function cidrsOverlap(array $a, array $b): bool
    {
        if ($a['family'] !== $b['family']) return false;
        $prefix = min($a['prefix'], $b['prefix']);
        $mask = $this->cidrMask($a['family'], $prefix);
        return ($a['network'] & $mask) === ($b['network'] & $mask);
    }

    /** @param array<string, bool> $used
     *  @param array<string, mixed> $errors
     */
    private function nextFreeAddress(SkywriterSubnetDTO $subnet, array $used, array &$errors): ?string
    {
        $info = $this->parseCidr($subnet->cidr);
        if ($info === null) {
            $errors['subnetId'] = 'The selected subnet CIDR is invalid.';
            return null;
        }
        if ($info['family'] !== 4) {
            $errors['address'] = 'Enter an explicit IPv6 address for this subnet.';
            return null;
        }
        $network = ip2long(inet_ntop($info['network']));
        $broadcast = ip2long(inet_ntop($info['broadcast']));
        if ($network === false || $broadcast === false) return null;
        $start = $subnet->allocationStart !== null && $subnet->allocationStart !== '' ? ip2long($subnet->allocationStart) : $network + 1;
        $end = $subnet->allocationEnd !== null && $subnet->allocationEnd !== '' ? ip2long($subnet->allocationEnd) : $broadcast - 1;
        if ($start === false || $end === false || $start > $end) return null;
        $gateway = $subnet->gateway !== null && $subnet->gateway !== '' ? ip2long($subnet->gateway) : null;
        $max = min(65536, $end - $start + 1);
        for ($offset = 0; $offset < $max; $offset++) {
            $candidateLong = $start + $offset;
            $candidate = long2ip($candidateLong);
            if ($candidate === false) continue;
            if ($gateway !== null && $candidateLong === $gateway) continue;
            if ($this->isNetworkOrBroadcast($info, $candidate)) continue;
            if (isset($used[strtolower($candidate)])) continue;
            return $candidate;
        }
        $errors['address'] = 'No free IP addresses remain in this subnet allocation range.';
        return null;
    }

    /** @param array<string, bool> $used @param array<string, mixed> $errors */
    private function validateAllocationAddress(SkywriterSubnetDTO $subnet, string $address, array $used, array &$errors): void
    {
        $info = $this->parseCidr($subnet->cidr);
        if ($info === null) {
            $errors['subnetId'] = 'The selected subnet CIDR is invalid.';
            return;
        }
        if (!$this->isValidIp($address) || !$this->cidrContains($info, $address) || $this->isNetworkOrBroadcast($info, $address)) {
            $errors['address'] = 'Enter a usable IP address inside the selected subnet CIDR.';
            return;
        }
        if ($subnet->gateway !== null && $subnet->gateway !== '' && strtolower($subnet->gateway) === strtolower($address)) {
            $errors['address'] = 'The subnet gateway address is already reserved.';
            return;
        }
        if (isset($used[strtolower($address)])) {
            $errors['address'] = 'This IP address is already allocated in the selected subnet.';
        }
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function normalizeAclInput(array $input, ?SkywriterNetworkAclDTO $existing): array
    {
        $current = $existing?->toArray() ?? [];
        $value = static function (string $key, mixed $default = '') use ($input, $current): mixed {
            return array_key_exists($key, $input) ? $input[$key] : ($current[$key] ?? $default);
        };
        $nullableInt = static function (mixed $raw): ?int {
            if ($raw === null || $raw === '') return null;
            return is_numeric($raw) ? (int) $raw : -1;
        };
        return [
            'name' => trim((string) $value('name', '')),
            'networkId' => trim((string) $value('networkId', '')),
            'direction' => strtolower(trim((string) $value('direction', 'ingress'))),
            'action' => strtolower(trim((string) $value('action', 'allow'))),
            'protocol' => strtolower(trim((string) $value('protocol', 'any'))),
            'cidr' => trim((string) ($value('cidr', '') ?? '')),
            'portMin' => $nullableInt($value('portMin', null)),
            'portMax' => $nullableInt($value('portMax', null)),
            'priority' => (int) $value('priority', 1000),
            'securityGroup' => trim((string) ($value('securityGroup', '') ?? '')),
            'enabled' => $value('enabled', true) === true,
            'description' => trim((string) $value('description', '')),
        ];
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $errors */
    private function validateAclFields(array $data, array &$errors): void
    {
        if (!in_array($data['direction'], $this->configIds('aclDirections', SkywriterNetworkAclDTO::DIRECTIONS), true)) $errors['direction'] = 'Select a valid ACL direction.';
        if (!in_array($data['action'], $this->configIds('aclActions', SkywriterNetworkAclDTO::ACTIONS), true)) $errors['action'] = 'Select a valid ACL action.';
        if (!in_array($data['protocol'], $this->configIds('aclProtocols', SkywriterNetworkAclDTO::PROTOCOLS), true)) $errors['protocol'] = 'Select a valid ACL protocol.';
        if ($data['cidr'] !== '' && $this->parseCidr($data['cidr']) === null) $errors['cidr'] = 'Enter a canonical IPv4 or IPv6 CIDR for the ACL source or destination.';
        foreach (['portMin' => 'portMin', 'portMax' => 'portMax'] as $field => $errorKey) {
            $port = $data[$field];
            if ($port !== null && ($port < 0 || $port > 65535)) $errors[$errorKey] = 'Port must be between 0 and 65535.';
        }
        if ($data['portMin'] !== null && $data['portMax'] !== null && $data['portMin'] > $data['portMax']) {
            $errors['portMax'] = 'Port maximum must be at or above the port minimum.';
        }
        if ($data['portMin'] !== null || $data['portMax'] !== null) {
            if (!in_array($data['protocol'], ['tcp', 'udp'], true)) $errors['protocol'] = 'Port ranges require the TCP or UDP protocol.';
        }
        if ($data['priority'] < 0 || $data['priority'] > 10000) $errors['priority'] = 'Priority must be between 0 and 10000.';
        if (mb_strlen($data['securityGroup']) > 120) $errors['securityGroup'] = 'Security group context must be 120 characters or fewer.';
        if (mb_strlen($data['description']) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
    }

    private function assertCanTenantVm(AuthContextDTO $ctx, string $objectType, string $operation, string $id): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, ['id' => $id, 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter virtual-machine records.');
        }
    }

    private function findVmSpecOrFail(AuthContextDTO $ctx, string $id): SkywriterVmSpecDTO
    {
        $row = $this->repo->findVmSpec($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter VM spec not found.');
        return $row;
    }

    private function findVmPoolOrFail(AuthContextDTO $ctx, string $id): SkywriterVmPoolDTO
    {
        $row = $this->repo->findVmPool($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter VM pool not found.');
        return $row;
    }

    private function findIsoOrFail(AuthContextDTO $ctx, string $id): SkywriterIsoDTO
    {
        $row = $this->repo->findIso($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter ISO media not found.');
        return $row;
    }

    private function findTemplateOrFail(AuthContextDTO $ctx, string $id): SkywriterTemplateDTO
    {
        $row = $this->repo->findTemplate($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter template not found.');
        return $row;
    }

    private function findVmOrFail(AuthContextDTO $ctx, string $id): SkywriterVirtualMachineDTO
    {
        $row = $this->repo->findVm($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter virtual machine not found.');
        return $row;
    }

    private function findConsoleSessionOrFail(AuthContextDTO $ctx, string $id): SkywriterConsoleSessionDTO
    {
        $row = $this->repo->findConsoleSession($ctx->tenant->id, trim($id));
        if ($row === null) throw HttpException::notFound('Skywriter console session not found.');
        return $row;
    }

    /** @param array<string, mixed> $errors */
    private function validateVmName(string $name, array &$errors, string $field = 'name'): void
    {
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors[$field] = 'Display name must be between 2 and 120 characters.';
    }

    /** @param array<string, mixed> $errors */
    private function assertUniqueVmName(string $tenantId, string $kind, string $name, ?string $ignoreId, array &$errors): void
    {
        if ($name === '') return;
        $rows = match ($kind) {
            'spec' => $this->repo->vmSpecsForTenant($tenantId),
            'pool' => $this->repo->vmPoolsForTenant($tenantId),
            'template' => $this->repo->templatesForTenant($tenantId),
            'iso' => $this->repo->isosForTenant($tenantId),
            'vm' => $this->repo->vmsForTenant($tenantId),
            default => [],
        };
        foreach ($rows as $row) {
            if (isset($row->id) && $ignoreId !== null && $row->id === $ignoreId) continue;
            if (strcasecmp((string) ($row->name ?? ''), $name) === 0) {
                $errors['name'] = match ($kind) {
                    'spec' => 'A VM spec with this display name already exists.',
                    'pool' => 'A VM pool with this display name already exists.',
                    'template' => 'A template with this display name already exists.',
                    'iso' => 'An ISO with this display name already exists.',
                    default => 'A virtual machine with this display name already exists.',
                };
                break;
            }
        }
    }

    /** @param array<string, mixed> $errors @return array<string, mixed> */
    private function validateVmConfig(array $input, AuthContextDTO $ctx, array &$errors): array
    {
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $site = $siteId !== '' ? $this->repo->findSite($siteId) : null;
        if ($site === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        $clusterId = trim((string) ($input['clusterId'] ?? ''));
        $cluster = null;
        if ($clusterId !== '') {
            $cluster = $this->repo->findCluster($clusterId);
            if ($cluster === null) $errors['clusterId'] = 'Choose an existing Skywriter cluster.';
            elseif ($site !== null && $cluster->siteId !== $site->id) $errors['clusterId'] = 'The cluster belongs to a different Skywriter site.';
        }
        $hostId = trim((string) ($input['hostId'] ?? ''));
        if ($hostId !== '') {
            $host = $this->repo->findHost($hostId);
            if ($host === null) $errors['hostId'] = 'Choose an existing Skywriter host.';
            elseif ($site !== null && $host->siteId !== $site->id) $errors['hostId'] = 'The host belongs to a different Skywriter site.';
            elseif ($cluster !== null && $host->clusterId !== null && $host->clusterId !== $cluster->id) $errors['hostId'] = 'The host belongs to a different Skywriter cluster.';
            elseif ($cluster === null && $host->clusterId !== null) $clusterId = $host->clusterId;
        }
        $cpuCores = (int) ($input['cpuCores'] ?? 2);
        $memoryGiB = (int) ($input['memoryGiB'] ?? 4);
        if ($cpuCores < 1 || $cpuCores > 512) $errors['cpuCores'] = 'CPU cores must be between 1 and 512.';
        if ($memoryGiB < 1 || $memoryGiB > 1048576) $errors['memoryGiB'] = 'Memory must be between 1 and 1048576 GiB.';
        $firmware = strtolower(trim((string) ($input['firmware'] ?? 'uefi')));
        if (!in_array($firmware, $this->configIds('vmFirmware', ['uefi', 'bios']), true)) $errors['firmware'] = 'Select a valid firmware mode.';
        $tpmEnabled = ($input['tpmEnabled'] ?? false) === true;
        if ($tpmEnabled && $firmware !== 'uefi') $errors['firmware'] = 'TPM requires UEFI firmware.';
        $rawBoot = is_array($input['bootOrder'] ?? null) ? $input['bootOrder'] : [];
        $bootOrder = [];
        foreach ($rawBoot as $device) {
            if (is_array($device)) $device = $device['device'] ?? '';
            $device = strtolower(trim((string) $device));
            if ($device === '') continue;
            if (!in_array($device, $this->configIds('vmBootDevices', ['disk', 'network', 'cdrom']), true)) { $errors['bootOrder'] = 'Boot order contains an unsupported device.'; break; }
            if (!in_array($device, $bootOrder, true)) $bootOrder[] = $device;
        }
        if ($bootOrder === [] && !isset($errors['bootOrder'])) $bootOrder = ['disk', 'network'];
        if (count($bootOrder) > 3) $errors['bootOrder'] = 'Boot order can list at most 3 devices.';
        $rawDisks = is_array($input['disks'] ?? null) ? $input['disks'] : [];
        $disks = [];
        if ($rawDisks === []) $errors['disks'] = 'Add at least one disk to the virtual machine configuration.';
        if (count($rawDisks) > 8) $errors['disks'] = 'At most 8 disks can be configured.';
        foreach ($rawDisks as $index => $rawDisk) {
            if (!is_array($rawDisk)) { $errors['disks'] = 'Each disk must be an object.'; break; }
            $size = (int) ($rawDisk['sizeGiB'] ?? 0);
            $poolId = trim((string) ($rawDisk['storagePoolId'] ?? ''));
            $bus = strtolower(trim((string) ($rawDisk['bus'] ?? 'virtio')));
            if ($size < 1 || $size > 1048576) { $errors['disks'] = 'Each disk size must be between 1 and 1048576 GiB.'; break; }
            $pool = $poolId !== '' ? $this->repo->findStoragePool($poolId) : null;
            if ($pool === null) { $errors['disks'] = 'Each disk must reference an existing Skywriter storage pool.'; break; }
            if ($site !== null && $this->storagePoolSiteId($pool) !== $site->id) { $errors['disks'] = 'Each disk storage pool must belong to the virtual machine site.'; break; }
            if (!in_array($bus, $this->configIds('vmDiskBuses', ['virtio', 'scsi', 'sata']), true)) { $errors['disks'] = 'Each disk bus must be a supported disk bus.'; break; }
            $disks[] = ['sizeGiB' => $size, 'storagePoolId' => $poolId, 'bus' => $bus];
        }
        $maxTags = max(1, min(50, (int) (($this->config()['hostMaintenance']['maxPlacementTags'] ?? 10))));
        $rawTags = $input['antiAffinityTags'] ?? [];
        if (is_string($rawTags)) {
            $rawTags = array_values(array_filter(array_map('trim', explode(',', $rawTags)), static fn (string $v): bool => $v !== ''));
        }
        $antiAffinityTags = [];
        if (!is_array($rawTags)) {
            $errors['antiAffinityTags'] = 'Provide a list of anti-affinity tags.';
            $rawTags = [];
        }
        foreach ($rawTags as $tag) {
            $tag = is_scalar($tag) ? trim((string) $tag) : '';
            if ($tag === '') continue;
            if (strlen($tag) > 60 || preg_match('/^[A-Za-z0-9._:-]+$/', $tag) !== 1) {
                $errors['antiAffinityTags'] = 'Anti-affinity tags must be 60 safe characters or fewer.';
                break;
            }
            if (!in_array($tag, $antiAffinityTags, true)) $antiAffinityTags[] = $tag;
        }
        if (count($antiAffinityTags) > $maxTags) $errors['antiAffinityTags'] = 'At most ' . $maxTags . ' anti-affinity tags are allowed.';
        $ciId = trim((string) ($input['ciId'] ?? ''));
        if ($ciId !== '') $this->validateCiReference($ctx, $ciId, $errors);
        foreach ($input as $inputKey => $_) {
            if (preg_match('/(?:secretvalue|secretkey|private_?key|passphrase|credential|api_?key|access_?key)/i', (string) $inputKey) === 1) {
                $errors['secretValue'] = 'Secret values are not accepted in Skywriter virtual machine configuration.';
                break;
            }
        }
        $guestImageId = trim((string) ($input['guestImageId'] ?? ''));
        $guestImage = null;
        if ($guestImageId !== '') {
            $guestImage = $this->findGuestImageRecord($ctx->tenant->id, $guestImageId);
            if ($guestImage === null) $errors['guestImageId'] = 'Choose an existing Skywriter guest image.';
            elseif ($guestImage->status !== 'active') $errors['guestImageId'] = 'Choose an active Skywriter guest image.';
            elseif (!in_array($firmware, $guestImage->firmwares, true)) $errors['firmware'] = 'The selected guest image does not support this firmware mode.';
        }
        $rawCloudInit = is_array($input['cloudInit'] ?? null) ? $input['cloudInit'] : [];
        foreach (['hostname', 'sshAuthorizedKeys', 'networkConfig', 'consolePassword', 'consolePasswordHash', 'enableSerialConsole', 'provisioningMode'] as $ciInputKey) {
            if (array_key_exists($ciInputKey, $input)) $rawCloudInit[$ciInputKey] = $input[$ciInputKey];
        }
        $cloudInitOptions = [
            'hostname' => '', 'sshAuthorizedKeys' => [], 'networkConfig' => null,
            'consolePasswordHash' => '', 'enableSerialConsole' => true, 'provisioningMode' => 'cloud_init',
        ];
        if ($guestImageId !== '' || $rawCloudInit !== []) {
            if ($guestImageId === '' && $rawCloudInit !== []) {
                $errors['guestImageId'] = 'Choose a guest image before configuring first-boot cloud-init options.';
            }
            $ciErrors = [];
            $cloudInitOptions = SkywriterCloudInit::normalizeOptions($rawCloudInit, $this->config, $ciErrors);
            foreach ($ciErrors as $ciKey => $message) {
                $normalized = str_starts_with($ciKey, 'cloudInit.') ? substr($ciKey, 10) : $ciKey;
                if (!isset($errors[$normalized])) $errors[$normalized] = $message;
            }
            if ($guestImage !== null) {
                if (!in_array($cloudInitOptions['provisioningMode'], $guestImage->provisioningModes, true)) {
                    $errors['provisioningMode'] = 'The selected guest image does not support this provisioning mode.';
                }
                $hasCloudInitConfig = $cloudInitOptions['sshAuthorizedKeys'] !== []
                    || $cloudInitOptions['consolePasswordHash'] !== ''
                    || $cloudInitOptions['networkConfig'] !== null
                    || $cloudInitOptions['hostname'] !== ''
                    || $cloudInitOptions['provisioningMode'] === 'cloud_init';
                if (!$guestImage->cloudInit && $hasCloudInitConfig) {
                    $errors['guestImageId'] = 'The selected guest image does not support cloud-init first-boot configuration.';
                }
            }
        }
        $rawNics = is_array($input['nics'] ?? null) ? $input['nics'] : [];
        $nics = [];
        if (count($rawNics) > 8) $errors['nics'] = 'At most 8 network interfaces can be configured.';
        $seenNetworks = [];
        foreach ($rawNics as $rawNic) {
            if (!is_array($rawNic)) { $errors['nics'] = 'Each network interface must be an object.'; break; }
            $networkId = trim((string) ($rawNic['networkId'] ?? ''));
            $network = $networkId !== '' ? $this->repo->findNetwork($networkId) : null;
            if ($network === null) { $errors['nics'] = 'Each network interface must reference an existing Skywriter network.'; break; }
            if ($site !== null && $network->siteId !== $site->id) { $errors['nics'] = 'Each network interface network must belong to the virtual machine site.'; break; }
            if (isset($seenNetworks[$networkId])) { $errors['nics'] = 'A network can only be attached once to the virtual machine.'; break; }
            $seenNetworks[$networkId] = true;
            $subnetId = trim((string) ($rawNic['subnetId'] ?? ''));
            if ($subnetId !== '') {
                $subnet = $this->repo->findSubnet($subnetId);
                if ($subnet === null || $subnet->networkId !== $network->id) { $errors['nics'] = 'Each network interface subnet must belong to its network.'; break; }
            }
            $model = strtolower(trim((string) ($rawNic['model'] ?? 'virtio')));
            if (!in_array($model, $this->configIds('vmNicModels', ['virtio', 'e1000']), true)) { $errors['nics'] = 'Each network interface model must be supported.'; break; }
            $nic = ['networkId' => $networkId, 'model' => $model];
            if ($subnetId !== '') $nic['subnetId'] = $subnetId;
            $nics[] = $nic;
        }
        return [
            'siteId' => $siteId, 'clusterId' => $clusterId !== '' ? $clusterId : null, 'hostId' => $hostId !== '' ? $hostId : null,
            'cpuCores' => $cpuCores, 'memoryGiB' => $memoryGiB,
            'numaEnabled' => ($input['numaEnabled'] ?? false) === true,
            'firmware' => $firmware, 'tpmEnabled' => $tpmEnabled,
            'bootOrder' => $bootOrder, 'disks' => $disks, 'nics' => $nics,
            'antiAffinityTags' => $antiAffinityTags, 'ciId' => $ciId !== '' ? $ciId : null,
            'guestImageId' => $guestImageId !== '' ? $guestImageId : null,
            'cloudInit' => ($guestImageId !== '' || $rawCloudInit !== []) ? $cloudInitOptions : [],
        ];
    }

    private function assertCanGuestImage(AuthContextDTO $ctx, string $operation, string $scope, string $id): void
    {
        $object = ['id' => $id, 'tenantId' => $scope === 'platform' ? '' : $ctx->tenant->id, 'scope' => $scope, 'resourceType' => 'guest_image'];
        if (!$this->authorization->can($ctx, 'skywriter_guest_image', $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter guest images.');
        }
        if ($operation !== 'read' && $scope === 'platform' && !SkywriterPolicies::fleetMutable($ctx)) {
            throw HttpException::forbidden('Platform authority is required to manage platform Skywriter guest images.');
        }
    }

    private function findGuestImageForContext(AuthContextDTO $ctx, string $id): ?SkywriterGuestImageDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        $tenantImage = $this->repo->findGuestImage($ctx->tenant->id, $id);
        if ($tenantImage !== null) return $tenantImage;
        return $this->repo->findPlatformGuestImage($id);
    }

    private function findGuestImageRecord(string $tenantId, string $id): ?SkywriterGuestImageDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        return $this->repo->findGuestImage($tenantId, $id) ?? $this->repo->findPlatformGuestImage($id);
    }

    /** @return SkywriterGuestImageDTO[] */
    private function guestImageCatalog(string $tenantId): array
    {
        $items = array_merge($this->repo->platformGuestImages(), $this->repo->guestImagesForTenant($tenantId));
        usort($items, static fn (SkywriterGuestImageDTO $a, SkywriterGuestImageDTO $b): int => strcmp($a->scope, $b->scope) ?: strnatcasecmp($a->name, $b->name));
        return $items;
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $errors @return array<string, mixed> */
    private function validateGuestImageData(array $input, AuthContextDTO $ctx, ?SkywriterGuestImageDTO $existing, array &$errors): array
    {
        $limits = is_array($this->config()['guestImageLimits'] ?? null) ? $this->config()['guestImageLimits'] : [];
        $scope = strtolower(trim((string) ($input['scope'] ?? $existing?->scope ?? 'tenant')));
        if (!in_array($scope, $this->configIds('guestImageScopes', SkywriterGuestImageDTO::SCOPES), true)) {
            $errors['scope'] = 'Select a valid guest image scope.';
            $scope = 'tenant';
        }
        if ($existing !== null && $scope !== $existing->scope) $errors['scope'] = 'Guest image scope cannot be changed.';
        $name = trim((string) ($input['name'] ?? ''));
        $this->validateVmName($name, $errors);
        if ($name !== '') {
            $tenantId = $scope === 'platform' ? '' : $ctx->tenant->id;
            $all = array_merge($this->repo->platformGuestImages(), $this->repo->guestImagesForTenant($ctx->tenant->id));
            foreach ($all as $row) {
                if ($existing !== null && $row->id === $existing->id) continue;
                if ($row->scope !== $scope) continue;
                if ($scope === 'tenant' && $row->tenantId !== $tenantId) continue;
                if (strcasecmp($row->name, $name) === 0) {
                    $errors['name'] = 'A guest image with this display name already exists in this scope.';
                    break;
                }
            }
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $distro = strtolower(trim((string) ($input['distro'] ?? '')));
        if (!in_array($distro, $this->configIds('guestImageDistros', ['debian','ubuntu','rocky','alma','rhel','fedora','opensuse','generic']), true)) $errors['distro'] = 'Select a valid guest image distribution.';
        $version = trim((string) ($input['version'] ?? ''));
        if ($version === '') $errors['version'] = 'Enter a guest image version.';
        elseif (mb_strlen($version) > 60) $errors['version'] = 'Version must be 60 characters or fewer.';
        $release = trim((string) ($input['release'] ?? ''));
        if (mb_strlen($release) > 60) $errors['release'] = 'Release must be 60 characters or fewer.';
        $architecture = strtolower(trim((string) ($input['architecture'] ?? 'x86_64')));
        if (!in_array($architecture, $this->configIds('guestImageArchitectures', SkywriterGuestImageDTO::ARCHITECTURES), true)) $errors['architecture'] = 'Select a valid guest image architecture.';
        $format = strtolower(trim((string) ($input['format'] ?? 'qcow2')));
        if (!in_array($format, $this->configIds('guestImageFormats', SkywriterGuestImageDTO::FORMATS), true)) $errors['format'] = 'Select a valid guest image format.';

        $normalizeList = static function (mixed $raw): array {
            if (is_string($raw)) $raw = preg_split('/[\s,]+/', trim($raw)) ?: [];
            if (!is_array($raw)) return [];
            $out = [];
            foreach ($raw as $item) {
                if (!is_scalar($item)) continue;
                $value = strtolower(trim((string) $item));
                if ($value !== '' && !in_array($value, $out, true)) $out[] = $value;
            }
            return $out;
        };
        $allowedFirmwares = $this->configIds('guestImageFirmwares', SkywriterGuestImageDTO::FIRMWARES);
        $firmwares = array_key_exists('firmwares', $input) ? $normalizeList($input['firmwares']) : ($existing?->firmwares ?? ['bios', 'uefi']);
        $ifEmpty = array_key_exists('firmware', $input) ? $normalizeList($input['firmware']) : [];
        if ($firmwares === [] && $ifEmpty !== []) $firmwares = $ifEmpty;
        if ($firmwares === []) $firmwares = ['bios', 'uefi'];
        foreach ($firmwares as $fw) {
            if (!in_array($fw, $allowedFirmwares, true)) { $errors['firmwares'] = 'Select valid firmware compatibility modes.'; break; }
        }
        $firmwares = array_values(array_intersect($allowedFirmwares, $firmwares));
        if ($firmwares === [] && !isset($errors['firmwares'])) $firmwares = ['bios', 'uefi'];

        $allowedModes = $this->configIds('guestImageProvisioningModes', SkywriterGuestImageDTO::PROVISIONING_MODES);
        $provisioningModes = array_key_exists('provisioningModes', $input) ? $normalizeList($input['provisioningModes']) : ($existing?->provisioningModes ?? ['cloud_init']);
        if ($provisioningModes === []) $provisioningModes = ['cloud_init'];
        foreach ($provisioningModes as $mode) {
            if (!in_array($mode, $allowedModes, true)) { $errors['provisioningModes'] = 'Select valid provisioning modes.'; break; }
        }
        $provisioningModes = array_values(array_intersect($allowedModes, $provisioningModes));
        if ($provisioningModes === [] && !isset($errors['provisioningModes'])) $provisioningModes = ['cloud_init'];

        $defaultUser = trim((string) ($input['defaultUser'] ?? ''));
        if ($defaultUser !== '' && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $defaultUser) !== 1) $errors['defaultUser'] = 'Default user must be a valid lower-case Linux user name.';
        $virtioDrivers = ($input['virtioDrivers'] ?? $existing?->virtioDrivers ?? true) !== false;
        $cloudInit = ($input['cloudInit'] ?? $existing?->cloudInit ?? true) !== false;
        $guestTools = ($input['guestTools'] ?? $existing?->guestTools ?? true) !== false;

        // Credential-free source locator validation.
        $sourceType = strtolower(trim((string) ($input['sourceType'] ?? '')));
        $rawUrl = trim((string) ($input['sourceUrl'] ?? ''));
        $rawPath = trim((string) ($input['sourcePath'] ?? ''));
        $sourceLocator = trim((string) ($input['sourceLocator'] ?? $input['source'] ?? ''));
        if ($sourceLocator === '') $sourceLocator = $rawUrl !== '' ? $rawUrl : $rawPath;
        $registryDigest = trim((string) ($input['registryDigest'] ?? ''));
        if ($sourceType === '') {
            if ($rawUrl !== '' || preg_match('#^https?://#i', $sourceLocator) === 1) $sourceType = 'url';
            elseif ($rawPath !== '') $sourceType = 'path';
            elseif ($registryDigest !== '' || preg_match('/@sha256:[a-f0-9]{64}$/i', $sourceLocator) === 1) $sourceType = 'registry';
            else $sourceType = 'path';
        }
        if (!in_array($sourceType, $this->configIds('guestImageSourceTypes', SkywriterGuestImageDTO::SOURCE_TYPES), true)) {
            $errors['sourceType'] = 'Select a valid guest image source type.';
            $sourceType = 'path';
        }
        if ($sourceType === 'url') {
            if ($sourceLocator === '') {
                $errors['sourceLocator'] = 'Enter an HTTPS artifact URL.';
            } else {
                $this->validateHttpUrl($sourceLocator, $errors, 'sourceLocator', 'Enter a valid HTTP or HTTPS artifact URL without credentials, query strings or fragments.');
                if (preg_match('/[?&#@]/', $sourceLocator) === 1 && !isset($errors['sourceLocator'])) $errors['sourceLocator'] = 'Enter a valid HTTP or HTTPS artifact URL without credentials, query strings or fragments.';
            }
        } elseif ($sourceType === 'path') {
            if ($sourceLocator === '') $errors['sourceLocator'] = 'Enter a safe local artifact path.';
            elseif (strlen($sourceLocator) > 500 || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $sourceLocator) === 1 || preg_match('/[\x00-\x1F\x7F]/', $sourceLocator) === 1 || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:\/\//', $sourceLocator) === 1 || preg_match('#^[A-Za-z0-9._/-]+$#', $sourceLocator) !== 1) {
                $errors['sourceLocator'] = 'Enter a safe relative or absolute artifact path without traversal, URL schemes, credentials or special characters.';
            }
        } else {
            if ($sourceLocator === '' && $registryDigest !== '') $sourceLocator = $registryDigest;
            if ($sourceLocator === '') $errors['sourceLocator'] = 'Enter a registry reference or digest.';
            elseif (strlen($sourceLocator) > 300 || preg_match('/^[a-z0-9][a-z0-9._\/:-]*(?:@sha256:[a-f0-9]{64})?$/', $sourceLocator) !== 1) {
                $errors['sourceLocator'] = 'Enter a valid lower-case registry reference (optional @sha256 digest).';
            }
            if ($registryDigest === '' && preg_match('/@(sha256:[a-f0-9]{64})$/', $sourceLocator, $m) === 1) $registryDigest = $m[1];
            if ($registryDigest === '') $errors['registryDigest'] = 'Enter the registry SHA-256 digest.';
        }
        if ($registryDigest !== '') {
            $registryDigest = strtolower($registryDigest);
            if (preg_match('/^[a-f0-9]{64}$/', $registryDigest) === 1) $registryDigest = 'sha256:' . $registryDigest;
            if (preg_match('/^sha256:[a-f0-9]{64}$/', $registryDigest) !== 1) $errors['registryDigest'] = 'Registry digest must use sha256:<64 lower-case hex>.';
        }
        $checksum = strtolower(trim((string) ($input['checksum'] ?? '')));
        if ($checksum !== '' && preg_match('/^[a-f0-9]{64}$/', $checksum) === 1) $checksum = 'sha256:' . $checksum;
        if ($checksum === '' || preg_match('/^sha256:[a-f0-9]{64}$/', $checksum) !== 1) $errors['checksum'] = 'Enter a SHA-256 checksum in sha256:<64 hex> format.';
        $sizeBytes = (int) ($input['sizeBytes'] ?? 0);
        if ($sizeBytes <= 0 && array_key_exists('sizeGiB', $input)) $sizeBytes = (int) round(max(0, (float) $input['sizeGiB']) * 1073741824);
        $maxSize = max(1, (int) ($limits['maxSizeBytes'] ?? 1099511627776));
        if ($sizeBytes < 1 || $sizeBytes > $maxSize) $errors['sizeBytes'] = 'Guest image size must be between 1 byte and ' . $maxSize . ' bytes (or specify sizeGiB).';

        $status = strtolower(trim((string) ($input['status'] ?? ($existing?->status ?? ((($input['active'] ?? true) !== false) ? 'active' : 'disabled')))));
        if (!in_array($status, $this->configIds('guestImageStatuses', SkywriterGuestImageDTO::STATUSES), true)) $errors['status'] = 'Select a valid guest image status.';
        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : ($existing?->metadata ?? []);
        if (array_is_list($metadata) && $metadata !== []) $errors['metadata'] = 'Metadata must be a key-value object.';
        $maxMeta = max(256, (int) ($limits['maxMetadataBytes'] ?? 4096));
        $metaCheck = [];
        $this->assertNoGuestImageSecretFields($metadata, $errors, $metaCheck);
        $encodedMeta = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encodedMeta) || strlen($encodedMeta) > $maxMeta) $errors['metadata'] = 'Guest image metadata must be at most ' . $maxMeta . ' bytes.';

        return [
            'name' => $name, 'description' => $description, 'distro' => $distro, 'version' => $version,
            'release' => $release, 'architecture' => $architecture, 'format' => $format,
            'sourceType' => $sourceType, 'sourceLocator' => $sourceLocator, 'registryDigest' => $registryDigest,
            'checksum' => $checksum, 'sizeBytes' => $sizeBytes, 'firmwares' => $firmwares,
            'virtioDrivers' => $virtioDrivers, 'cloudInit' => $cloudInit, 'guestTools' => $guestTools,
            'defaultUser' => $defaultUser, 'provisioningModes' => $provisioningModes, 'status' => $status,
            'metadata' => $metadata,
        ];
    }

    /** @param array<string, mixed> $value @param array<string, mixed> $errors */
    private function assertNoGuestImageSecretFields(array $value, array &$errors, array &$seen, int $depth = 0): void
    {
        if ($depth > 5) { $errors['metadata'] = 'Metadata is too deeply nested.'; return; }
        foreach ($value as $key => $item) {
            $name = (string) $key;
            if (preg_match('/secret|password|passwd|private[_ -]?key|passphrase|credential|token|api[_ -]?key|access[_ -]?key|query/i', $name) === 1) {
                $errors['metadata'] = 'Secret and credential fields are not accepted in guest image metadata.';
                return;
            }
            if (is_array($item)) {
                $this->assertNoGuestImageSecretFields($item, $errors, $seen, $depth + 1);
                if (isset($errors['metadata'])) return;
            } elseif (is_string($item) && (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $item) === 1 || preg_match('#^[a-z][a-z0-9+.-]*://[^/\s]+:[^@\s]+@#i', $item) === 1)) {
                $errors['metadata'] = 'Secret or credentialed values are not accepted in guest image metadata.';
                return;
            }
        }
    }

    /** @return array<string, mixed> */
    private function guestImageEventPayload(SkywriterGuestImageDTO $image): array
    {
        return [
            'guestImageId' => $image->id, 'guestImageName' => $image->name, 'scope' => $image->scope,
            'distro' => $image->distro, 'version' => $image->version, 'release' => $image->release,
            'architecture' => $image->architecture, 'format' => $image->format,
            'status' => $image->status, 'active' => $image->status === 'active',
            'cloudInit' => $image->cloudInit, 'guestTools' => $image->guestTools,
            'firmwares' => $image->firmwares, 'provisioningModes' => $image->provisioningModes,
        ];
    }

    /** @return array<string, mixed> */
    private function guestImageView(AuthContextDTO $ctx, SkywriterGuestImageDTO $image): array
    {
        $raw = $image->toArray();
        $raw['scopeLabel'] = $this->optionLabel('guestImageScopes', $image->scope);
        $raw['distroLabel'] = $this->optionLabel('guestImageDistros', $image->distro);
        $raw['architectureLabel'] = $image->architecture;
        $raw['formatLabel'] = $this->optionLabel('guestImageFormats', $image->format);
        $raw['statusLabel'] = $this->optionLabel('guestImageStatuses', $image->status);
        $raw['active'] = $image->status === 'active';
        $raw['sizeGiB'] = round($image->sizeBytes / 1073741824, 3);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_guest_image', [
            'id' => $image->id, 'tenantId' => $image->scope === 'tenant' ? $image->tenantId : '',
            'scope' => $image->scope, 'resourceType' => 'guest_image',
        ]);
        if (!SkywriterPolicies::vmTenantMutable($ctx) && $image->scope === 'tenant') {
            unset($raw['createdBy'], $raw['updatedBy'], $raw['metadata']);
            $raw['redactedFields'] = ['createdBy', 'updatedBy', 'metadata'];
        }
        return $raw;
    }

    /** @return array<string, mixed>|null */
    private function guestImageProvisioningPayload(?string $guestImageId, string $tenantId): ?array
    {
        if ($guestImageId === null || $guestImageId === '') return null;
        $image = $this->findGuestImageRecord($tenantId, $guestImageId);
        if ($image === null) return null;
        return [
            'id' => $image->id, 'name' => $image->name, 'distro' => $image->distro, 'version' => $image->version,
            'release' => $image->release, 'architecture' => $image->architecture, 'format' => $image->format,
            'sourceType' => $image->sourceType, 'sourceLocator' => $image->sourceLocator, 'registryDigest' => $image->registryDigest,
            'checksum' => $image->checksum, 'sizeBytes' => $image->sizeBytes, 'firmwares' => $image->firmwares,
            'virtioDrivers' => $image->virtioDrivers, 'cloudInit' => $image->cloudInit, 'guestTools' => $image->guestTools,
            'defaultUser' => $image->defaultUser, 'provisioningModes' => $image->provisioningModes,
        ];
    }

    /** @param array<string, mixed> $errors @return array<string, mixed> */
    private function validateIsoData(array $input, array &$errors): array
    {
        $version = trim((string) ($input['version'] ?? ''));
        $sourceUrl = trim((string) ($input['sourceUrl'] ?? ''));
        $checksum = trim((string) ($input['checksum'] ?? ''));
        $sizeGiB = (int) ($input['sizeGiB'] ?? 0);
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($version) > 60) $errors['version'] = 'Version must be 60 characters or fewer.';
        if ($sourceUrl !== '') $this->validateHttpUrl($sourceUrl, $errors, 'sourceUrl', 'Enter a valid HTTP or HTTPS ISO source URL without credentials, query strings or fragments.');
        if ($checksum !== '' && (strlen($checksum) > 160 || preg_match('/^[A-Za-z0-9._:+-]+$/', $checksum) !== 1)) $errors['checksum'] = 'Checksum must be 160 safe characters or fewer.';
        if ($sizeGiB < 0 || $sizeGiB > 1048576) $errors['sizeGiB'] = 'ISO size must be between 0 and 1048576 GiB.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        return ['version' => $version, 'sourceUrl' => $sourceUrl, 'checksum' => $checksum, 'sizeGiB' => $sizeGiB, 'description' => $description, 'active' => ($input['active'] ?? true) !== false];
    }

    private function assertVmGate(AuthContextDTO $ctx, array $input, string $gateKey, array $context, bool $forceApproval = false): string
    {
        return $this->assertApprovalGate($ctx, 'vmGates', $gateKey, $input, $context, $forceApproval);
    }

    private function assertVmQuotaAllows(AuthContextDTO $ctx, array $config, ?string $ignoreVmId): void
    {
        $siteId = (string) ($config['siteId'] ?? '');
        $this->assertQuotaAllows($ctx, 'vcpu', (int) $config['cpuCores'], $siteId);
        $this->assertQuotaAllows($ctx, 'memory_gib', (int) $config['memoryGiB'], $siteId);
        $diskGiB = 0;
        foreach (($config['disks'] ?? []) as $disk) $diskGiB += (int) ($disk['sizeGiB'] ?? 0);
        $this->assertQuotaAllows($ctx, 'storage_gib', $diskGiB, $siteId);
        $this->assertQuotaAllows($ctx, 'vm_count', 1, $siteId);
    }

    private function assertVmQuotaDelta(AuthContextDTO $ctx, array $oldConfig, array $newConfig, ?SkywriterVirtualMachineDTO $ignored = null): void
    {
        $siteId = (string) ($newConfig['siteId'] ?? '');
        foreach (['vcpu' => ['cpuCores', 1], 'memory_gib' => ['memoryGiB', 1]] as $resource => [$key, $factor]) {
            $delta = ((int) ($newConfig[$key] ?? 0) - (int) ($oldConfig[$key] ?? 0)) * $factor;
            if ($delta > 0) $this->assertQuotaAllows($ctx, $resource, $delta, $siteId);
        }
        $oldDisk = 0; $newDisk = 0;
        foreach (($oldConfig['disks'] ?? []) as $disk) $oldDisk += (int) ($disk['sizeGiB'] ?? 0);
        foreach (($newConfig['disks'] ?? []) as $disk) $newDisk += (int) ($disk['sizeGiB'] ?? 0);
        if ($newDisk > $oldDisk) $this->assertQuotaAllows($ctx, 'storage_gib', $newDisk - $oldDisk, $siteId);
    }

    private function assertVmPoolLimit(AuthContextDTO $ctx, SkywriterVmPoolDTO $pool, array $config, ?string $ignoreVmId): void
    {
        $count = 0; $vcpu = 0; $memory = 0;
        foreach ($this->repo->vmsForTenant($ctx->tenant->id) as $vm) {
            if ($vm->id === $ignoreVmId || in_array($vm->state, ['deleted', 'deleting'], true)) continue;
            if ($vm->vmPoolId !== $pool->id) continue;
            $count++; $vcpu += $vm->cpuCores; $memory += $vm->memoryGiB;
        }
        if ($pool->maxVms > 0 && $count + 1 > $pool->maxVms) throw HttpException::conflict('The Skywriter VM pool has reached its virtual machine limit.', 'skywriter_vm_pool_limit', ['vmPoolId' => $pool->id, 'maxVms' => $pool->maxVms]);
        if ($pool->vcpuLimit > 0 && $vcpu + (int) $config['cpuCores'] > $pool->vcpuLimit) throw HttpException::conflict('The Skywriter VM pool has reached its vCPU limit.', 'skywriter_vm_pool_limit', ['vmPoolId' => $pool->id, 'vcpuLimit' => $pool->vcpuLimit]);
        if ($pool->memoryGiBLimit > 0 && $memory + (int) $config['memoryGiB'] > $pool->memoryGiBLimit) throw HttpException::conflict('The Skywriter VM pool has reached its memory limit.', 'skywriter_vm_pool_limit', ['vmPoolId' => $pool->id, 'memoryGiBLimit' => $pool->memoryGiBLimit]);
    }

    /** @param array<string, mixed> $config */
    private function makeVmShell(string $tenantId, string $name, string $description, array $config, string $actorId, string $now, ?string $vmPoolId, ?string $templateId, ?string $vmSpecId, ?string $sourceVmId): SkywriterVirtualMachineDTO
    {
        $vmId = Ids::new('swvm');
        $guestImageId = isset($config['guestImageId']) && (string) $config['guestImageId'] !== '' ? (string) $config['guestImageId'] : null;
        $guestImage = $guestImageId !== null ? $this->findGuestImageRecord($tenantId, $guestImageId) : null;
        $cloudInit = [];
        if ($guestImage !== null) {
            $cloudInit = SkywriterCloudInit::buildProfile(
                is_array($config['cloudInit'] ?? null) ? $config['cloudInit'] : [],
                $tenantId, $vmId, $name, $guestImage
            );
        }
        return new SkywriterVirtualMachineDTO(
            id: $vmId, tenantId: $tenantId, name: $name, description: $description,
            vmSpecId: $vmSpecId, vmPoolId: $vmPoolId, templateId: $templateId, sourceVmId: $sourceVmId,
            siteId: $config['siteId'], clusterId: $config['clusterId'], hostId: $config['hostId'],
            cpuCores: $config['cpuCores'], memoryGiB: $config['memoryGiB'], numaEnabled: $config['numaEnabled'],
            firmware: $config['firmware'], tpmEnabled: $config['tpmEnabled'], bootOrder: $config['bootOrder'],
            disks: $config['disks'], nics: $config['nics'], attachedVolumeIds: [],
            state: 'pending', observedState: 'pending', providerStatus: 'pending',
            desiredGeneration: 1, observedGeneration: 0, createdBy: $actorId, updatedBy: $actorId,
            createdAt: $now, updatedAt: $now,
            antiAffinityTags: $config['antiAffinityTags'] ?? [], ciId: $config['ciId'] ?? null,
            guestImageId: $guestImageId, cloudInit: $cloudInit,
        );
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    private function cloudInitOptionsFromProfile(array $profile): array
    {
        return [
            'hostname' => (string) ($profile['hostname'] ?? ''),
            'sshAuthorizedKeys' => is_array($profile['sshAuthorizedKeys'] ?? null) ? array_values($profile['sshAuthorizedKeys']) : [],
            'networkConfig' => $profile['networkConfig'] ?? null,
            'consolePasswordHash' => (string) ($profile['consolePasswordHash'] ?? ''),
            'enableSerialConsole' => ($profile['enableSerialConsole'] ?? true) !== false,
            'provisioningMode' => (string) ($profile['provisioningMode'] ?? 'cloud_init'),
        ];
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function cloudInitOptionsEqual(array $a, array $b): bool
    {
        return json_encode($a) === json_encode($b);
    }

    /** @return array<string, mixed> */
    private function vmConfigFromVm(SkywriterVirtualMachineDTO $vm): array
    {
        return [
            'siteId' => $vm->siteId, 'clusterId' => $vm->clusterId, 'hostId' => $vm->hostId,
            'cpuCores' => $vm->cpuCores, 'memoryGiB' => $vm->memoryGiB,
            'numaEnabled' => $vm->numaEnabled, 'firmware' => $vm->firmware, 'tpmEnabled' => $vm->tpmEnabled,
            'bootOrder' => $vm->bootOrder, 'disks' => $vm->disks, 'nics' => $vm->nics,
            'antiAffinityTags' => $vm->antiAffinityTags, 'ciId' => $vm->ciId,
            'guestImageId' => $vm->guestImageId,
            'cloudInit' => $vm->cloudInit !== [] ? $this->cloudInitOptionsFromProfile($vm->cloudInit) : [],
        ];
    }

    /** @param array<string, mixed> $config */
    private function applyVmConfig(SkywriterVirtualMachineDTO $vm, array $config): void
    {
        $vm->siteId = $config['siteId']; $vm->clusterId = $config['clusterId']; $vm->hostId = $config['hostId'];
        $vm->cpuCores = $config['cpuCores']; $vm->memoryGiB = $config['memoryGiB'];
        $vm->numaEnabled = $config['numaEnabled']; $vm->firmware = $config['firmware'];
        $vm->tpmEnabled = $config['tpmEnabled']; $vm->bootOrder = $config['bootOrder'];
        $vm->disks = $config['disks']; $vm->nics = $config['nics'];
        $vm->antiAffinityTags = is_array($config['antiAffinityTags'] ?? null) ? array_values($config['antiAffinityTags']) : [];
        $vm->ciId = isset($config['ciId']) && $config['ciId'] !== null && $config['ciId'] !== '' ? (string) $config['ciId'] : null;
        $vm->guestImageId = isset($config['guestImageId']) && (string) $config['guestImageId'] !== '' ? (string) $config['guestImageId'] : null;
        $guestImage = $vm->guestImageId !== null ? $this->findGuestImageRecord($vm->tenantId, $vm->guestImageId) : null;
        if ($guestImage === null) {
            $vm->cloudInit = [];
            return;
        }
        $options = is_array($config['cloudInit'] ?? null) ? $config['cloudInit'] : [];
        $existingOptions = $this->cloudInitOptionsFromProfile($vm->cloudInit);
        $same = $vm->cloudInit !== []
            && ($vm->cloudInit['guestImageId'] ?? null) === $vm->guestImageId
            && $this->cloudInitOptionsEqual($existingOptions, $options);
        if (!$same) {
            $vm->cloudInit = SkywriterCloudInit::buildProfile($options, $vm->tenantId, $vm->id, $vm->name, $guestImage);
        }
    }

    /** @return array<string, mixed> */
    private function vmOperationInput(SkywriterVirtualMachineDTO $vm, string $currentState): array
    {
        $diskGiB = 0;
        foreach ($vm->disks as $disk) $diskGiB += (int) ($disk['sizeGiB'] ?? 0);
        return [
            'vmName' => $vm->name, 'siteId' => $vm->siteId, 'currentState' => $currentState,
            'cpuCores' => $vm->cpuCores, 'memoryGiB' => $vm->memoryGiB,
            'diskGiB' => $diskGiB, 'nicCount' => count($vm->nics),
            'volumeIds' => $vm->attachedVolumeIds,
            'firmware' => $vm->firmware, 'guestImageId' => $vm->guestImageId,
            'guestImage' => $this->guestImageProvisioningPayload($vm->guestImageId, $vm->tenantId),
            'cloudInit' => $vm->cloudInit,
        ];
    }

    /** @return array<string, mixed> */
    private function vmEventPayload(SkywriterVirtualMachineDTO $vm): array
    {
        return [
            'virtualMachineId' => $vm->id, 'virtualMachineName' => $vm->name, 'siteId' => $vm->siteId,
            'vmPoolId' => $vm->vmPoolId ?? '', 'templateId' => $vm->templateId ?? '',
            'guestImageId' => $vm->guestImageId ?? '', 'cloudInitConfigured' => $vm->cloudInit !== [],
            'state' => $vm->state, 'observedState' => $vm->observedState,
            'desiredGeneration' => $vm->desiredGeneration, 'observedGeneration' => $vm->observedGeneration,
        ];
    }

    private function syncVmDesired(AuthContextDTO $ctx, SkywriterVirtualMachineDTO $vm): void
    {
        try {
            $this->providerFor($ctx)->syncDesired(['tenantId' => $ctx->tenant->id, 'siteId' => $vm->siteId, 'vmId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'virtualMachine' => $vm->toArray()] + $this->leaderContext($ctx));
        } catch (\Throwable) {
            // Desired intent is already persisted; provider callbacks surface reconciliation errors.
        }
    }

    /** @return array<string, mixed> */
    private function vmAction(AuthContextDTO $ctx, string $id, string $action, array $input = [], bool $internal = false): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        if (!$internal) $this->assertCanTenantVm($ctx, 'skywriter_virtual_machine', $action, trim($id));
        $vm = $this->findVmOrFail($ctx, $id);
        $spec = match ($action) {
            'start' => [['defined', 'stopped'], 'running', 'virtual_machine.start', 'start'],
            'stop' => [['running'], 'stopped', 'virtual_machine.stop', 'stop'],
            'restart' => [['running', 'stopped'], 'running', 'virtual_machine.restart', 'restart'],
            default => [[], '', '', ''],
        };
        [$allowed, $target, $opType, $gateKey] = $spec;
        if ($allowed === [] || !in_array($vm->state, $allowed, true)) {
            throw HttpException::conflict('This Skywriter virtual-machine transition is not allowed.', 'invalid_vm_transition', ['from' => $vm->state, 'to' => $target, 'allowed' => $allowed]);
        }
        $approvalRef = $this->assertVmGate($ctx, $input, $gateKey, ['operationType' => $opType, 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration + 1, 'input' => ['state' => $target]], $internal && (($input['forceApproval'] ?? false) === true));
        $previous = $vm->state;
        $vm->state = $target; $vm->desiredGeneration++; $vm->providerStatus = 'pending'; $vm->lastError = null;
        $vm->updatedBy = ($ctx->actorId() ?? $ctx->actorName()); $vm->updatedAt = Dates::now();
        $this->repo->saveVm($vm);
        $this->publish($ctx, 'virtual_machine.transitioned', ['virtualMachineId' => $vm->id, 'virtualMachineName' => $vm->name, 'siteId' => $vm->siteId, 'previousState' => $previous, 'state' => $target, 'operationType' => $opType, 'desiredGeneration' => $vm->desiredGeneration, 'observedGeneration' => $vm->observedGeneration], 'vm-transitioned-' . $vm->id . '-g' . $vm->desiredGeneration);
        $this->syncVmDesired($ctx, $vm);
        $operation = $this->recordOperation($ctx, ['type' => $opType, 'siteId' => $vm->siteId, 'resourceType' => 'virtual_machine', 'resourceId' => $vm->id, 'desiredGeneration' => $vm->desiredGeneration, 'idempotencyKey' => trim((string) ($input['idempotencyKey'] ?? '')) ?: $opType . '-' . $vm->id . '-g' . $vm->desiredGeneration, 'input' => $this->vmOperationInput($vm, $target) + ['approvalRef' => $approvalRef], 'approvalRef' => $approvalRef, 'approvalId' => $approvalRef], false);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $vm;
        $this->syncCmdbVm($ctx, $fresh, $opType, false, ['siteId' => $fresh->siteId, 'clusterId' => (string) ($fresh->clusterId ?? ''), 'hostId' => $fresh->observedHostId !== '' ? $fresh->observedHostId : (string) ($fresh->hostId ?? ''), 'status' => $fresh->state]);
        $fresh = $this->repo->findVm($ctx->tenant->id, $vm->id) ?? $fresh;
        return $this->vmView($ctx, $fresh) + ['operation' => $operation];
    }

    /** @return array<string, mixed> */
    private function vmSpecView(AuthContextDTO $ctx, SkywriterVmSpecDTO $spec): array
    {
        $raw = $spec->toArray();
        $raw['siteName'] = $this->repo->findSite($spec->siteId)?->name ?? '';
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_vm_spec', ['id' => $spec->id, 'tenantId' => $ctx->tenant->id]);
        if (!SkywriterPolicies::vmTenantMutable($ctx)) { unset($raw['clusterId'], $raw['hostId'], $raw['createdBy'], $raw['updatedBy']); $raw['redactedFields'] = ['clusterId', 'hostId', 'createdBy', 'updatedBy']; }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function vmPoolView(AuthContextDTO $ctx, SkywriterVmPoolDTO $pool): array
    {
        $raw = $pool->toArray();
        $raw['siteName'] = $pool->siteId !== null ? ($this->repo->findSite($pool->siteId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('vmPoolStatuses', $pool->status);
        $raw['vmCount'] = count(array_filter($this->repo->vmsForTenant($ctx->tenant->id), static fn (SkywriterVirtualMachineDTO $vm): bool => $vm->vmPoolId === $pool->id && $vm->state !== 'deleted'));
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_vm_pool', ['id' => $pool->id, 'tenantId' => $ctx->tenant->id]);
        if (!SkywriterPolicies::vmTenantMutable($ctx)) { unset($raw['createdBy'], $raw['updatedBy']); $raw['redactedFields'] = ['createdBy', 'updatedBy']; }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function isoView(AuthContextDTO $ctx, SkywriterIsoDTO $iso): array
    {
        $raw = $iso->toArray();
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_iso', ['id' => $iso->id, 'tenantId' => $ctx->tenant->id]);
        if (!SkywriterPolicies::vmTenantMutable($ctx)) { unset($raw['createdBy'], $raw['updatedBy']); $raw['redactedFields'] = ['createdBy', 'updatedBy']; }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function templateView(AuthContextDTO $ctx, SkywriterTemplateDTO $template): array
    {
        $raw = $template->toArray();
        $raw['siteName'] = $this->repo->findSite($template->siteId)?->name ?? '';
        $raw['guestImageName'] = $template->guestImageId !== null ? ($this->findGuestImageRecord($ctx->tenant->id, $template->guestImageId)?->name ?? '') : '';
        $raw['statusLabel'] = $this->optionLabel('templateStatuses', $template->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_template', ['id' => $template->id, 'tenantId' => $ctx->tenant->id]);
        if (!SkywriterPolicies::vmTenantMutable($ctx)) { unset($raw['config'], $raw['sourceVmId'], $raw['createdBy'], $raw['updatedBy'], $raw['cloudInit']); $raw['redactedFields'] = ['config', 'sourceVmId', 'createdBy', 'updatedBy', 'cloudInit']; }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function vmView(AuthContextDTO $ctx, SkywriterVirtualMachineDTO $vm): array
    {
        $raw = $vm->toArray();
        $raw['siteName'] = $this->repo->findSite($vm->siteId)?->name ?? '';
        $raw['vmPoolName'] = $vm->vmPoolId !== null ? ($this->repo->findVmPool($ctx->tenant->id, $vm->vmPoolId)?->name ?? '') : '';
        $raw['templateName'] = $vm->templateId !== null ? ($this->repo->findTemplate($ctx->tenant->id, $vm->templateId)?->name ?? '') : '';
        $raw['stateLabel'] = $this->optionLabel('vmStates', $vm->state);
        $raw['observedStateLabel'] = $this->optionLabel('vmStates', $vm->observedState);
        $raw['hasDrift'] = $vm->state !== $vm->observedState || $vm->observedGeneration < $vm->desiredGeneration;
        $raw['canOpenConsole'] = $vm->observedState === 'running' && SkywriterPolicies::consoleUsable($ctx);
        $raw['hostName'] = $vm->hostId !== null && $vm->hostId !== '' ? ($this->repo->findHost($vm->hostId)?->name ?? '') : '';
        $raw['observedHostName'] = $vm->observedHostId !== '' ? ($this->repo->findHost($vm->observedHostId)?->name ?? '') : '';
        $raw['migrationSourceHostName'] = $vm->migrationSourceHostId !== null ? ($this->repo->findHost($vm->migrationSourceHostId)?->name ?? '') : '';
        $raw['migrationTargetHostName'] = $vm->migrationTargetHostId !== null ? ($this->repo->findHost($vm->migrationTargetHostId)?->name ?? '') : '';
        $raw['migrationStateLabel'] = $this->labelFor('migrationStates', $vm->migrationState);
        $raw['migrationModeLabel'] = $vm->migrationMode !== '' ? $this->labelFor('migrationModes', $vm->migrationMode) : '';
        $raw['guestImageName'] = $vm->guestImageId !== null ? ($this->findGuestImageRecord($ctx->tenant->id, $vm->guestImageId)?->name ?? '') : '';
        $raw['cloudInit'] = SkywriterCloudInit::publicView($vm->cloudInit);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_virtual_machine', ['id' => $vm->id, 'tenantId' => $ctx->tenant->id]);
        $raw['permissions'] = ['canManageCmdb' => $this->authorization->can($ctx, 'skywriter_cmdb_link', 'link', ['id' => 'cmdb-links', 'tenantId' => $ctx->tenant->id, 'scope' => 'tenant', 'resourceType' => 'virtual_machine'])];
        if ($this->cmdb !== null) {
            $link = $this->cmdb->linkForResource($ctx, 'virtual_machine', $vm->id);
            if ($link !== null) $raw['cmdbLink'] = $link;
        }
        if (!SkywriterPolicies::vmTenantMutable($ctx)) {
            unset($raw['clusterId'], $raw['hostId'], $raw['observedHostId'], $raw['observed'], $raw['createdBy'], $raw['updatedBy'], $raw['ciId'], $raw['antiAffinityTags'], $raw['migrationSourceHostId'], $raw['migrationTargetHostId'], $raw['cloudInit']);
            $raw['redactedFields'] = ['clusterId', 'hostId', 'observedHostId', 'observed', 'createdBy', 'updatedBy', 'ciId', 'antiAffinityTags', 'migrationSourceHostId', 'migrationTargetHostId', 'cloudInit'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function consoleSessionView(AuthContextDTO $ctx, SkywriterConsoleSessionDTO $session): array
    {
        $raw = $session->toArray();
        unset($raw['tokenHash']);
        $raw['vmName'] = $this->repo->findVm($ctx->tenant->id, $session->vmId)?->name ?? '';
        $raw['statusLabel'] = ucfirst($session->status);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_console_session', ['id' => $session->id, 'tenantId' => $ctx->tenant->id]);
        return $raw;
    }

    private function assertApprovalGate(AuthContextDTO $ctx, string $gateGroup, string $gateKey, array $input, array $context, bool $forceApproval = false): string
    {
        $gates = $this->config()[$gateGroup] ?? [];
        $gate = is_array($gates[$gateKey] ?? null) ? $gates[$gateKey] : [];
        if (($gate['requireApproval'] ?? false) !== true && !$forceApproval) return '';
        $approvalId = trim((string) ($input['approvalId'] ?? ''));
        if ($approvalId !== '') {
            if ($this->approvals === null) return $approvalId;
            $detail = $this->approvals->show($ctx, $approvalId);
            $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
            if (($approval['parentType'] ?? '') !== 'skywriter_operation') {
                throw HttpException::conflict('This approval is not attached to a Skywriter operation.', 'approval_mismatch', ['approvalId' => $approvalId]);
            }
            if (($approval['status'] ?? '') !== 'approved') {
                throw HttpException::conflict('The Skywriter operation approval has not been approved.', 'approval_not_approved', ['approvalId' => $approvalId, 'status' => (string) ($approval['status'] ?? '')]);
            }
            $parentOperationId = (string) ($approval['parentId'] ?? '');
            $parentOperation = $parentOperationId !== '' ? $this->repo->findOperation($ctx->tenant->id, $parentOperationId) : null;
            if ($parentOperation === null) throw HttpException::conflict('This approval is not attached to a valid Skywriter operation.', 'approval_mismatch', ['approvalId' => $approvalId]);
            $expectedType = trim((string) ($context['operationType'] ?? ''));
            $expectedResourceId = trim((string) ($context['resourceId'] ?? ''));
            if ($expectedType !== '' && $parentOperation->type !== $expectedType) throw HttpException::conflict('This approval is for a different Skywriter action.', 'approval_mismatch', ['approvalId' => $approvalId]);
            if ($expectedResourceId !== '' && $parentOperation->resourceId !== $expectedResourceId) throw HttpException::conflict('This approval is for a different Skywriter resource.', 'approval_mismatch', ['approvalId' => $approvalId]);
            if ($parentOperation->status === 'requested') {
                $parentOperation->status = 'approved'; $parentOperation->providerStatus = 'approved'; $parentOperation->approvalId = $approvalId; $parentOperation->updatedAt = Dates::now();
                $this->repo->saveOperation($parentOperation);
                $this->publish($ctx, 'operation.approved', $this->operationEventPayload($parentOperation), 'operation-approved-' . $parentOperation->id);
                $this->publish($ctx, 'approval.decided', ['operationId' => $parentOperation->id, 'operationType' => $parentOperation->type, 'approvalId' => $approvalId, 'gate' => $gateKey, 'status' => 'approved', 'decision' => 'approve', 'siteId' => $parentOperation->siteId], 'skywriter-approval-decided-' . $approvalId . '-approved');
            }
            return $approvalId;
        }
        if ($this->approvals === null) {
            $legacyRef = trim((string) ($input['approvalRef'] ?? ''));
            if ($legacyRef === '') throw HttpException::conflict('Approval is required before this Skywriter action.', 'approval_required', ['gate' => $gateKey]);
            return '';
        }
        $now = Dates::now();
        $operationId = Ids::new('swop');
        $operation = new SkywriterOperationDTO(
            id: $operationId, tenantId: $ctx->tenant->id, type: trim((string) ($context['operationType'] ?? 'operation.sync')),
            siteId: trim((string) ($context['siteId'] ?? '')), resourceType: trim((string) ($context['resourceType'] ?? 'site')),
            resourceId: trim((string) ($context['resourceId'] ?? '')), status: 'requested',
            desiredGeneration: max(1, (int) ($context['desiredGeneration'] ?? 1)), observedGeneration: 0,
            providerStatus: 'awaiting_approval', idempotencyKey: 'approval-request-' . $operationId,
            requestedBy: $ctx->actorId(), requestedByName: $ctx->actorName(),
            input: DomainEventSanitizer::sanitizePayload(is_array($context['input'] ?? null) ? $context['input'] : []),
            createdAt: $now, updatedAt: $now,
        );
        // If an existing operation was passed in context, reuse it; otherwise persist a requested operation.
        $existingId = trim((string) ($context['existingOperationId'] ?? ''));
        if ($existingId !== '') {
            $existing = $this->repo->findOperation($ctx->tenant->id, $existingId);
            if ($existing !== null) $operation = $existing;
        }
        $leaderContext = $this->leaderContext($ctx);
        $operation->status = 'requested'; $operation->providerStatus = 'awaiting_approval'; $operation->updatedAt = $now;
        $operation->leaderEpoch = $leaderContext['leaderEpoch']; $operation->fencingToken = $leaderContext['fencingToken'];
        $this->repo->saveOperation($operation);
        $this->publish($ctx, 'operation.requested', $this->operationEventPayload($operation), 'operation-requested-' . $operation->id);
        $chains = $this->config()['approvalChains'] ?? [];
        $chain = is_array($chains[$gateKey] ?? null) ? $chains[$gateKey] : (is_array($chains['default'] ?? null) ? $chains['default'] : []);
        $steps = is_array($chain['steps'] ?? null) && $chain['steps'] !== [] ? $chain['steps'] : [['name' => 'Skywriter approver', 'approverType' => 'role', 'approverId' => 'app:skywriter:approver']];
        $created = $this->approvals->create($ctx, [
            'parentType' => 'skywriter_operation', 'parentId' => $operation->id,
            'chainName' => trim((string) ($chain['chainName'] ?? 'Skywriter high-risk action approval')) ?: 'Skywriter high-risk action approval',
            'title' => trim((string) ($chain['title'] ?? ('Skywriter ' . str_replace('_', ' ', $gateKey) . ' approval'))),
            'mode' => trim((string) ($chain['mode'] ?? 'single')) ?: 'single',
            'steps' => $steps,
        ], true);
        $approvalId = (string) ($created['approval']['id'] ?? '');
        $operation->approvalId = $approvalId; $operation->updatedAt = Dates::now();
        $this->repo->saveOperation($operation);
        $this->publish($ctx, 'approval.requested', [
            'operationId' => $operation->id, 'operationType' => $operation->type, 'approvalId' => $approvalId,
            'gate' => $gateKey, 'status' => 'pending', 'siteId' => $operation->siteId,
            'desiredGeneration' => $operation->desiredGeneration,
        ], 'skywriter-approval-requested-' . $approvalId);
        throw HttpException::conflict('Approval is required before executing this Skywriter action.', 'approval_required', [
            'gate' => $gateKey, 'operationId' => $operation->id, 'approvalId' => $approvalId,
            'status' => 'requested',
        ]);
    }

    private function assertCanTenantOperation(AuthContextDTO $ctx, string $operation, string $id): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_operation', $operation, ['id' => $id, 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter operations.');
        }
    }

    private function assertCanTenantLease(AuthContextDTO $ctx, string $operation, string $id): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_lease', $operation, ['id' => $id, 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter operation leases.');
        }
    }

    private function findLeaseOrFail(AuthContextDTO $ctx, string $id): SkywriterLeaseDTO
    {
        $lease = $this->repo->findLease($ctx->tenant->id, trim($id));
        if ($lease === null) throw HttpException::notFound('Skywriter operation lease not found.');
        return $lease;
    }

    /** @return array<string, mixed> */
    private function leaseView(AuthContextDTO $ctx, SkywriterLeaseDTO $lease): array
    {
        $raw = $lease->toArray();
        unset($raw['tokenHash']);
        $raw['siteName'] = $lease->siteId !== '' ? ($this->repo->findSite($lease->siteId)?->name ?? '') : '';
        $raw['operationType'] = '';
        $raw['operationTypeLabel'] = '';
        $raw['resourceType'] = '';
        $raw['resourceTypeLabel'] = '';
        $raw['resourceId'] = '';
        $raw['resourceName'] = '';
        $operation = $lease->operationId !== '' ? $this->repo->findOperation($ctx->tenant->id, $lease->operationId) : null;
        if ($operation !== null) {
            $display = $this->resourceDisplay($ctx, $operation->resourceType, $operation->resourceId, $operation->siteId !== '' ? $operation->siteId : $lease->siteId);
            $raw['operationType'] = $operation->type;
            $raw['operationTypeLabel'] = $this->labelFor('operationTypes', $operation->type);
            $raw['resourceType'] = $operation->resourceType;
            $raw['resourceTypeLabel'] = $display['resourceTypeLabel'];
            $raw['resourceId'] = $operation->resourceId;
            $raw['resourceName'] = $display['resourceName'];
            if ($raw['siteName'] === '') {
                $raw['siteName'] = $display['siteName'];
            }
        }
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_lease', ['id' => $lease->id, 'tenantId' => $ctx->tenant->id]);
        return $raw;
    }

    /** @return array<string, mixed> */
    private function leaseEventPayload(SkywriterLeaseDTO $lease): array
    {
        return [
            'leaseId' => $lease->id, 'operationId' => $lease->operationId, 'siteId' => $lease->siteId,
            'epoch' => $lease->epoch, 'holder' => $lease->holder,
            'desiredGeneration' => $lease->desiredGeneration, 'expiresAt' => $lease->expiresAt,
        ];
    }

    private function assertLeaseUsable(AuthContextDTO $ctx, SkywriterLeaseDTO $lease, string $token = ''): void
    {
        $this->assertLeaseLeaderFence($ctx, $lease);
        if ($lease->status === 'released') throw HttpException::conflict('This Skywriter operation lease has been released.', 'lease_released', ['leaseId' => $lease->id]);
        $leaseOperation = $this->repo->findOperation($ctx->tenant->id, $lease->operationId);
        if ($leaseOperation !== null) {
            $this->assertResourceNotFenced($leaseOperation->siteId, $leaseOperation->resourceType === 'host' ? $leaseOperation->resourceId : '', $leaseOperation->resourceType, $leaseOperation->resourceId);
            if ($this->identity !== null) $this->identity->assertOperationNotRevoked($leaseOperation);
        }
        if ($lease->status === 'expired' || ($lease->expiresAt !== '' && strtotime($lease->expiresAt) <= time())) {
            if ($lease->status !== 'expired') {
                $lease->status = 'expired'; $lease->updatedAt = Dates::now(); $this->repo->saveLease($lease);
                $this->publish($ctx, 'lease.expired', $this->leaseEventPayload($lease), 'lease-expired-' . $lease->id);
            }
            throw HttpException::conflict('This Skywriter operation lease has expired.', 'lease_expired', ['leaseId' => $lease->id, 'expiresAt' => $lease->expiresAt]);
        }
        if ($token !== '' && !hash_equals($lease->tokenHash, hash('sha256', $token))) {
            throw HttpException::forbidden('The Skywriter operation lease token is invalid.', 'lease_token_invalid', ['leaseId' => $lease->id]);
        }
        if ($lease->status !== 'active') throw HttpException::conflict('This Skywriter operation lease is not active.', 'lease_inactive', ['leaseId' => $lease->id]);
    }

    /** @param array<string, mixed> $payload */
    private function validateLeaseForCallback(AuthContextDTO $ctx, SkywriterOperationDTO $operation, array $payload): void
    {
        $payloadLeaseId = trim((string) ($payload['leaseId'] ?? ''));
        if ($operation->leaseId === '') {
            if ($payloadLeaseId !== '') throw HttpException::conflict('This Skywriter operation has no active lease.', 'lease_mismatch', ['leaseId' => $payloadLeaseId]);
            return;
        }
        $lease = $this->repo->findLease($ctx->tenant->id, $operation->leaseId);
        if ($lease === null || $payloadLeaseId !== $lease->id) {
            throw HttpException::conflict('The provider callback lease does not match the active operation lease.', 'lease_mismatch', ['leaseId' => $payloadLeaseId]);
        }
        $leaseToken = trim((string) ($payload['leaseToken'] ?? ''));
        if ($leaseToken === '' || !hash_equals($lease->tokenHash, hash('sha256', $leaseToken))) {
            throw HttpException::forbidden('The provider callback lease token is invalid.', 'lease_token_invalid', ['leaseId' => $lease->id]);
        }
        $payloadEpoch = array_key_exists('epoch', $payload) ? (int) $payload['epoch'] : 0;
        if ($payloadEpoch !== $lease->epoch || $lease->epoch !== $operation->epoch) {
            throw HttpException::conflict('The provider callback epoch is stale or does not match the active lease.', 'stale_epoch', [
                'leaseEpoch' => $lease->epoch, 'operationEpoch' => $operation->epoch, 'payloadEpoch' => $payloadEpoch,
            ]);
        }
        $this->assertLeaseUsable($ctx, $lease);
    }

    private function isPlatformSecretAdmin(AuthContextDTO $ctx): bool
    {
        return SkywriterPolicies::platformPermission($ctx, 'app:skywriter:secret.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:secret.manage'));
    }

    private function assertCanReadSecretRefs(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_secret_ref', 'read', ['id' => 'secret_refs', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to view Skywriter secret reference metadata.');
        }
    }

    private function assertCanManageSecretRefs(AuthContextDTO $ctx, string $operation): void
    {
        if (!$this->isPlatformSecretAdmin($ctx) || !$this->authorization->can($ctx, 'skywriter_secret_ref', $operation, ['id' => 'secret_refs', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('Platform secret-reference authority is required to manage Skywriter secret metadata.');
        }
    }

    private function findSecretRefOrFail(AuthContextDTO $ctx, string $id): SkywriterSecretRefDTO
    {
        $ref = $this->repo->findSecretRef($ctx->tenant->id, trim($id));
        if ($ref === null) throw HttpException::notFound('Skywriter secret reference not found.');
        return $ref;
    }

    /** @param array<string, mixed> $errors */
    private function assertNoSecretInput(array $value, array &$errors, int $depth = 0): void
    {
        if ($depth > 6) return;
        foreach ($value as $key => $entry) {
            if (is_string($key) && preg_match('/(secret|token|password|passwd|credential|api[_-]?key|private[_-]?key|plaintext|value|contents?$)/i', $key) === 1) {
                $errors['secretValue'] = 'Secret values are not accepted by Tiny Tickets. Store only non-secret locator metadata in an external secret provider.';
                return;
            }
            if (is_array($entry)) {
                $this->assertNoSecretInput($entry, $errors, $depth + 1);
                if (isset($errors['secretValue'])) return;
            } elseif (is_string($entry) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $entry) === 1) {
                $errors['secretValue'] = 'Secret values are not accepted by Tiny Tickets. Store only non-secret locator metadata in an external secret provider.';
                return;
            }
        }
    }

    /** @param array<string, mixed> $errors @return array<string, mixed> */
    private function validateSecretRefData(array $input, array &$errors): array
    {
        $provider = strtolower(trim((string) ($input['provider'] ?? 'openbao')));
        $purpose = strtolower(trim((string) ($input['purpose'] ?? 'bmc')));
        $scope = strtolower(trim((string) ($input['scope'] ?? 'tenant')));
        $path = trim((string) ($input['path'] ?? ''));
        $key = trim((string) ($input['key'] ?? ''));
        $version = trim((string) ($input['version'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $hostId = trim((string) ($input['hostId'] ?? ''));
        $rotationRaw = $input['rotationPolicyDays'] ?? 0;
        $rotation = is_numeric($rotationRaw) ? (int) $rotationRaw : -1;
        $expiresAt = trim((string) ($input['expiresAt'] ?? ''));
        $lastResolvedAt = trim((string) ($input['lastResolvedAt'] ?? ''));
        $lastRotatedAt = trim((string) ($input['lastRotatedAt'] ?? ''));
        $active = ($input['active'] ?? true) !== false;
        if (!in_array($provider, $this->configIds('secretProviders', ['openbao', 'vault', 'docker_secret', 'kubernetes_secret', 'dev_file']), true)) $errors['provider'] = 'Select a valid external secret provider.';
        if (!in_array($purpose, $this->configIds('secretPurposes', ['bmc', 'site_join', 'mtls_client', 'object_store', 'console_signing', 'provider_api', 'registry', 'backup']), true)) $errors['purpose'] = 'Select a valid secret purpose.';
        if (!in_array($scope, $this->configIds('secretScopes', ['platform', 'site', 'host', 'tenant']), true)) $errors['scope'] = 'Select a valid secret scope.';
        $limits = is_array($this->config()['secretRefLimits'] ?? null) ? $this->config()['secretRefLimits'] : [];
        $maxPath = max(64, min(500, (int) ($limits['maxPathLength'] ?? 255)));
        $maxKey = max(32, min(240, (int) ($limits['maxKeyLength'] ?? 120)));
        if ($path === '' || strlen($path) > $maxPath || preg_match('~^[A-Za-z0-9._:/-]+$~', $path) !== 1 || str_contains($path, '..')) $errors['path'] = 'Enter a non-secret locator path using letters, numbers, ., _, :, / or - (no ".."), up to ' . $maxPath . ' characters.';
        if ($key !== '' && (strlen($key) > $maxKey || preg_match('~^[A-Za-z0-9._:/-]+$~', $key) !== 1 || str_contains($key, '..'))) $errors['key'] = 'Enter a non-secret locator key using safe characters, up to ' . $maxKey . ' characters.';
        if ($version !== '' && (strlen($version) > 60 || preg_match('/^[A-Za-z0-9._-]+$/', $version) !== 1)) $errors['version'] = 'Version must be 60 safe characters or fewer.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        if ($rotation < 0 || $rotation > 3650) $errors['rotationPolicyDays'] = 'Rotation policy must be between 0 and 3650 days.';
        $validTimestamp = static function (string $value): bool {
            if ($value === '') return true;
            $iso = '/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})?)?$/';
            return strlen($value) <= 60 && preg_match($iso, $value) === 1 && strtotime($value) !== false;
        };
        if (!$validTimestamp($expiresAt)) $errors['expiresAt'] = 'Enter a valid ISO expiry timestamp or leave empty.';
        if (!$validTimestamp($lastResolvedAt)) $errors['lastResolvedAt'] = 'Enter a valid ISO resolution timestamp or leave empty.';
        if (!$validTimestamp($lastRotatedAt)) $errors['lastRotatedAt'] = 'Enter a valid ISO rotation timestamp or leave empty.';
        if ($scope === 'platform') {
            if ($siteId !== '' || $hostId !== '') $errors['scope'] = 'Platform-scoped secret references must not target a site or host.';
        } elseif ($scope === 'site') {
            if ($siteId === '' || $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
            if ($hostId !== '') $errors['hostId'] = 'Site-scoped secret references must not target a host.';
        } elseif ($scope === 'host') {
            $host = $hostId !== '' ? $this->repo->findHost($hostId) : null;
            if ($host === null) $errors['hostId'] = 'Choose an existing Skywriter host.';
            else if ($siteId !== '' && $siteId !== $host->siteId) $errors['siteId'] = 'The site does not match the host site.';
            else $siteId = $host->siteId;
        } else {
            if ($siteId !== '' || $hostId !== '') $errors['scope'] = 'Tenant-scoped secret references must not target a site or host.';
        }
        $metadataInput = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        if (array_is_list($metadataInput) && $metadataInput !== []) $errors['metadata'] = 'Metadata must be a key-value object.';
        if (count($metadataInput) > max(1, (int) ($limits['maxMetadataKeys'] ?? 20))) $errors['metadata'] = 'At most ' . max(1, (int) ($limits['maxMetadataKeys'] ?? 20)) . ' metadata entries are allowed.';
        $metadata = $this->sanitizeCallbackData($metadataInput);
        if (strlen((string) json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > max(256, (int) ($limits['maxMetadataBytes'] ?? 2048))) $errors['metadata'] = 'Metadata is too large.';
        return [
            'provider' => $provider, 'purpose' => $purpose, 'scope' => $scope, 'path' => $path, 'key' => $key,
            'version' => $version, 'description' => $description, 'siteId' => $siteId !== '' ? $siteId : null,
            'hostId' => $hostId !== '' ? $hostId : null, 'rotationPolicyDays' => max(0, $rotation),
            'expiresAt' => $expiresAt !== '' ? $expiresAt : null,
            'lastResolvedAt' => $lastResolvedAt !== '' ? $lastResolvedAt : null,
            'lastRotatedAt' => $lastRotatedAt !== '' ? $lastRotatedAt : null,
            'active' => $active, 'metadata' => $metadata,
        ];
    }

    /** @return array<string, mixed> */
    private function secretRefView(AuthContextDTO $ctx, SkywriterSecretRefDTO $ref): array
    {
        $raw = $ref->toArray();
        $status = 'unresolved';
        if (!$ref->active) $status = 'disabled';
        elseif ($ref->expiresAt !== null && $ref->expiresAt !== '' && strtotime($ref->expiresAt) !== false && strtotime($ref->expiresAt) <= time()) $status = 'expired';
        elseif ($ref->lastResolvedAt !== null && $ref->lastResolvedAt !== '') $status = 'resolved';
        $raw['hasValue'] = false;
        $raw['valueStored'] = false;
        $raw['resolutionStatus'] = $status;
        $raw['siteName'] = $ref->siteId !== null ? ($this->repo->findSite($ref->siteId)?->name ?? '') : '';
        $raw['hostName'] = $ref->hostId !== null ? ($this->repo->findHost($ref->hostId)?->name ?? '') : '';
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_secret_ref', ['id' => $ref->id, 'tenantId' => $ctx->tenant->id]);
        if (!$this->isPlatformSecretAdmin($ctx)) {
            unset($raw['path'], $raw['key'], $raw['version'], $raw['metadata'], $raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['path', 'key', 'version', 'metadata', 'createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function secretRefEventPayload(SkywriterSecretRefDTO $ref): array
    {
        return [
            'secretRefId' => $ref->id, 'secretRefName' => $ref->name, 'provider' => $ref->provider,
            'purpose' => $ref->purpose, 'scope' => $ref->scope, 'active' => $ref->active,
            'rotationPolicyDays' => $ref->rotationPolicyDays, 'expiresAt' => $ref->expiresAt ?? '',
        ];
    }

    private function assertCanReadUsage(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_usage', 'read', ['id' => 'usage', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to view Skywriter usage summaries.');
        }
    }

    private function assertCanIngestUsage(AuthContextDTO $ctx): void
    {
        if (!$this->authorization->can($ctx, 'skywriter_usage', 'ingest', ['id' => 'usage', 'tenantId' => $ctx->tenant->id])) {
            throw HttpException::forbidden('You do not have permission to ingest Skywriter usage records.');
        }
    }

    /** @return string[] */
    private function usageMetricIds(): array
    {
        $out = [];
        foreach (($this->config()['metrics'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') $out[] = $row['id'];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function usageMetricMeta(string $metric): array
    {
        foreach (($this->config()['metrics'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $metric) return $row;
        }
        return [];
    }

    /** @return string[] */
    private function usageUnitIds(): array
    {
        $out = [];
        foreach (($this->config()['units'] ?? []) as $unit) {
            if (is_string($unit) && $unit !== '') $out[] = $unit;
        }
        return $out;
    }

    /** @return string[] */
    private function usageResourceTypeIds(): array
    {
        $ids = [];
        $rows = $this->config()['usageResourceTypes'] ?? null;
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') $ids[] = $row['id'];
            }
        }
        if ($ids === []) {
            $ids = array_merge($this->resourceTypeIds(), ['tenant', 'project']);
        }
        return $ids;
    }

    private function usageResourceTypeLabel(string $resourceType): string
    {
        foreach (($this->config()['usageResourceTypes'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $resourceType) return (string) ($row['label'] ?? $resourceType);
        }
        return ucfirst(str_replace('_', ' ', $resourceType));
    }

    /** @return string[] */
    private function usageSourceIds(): array
    {
        $ids = [];
        foreach (($this->config()['usageSources'] ?? []) as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && $row['id'] !== '') $ids[] = $row['id'];
        }
        return $ids !== [] ? $ids : ['provider', 'site', 'manual'];
    }

    /** @return array<string, mixed> */
    private function usageLimits(): array
    {
        $raw = $this->config()['usageLimits'] ?? null;
        return is_array($raw) ? $raw : [];
    }

    private function normalizeUsagePeriodValue(string $raw, bool $endOfDay = false): ?string
    {
        $value = trim($raw);
        if ($value === '') return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $ts = strtotime($value . ' 00:00:00 UTC');
            if ($ts === false || date('Y-m-d', $ts) !== $value) return null;
            return $value . ($endOfDay ? 'T23:59:59.999Z' : 'T00:00:00.000Z');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return null;
        }
        if (strtotime($value) === false) return null;
        return Dates::normalize($value);
    }

    private function containsPrivateKeyMaterial(mixed $value, int $depth = 0): bool
    {
        if ($depth > 6) return false;
        if (is_string($value)) {
            return preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $value) === 1;
        }
        if (is_array($value)) {
            foreach ($value as $entry) {
                if ($this->containsPrivateKeyMaterial($entry, $depth + 1)) return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $errors
     * @return array<string, mixed>
     */
    private function validateUsageRecordInput(AuthContextDTO $ctx, array $raw, array $defaults, int $index, array &$errors): array
    {
        $prefix = 'Usage record at index ' . $index;
        if ($this->containsPrivateKeyMaterial($raw)) {
            $errors['records'] = $prefix . ' contains private-key material; usage records must be secret-free.';
            return [];
        }
        $tenantId = trim((string) ($raw['tenantId'] ?? ''));
        if ($tenantId !== '' && $tenantId !== $ctx->tenant->id) {
            $errors['records'] = $prefix . ' belongs to a different tenant.';
            return [];
        }
        $projectId = trim((string) ($raw['projectId'] ?? ''));
        if ($projectId !== '') {
            if (strlen($projectId) > 80 || preg_match('/^[A-Za-z0-9._:-]+$/', $projectId) !== 1) {
                $errors['records'] = $prefix . ' has an invalid project identifier.';
                return [];
            }
            if ($this->projectExists !== null && !($this->projectExists)($ctx->tenant->id, $projectId)) {
                $errors['records'] = $prefix . ' references a project outside this tenant.';
                return [];
            }
        }
        $siteId = trim((string) ($raw['siteId'] ?? ''));
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) {
            $errors['records'] = $prefix . ' references an unknown Skywriter site.';
            return [];
        }
        $resourceType = strtolower(trim((string) ($raw['resourceType'] ?? 'tenant'))) ?: 'tenant';
        if (!in_array($resourceType, $this->usageResourceTypeIds(), true)) {
            $errors['records'] = $prefix . ' selects an invalid usage resource type.';
            return [];
        }
        $resourceId = trim((string) ($raw['resourceId'] ?? ''));
        if ($resourceId !== '' && (strlen($resourceId) > 160 || preg_match('~^[A-Za-z0-9._:/-]+$~', $resourceId) !== 1 || str_contains($resourceId, '..'))) {
            $errors['records'] = $prefix . ' has an invalid resource identifier.';
            return [];
        }
        if ($resourceId !== '') {
            $siteId = $this->validateUsageResourceReference($ctx, $resourceType, $resourceId, $siteId, $prefix, $errors);
            if ($errors !== []) return [];
        }
        $metric = strtolower(trim((string) ($raw['metric'] ?? '')));
        $metricMeta = $metric !== '' ? $this->usageMetricMeta($metric) : [];
        if ($metric === '' || $metricMeta === [] || !in_array($metric, $this->usageMetricIds(), true)) {
            $errors['records'] = $prefix . ' selects an invalid usage metric.';
            return [];
        }
        $expectedUnit = (string) ($metricMeta['unit'] ?? '');
        if (!in_array($expectedUnit, $this->usageUnitIds(), true)) {
            $errors['records'] = $prefix . ' selects a metric without a configured unit.';
            return [];
        }
        $unit = strtolower(trim((string) ($raw['unit'] ?? $expectedUnit)));
        if ($unit === '') $unit = $expectedUnit;
        if ($unit !== $expectedUnit) {
            $errors['records'] = $prefix . ' unit does not match metric ' . $metric . ' (' . $expectedUnit . ').';
            return [];
        }
        if (!array_key_exists('quantity', $raw) || is_bool($raw['quantity']) || !is_numeric($raw['quantity'])) {
            $errors['records'] = $prefix . ' requires a numeric non-negative quantity.';
            return [];
        }
        $quantity = (float) $raw['quantity'];
        $maxQuantity = (float) ($this->usageLimits()['maxQuantity'] ?? 1000000000);
        if (!is_finite($quantity) || $quantity < 0 || $quantity > $maxQuantity) {
            $errors['records'] = $prefix . ' quantity must be between 0 and ' . rtrim(rtrim(sprintf('%.0f', $maxQuantity), '0'), '.') . '.';
            return [];
        }
        $periodStartRaw = trim((string) ($raw['periodStart'] ?? ($defaults['periodStart'] ?? '')));
        $periodEndRaw = trim((string) ($raw['periodEnd'] ?? ($defaults['periodEnd'] ?? '')));
        $periodStart = $this->normalizeUsagePeriodValue($periodStartRaw, false);
        $periodEnd = $this->normalizeUsagePeriodValue($periodEndRaw, true);
        if ($periodStart === null || $periodEnd === null) {
            $errors['records'] = $prefix . ' requires valid ISO periodStart and periodEnd timestamps.';
            return [];
        }
        if (strtotime($periodEnd) <= strtotime($periodStart)) {
            $errors['records'] = $prefix . ' periodEnd must be after periodStart.';
            return [];
        }
        $maxPeriodDays = max(1, min(3660, (int) ($this->usageLimits()['maxPeriodDays'] ?? 366)));
        if ((strtotime($periodEnd) - strtotime($periodStart)) > ($maxPeriodDays * 86400)) {
            $errors['records'] = $prefix . ' period exceeds the ' . $maxPeriodDays . '-day usage period limit.';
            return [];
        }
        $source = strtolower(trim((string) ($raw['source'] ?? ($defaults['source'] ?? 'provider')))) ?: 'provider';
        if (!in_array($source, $this->usageSourceIds(), true)) {
            $errors['records'] = $prefix . ' selects an invalid usage source.';
            return [];
        }
        $idempotencyKey = trim((string) ($raw['idempotencyKey'] ?? ''));
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 200 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1) {
            $errors['records'] = $prefix . ' requires a single-line idempotencyKey of 200 characters or fewer.';
            return [];
        }
        if (array_key_exists('metadata', $raw) && $raw['metadata'] !== null && !is_array($raw['metadata'])) {
            $errors['records'] = $prefix . ' metadata must be a key-value object.';
            return [];
        }
        $metadataRaw = is_array($raw['metadata'] ?? null) ? $raw['metadata'] : [];
        if (array_is_list($metadataRaw) && $metadataRaw !== []) {
            $errors['records'] = $prefix . ' metadata must be a key-value object.';
            return [];
        }
        $metadata = $this->sanitizeUsageMetadata($this->sanitizeCallbackData($metadataRaw));
        $maxMetadataBytes = max(64, (int) ($this->usageLimits()['maxMetadataBytes'] ?? 2048));
        if (strlen((string) json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > $maxMetadataBytes) {
            $errors['records'] = $prefix . ' metadata is too large.';
            return [];
        }
        $data = [
            'projectId' => $projectId !== '' ? $projectId : null,
            'siteId' => $siteId !== '' ? $siteId : null,
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'metric' => $metric,
            'quantity' => $quantity,
            'unit' => $unit,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'source' => $source,
            'idempotencyKey' => $idempotencyKey,
            'billableCandidate' => ($metricMeta['billableCandidate'] ?? false) === true,
            'metadata' => $metadata,
        ];
        $maxRecordBytes = max(256, (int) ($this->usageLimits()['maxRecordBytes'] ?? 4096));
        if (strlen((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > $maxRecordBytes) {
            $errors['records'] = $prefix . ' exceeds the maximum usage record size.';
            return [];
        }
        return $data;
    }

    /** @param array<string, mixed> $errors */
    private function validateUsageResourceReference(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $siteId, string $prefix, array &$errors): string
    {
        $tenantId = $ctx->tenant->id;
        $siteCheck = static function (?string $resourceSite, string $siteId, string $prefix, array &$errors): string {
            if ($resourceSite === null || $resourceSite === '') return $siteId;
            if ($siteId !== '' && $siteId !== $resourceSite) {
                $errors['records'] = $prefix . ' resource belongs to a different Skywriter site.';
                return $siteId;
            }
            return $resourceSite;
        };
        switch ($resourceType) {
            case 'tenant':
                if ($resourceId !== $tenantId) {
                    $errors['records'] = $prefix . ' resourceId does not match the authenticated tenant.';
                }
                return $siteId;
            case 'project':
                if ($this->projectExists !== null && !($this->projectExists)($tenantId, $resourceId)) {
                    $errors['records'] = $prefix . ' references a project outside this tenant.';
                }
                return $siteId;
            case 'site':
                $site = $this->repo->findSite($resourceId);
                if ($site === null) {
                    $errors['records'] = $prefix . ' references an unknown Skywriter site.';
                    return $siteId;
                }
                if ($siteId !== '' && $siteId !== $resourceId) {
                    $errors['records'] = $prefix . ' resource belongs to a different Skywriter site.';
                    return $siteId;
                }
                return $resourceId;
            case 'host':
                $row = $this->repo->findHost($resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown Skywriter host.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'storage_cluster':
                $row = $this->repo->findStorageCluster($resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown Skywriter storage cluster.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'storage_pool':
                $row = $this->repo->findStoragePool($resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown Skywriter storage pool.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'volume':
                $row = $this->repo->findVolume($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown volume in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'snapshot':
                $row = $this->repo->findSnapshot($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown snapshot in this tenant.'; return $siteId; }
                $volume = $this->repo->findVolume($tenantId, $row->volumeId);
                return $siteCheck($volume?->siteId, $siteId, $prefix, $errors);
            case 'network':
                $row = $this->repo->findNetwork($resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown Skywriter network.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'subnet':
                $row = $this->repo->findSubnet($resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown Skywriter subnet.'; return $siteId; }
                $network = $this->repo->findNetwork($row->networkId);
                return $siteCheck($network?->siteId, $siteId, $prefix, $errors);
            case 'ip_allocation':
                $row = $this->repo->findIpAllocation($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown IP allocation in this tenant.'; return $siteId; }
                $subnet = $this->repo->findSubnet($row->subnetId);
                $network = $subnet !== null ? $this->repo->findNetwork($subnet->networkId) : null;
                return $siteCheck($network?->siteId, $siteId, $prefix, $errors);
            case 'network_acl':
                $row = $this->repo->findNetworkAcl($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown network ACL in this tenant.'; return $siteId; }
                $network = $this->repo->findNetwork($row->networkId);
                return $siteCheck($network?->siteId, $siteId, $prefix, $errors);
            case 'fabric_profile':
                if ($this->repo->findFabricProfile($resourceId) === null) {
                    $errors['records'] = $prefix . ' references an unknown Skywriter fabric profile.';
                }
                return $siteId;
            case 'virtual_machine':
                $row = $this->repo->findVm($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown virtual machine in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'console_session':
                if ($this->repo->findConsoleSession($tenantId, $resourceId) === null) {
                    $errors['records'] = $prefix . ' references an unknown console session in this tenant.';
                }
                return $siteId;
            case 'template':
                $row = $this->repo->findTemplate($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown template in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'iso':
                if ($this->repo->findIso($tenantId, $resourceId) === null) {
                    $errors['records'] = $prefix . ' references an unknown ISO in this tenant.';
                }
                return $siteId;
            case 'vm_spec':
                $row = $this->repo->findVmSpec($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown VM spec in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'vm_pool':
                $row = $this->repo->findVmPool($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown VM pool in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
            case 'quota':
                $row = $this->repo->findQuota($tenantId, $resourceId);
                if ($row === null) { $errors['records'] = $prefix . ' references an unknown quota in this tenant.'; return $siteId; }
                return $siteCheck($row->siteId, $siteId, $prefix, $errors);
        }
        return $siteId;
    }

    /** @param array<string|int, mixed> $value @return array<string|int, mixed> */
    private function sanitizeUsageMetadata(array $value, int $depth = 0): array
    {
        if ($depth > 4) return [];
        $out = [];
        foreach ($value as $key => $entry) {
            if (is_string($key) && preg_match('/(?:^|_)(log|logs|raw|dump|trace|stack|stdout|stderr|output)(?:$|_)/i', $key) === 1) {
                continue;
            }
            if (is_array($entry)) {
                $safe = $this->sanitizeUsageMetadata($entry, $depth + 1);
                if ($safe !== []) $out[$key] = $safe;
            } elseif (is_string($entry) || is_int($entry) || is_float($entry) || is_bool($entry) || $entry === null) {
                $out[$key] = $entry;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function usageRollupView(AuthContextDTO $ctx, SkywriterUsageRollupDTO $rollup): array
    {
        $raw = $rollup->toArray();
        $metricMeta = $this->usageMetricMeta($rollup->metric);
        $display = $this->resourceDisplay($ctx, $rollup->resourceType, $rollup->resourceId, $rollup->siteId ?? '');
        $raw['metricLabel'] = (string) ($metricMeta['label'] ?? $rollup->metric);
        $raw['resourceTypeLabel'] = $this->usageResourceTypeLabel($rollup->resourceType);
        $raw['resourceName'] = $display['resourceName'];
        $raw['siteName'] = $rollup->siteId !== null && $rollup->siteId !== '' ? ($this->repo->findSite($rollup->siteId)?->name ?? '') : $display['siteName'];
        $raw['billableCandidate'] = $rollup->billableCandidate;
        $raw['quantity'] = round($rollup->quantity, 6);
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_usage', ['id' => $rollup->id, 'tenantId' => $ctx->tenant->id]);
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
    private function siteEventPayload(SkywriterSiteDTO $site): array
    {
        return [
            'siteId' => $site->id,
            'siteName' => $site->name,
            'status' => $site->status,
            'location' => $site->location,
            'desiredGeneration' => $site->desiredGeneration,
            'observedGeneration' => $site->observedGeneration,
            'fenced' => $site->fenced,
            'fencingEpoch' => $site->fencingEpoch,
            'fencingReason' => $site->fencingReason ?? '',
        ];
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
        $raw['fencingState'] = $site->fenced ? 'fenced' : 'unfenced';
        $raw['fencingStateLabel'] = $this->labelFor('fencingStates', $raw['fencingState']);
        $raw['fencingReasonLabel'] = $site->fencingReason !== null && $site->fencingReason !== '' ? $this->labelFor('fencingReasons', $site->fencingReason) : '';
        $raw['permissions'] = [
            'canFence' => $this->authorization->can($ctx, 'skywriter_site', 'fence', SkywriterPolicies::siteObject($site->toArray())),
            'canUnfence' => $this->authorization->can($ctx, 'skywriter_site', 'unfence', SkywriterPolicies::siteObject($site->toArray())),
        ];
        $raw['access'] = $access;
        if ($redacted !== []) {
            $raw['redactedFields'] = $redacted;
        }
        return $raw;
    }

    /**
     * Resolve tenant-safe display names for a resource reference. Callers use
     * this for lists, plans, leases, recovery and usage rows so the API
     * consistently exposes human labels alongside stable IDs.
     *
     * @return array{siteId:string,siteName:string,resourceName:string,resourceTypeLabel:string}
     */
    public function resourceDisplay(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $fallbackSiteId = ''): array
    {
        $type = strtolower(trim($resourceType));
        $id = trim($resourceId);
        $tenantId = $ctx->tenant->id;
        $name = '';
        $siteId = '';
        if ($id !== '') {
            switch ($type) {
                case 'site':
                    $row = $this->repo->findSite($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->id ?? $id;
                    break;
                case 'site_cell':
                    $row = $this->repo->findSiteCell($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'site_snapshot':
                    $row = $this->repo->findSiteSnapshot($id);
                    $siteId = $row?->siteId ?? '';
                    $name = $row !== null ? 'Snapshot #' . (string) ($row->generation ?? '') : '';
                    break;
                case 'cluster':
                    $row = $this->repo->findCluster($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'host':
                    $row = $this->repo->findHost($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'host_image':
                    $name = $this->repo->findHostImage($id)?->name ?? '';
                    break;
                case 'host_config':
                    $row = $this->repo->findHostConfig($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'storage_cluster':
                    $row = $this->repo->findStorageCluster($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'storage_pool':
                    $row = $this->repo->findStoragePool($id);
                    $name = $row?->name ?? '';
                    if ($row !== null) {
                        $siteId = $this->repo->findStorageCluster($row->storageClusterId)?->siteId ?? '';
                    }
                    break;
                case 'network':
                    $row = $this->repo->findNetwork($id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'subnet':
                    $row = $this->repo->findSubnet($id);
                    $name = $row?->name ?? '';
                    if ($row !== null) {
                        $siteId = $this->repo->findNetwork($row->networkId)?->siteId ?? '';
                    }
                    break;
                case 'fabric_profile':
                    $name = $this->repo->findFabricProfile($id)?->name ?? '';
                    break;
                case 'volume':
                    $row = $this->repo->findVolume($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'snapshot':
                    $row = $this->repo->findSnapshot($tenantId, $id);
                    $name = $row?->name ?? '';
                    if ($row !== null) {
                        $siteId = $this->repo->findVolume($tenantId, $row->volumeId)?->siteId ?? '';
                    }
                    break;
                case 'quota':
                    $row = $this->repo->findQuota($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'ip_allocation':
                    $row = $this->repo->findIpAllocation($tenantId, $id);
                    $name = $row !== null && $row->label !== '' ? $row->label : (string) ($row?->address ?? '');
                    if ($row !== null) {
                        $networkId = $row->networkId !== '' ? $row->networkId : ($this->repo->findSubnet($row->subnetId)?->networkId ?? '');
                        $siteId = $networkId !== '' ? ($this->repo->findNetwork($networkId)?->siteId ?? '') : '';
                    }
                    break;
                case 'network_acl':
                    $row = $this->repo->findNetworkAcl($tenantId, $id);
                    $name = $row?->name ?? '';
                    if ($row !== null) {
                        $siteId = $this->repo->findNetwork($row->networkId)?->siteId ?? '';
                    }
                    break;
                case 'vm_spec':
                    $row = $this->repo->findVmSpec($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'vm_pool':
                    $row = $this->repo->findVmPool($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = (string) ($row?->siteId ?? '');
                    break;
                case 'virtual_machine':
                    $row = $this->repo->findVm($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'template':
                    $row = $this->repo->findTemplate($tenantId, $id);
                    $name = $row?->name ?? '';
                    $siteId = $row?->siteId ?? '';
                    break;
                case 'iso':
                    $name = $this->repo->findIso($tenantId, $id)?->name ?? '';
                    break;
                case 'console_session':
                    $session = $this->repo->findConsoleSession($tenantId, $id);
                    if ($session !== null) {
                        $vm = $this->repo->findVm($tenantId, $session->vmId);
                        $name = $vm !== null
                            ? $vm->name . ' (' . ucfirst($session->protocol) . ')'
                            : ucfirst($session->protocol);
                        $siteId = $session->siteId;
                    }
                    break;
                case 'identity':
                    $credential = $this->repo->findIdentityCredential($id);
                    if ($credential !== null) {
                        $name = $credential->subject !== '' ? $credential->subject : $credential->targetId;
                        $siteId = $credential->siteId;
                    }
                    break;
                case 'console_gateway':
                    $name = 'Console gateway';
                    break;
                case 'tenant':
                    if ($id === $tenantId) {
                        $name = (string) ($ctx->tenant->name ?? '');
                    }
                    break;
                case 'project':
                case 'secret_ref':
                    if ($type === 'secret_ref') {
                        $name = $this->repo->findSecretRef($tenantId, $id)?->name ?? '';
                    }
                    break;
            }
        }
        if ($siteId === '') {
            $siteId = trim($fallbackSiteId);
        }
        $siteName = $siteId !== '' ? ($this->repo->findSite($siteId)?->name ?? '') : '';
        return [
            'siteId' => $siteId,
            'siteName' => $siteName,
            'resourceName' => $name !== '' ? $name : $id,
            'resourceTypeLabel' => $this->resourceTypeLabel($type),
        ];
    }

    private function resourceTypeLabel(string $type): string
    {
        if ($type === '') {
            return '';
        }
        $label = $this->labelFor('resourceTypes', $type);
        if ($label !== $type) {
            return $label;
        }
        foreach (($this->config()['usageResourceTypes'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $type) {
                return (string) ($row['label'] ?? $type);
            }
        }
        return ucfirst(str_replace('_', ' ', $type));
    }

    /** @return array<string, mixed> */
    private function operationView(AuthContextDTO $ctx, SkywriterOperationDTO $operation): array
    {
        $raw = $operation->toArray();
        $raw['typeLabel'] = $this->labelFor('operationTypes', $operation->type);
        $raw['statusLabel'] = $this->labelFor('operationStatuses', $operation->status);
        $display = $this->resourceDisplay($ctx, $operation->resourceType, $operation->resourceId, $operation->siteId);
        $raw['siteName'] = $operation->siteId !== '' ? ($this->repo->findSite($operation->siteId)?->name ?? '') : $display['siteName'];
        if ($raw['siteName'] === '') {
            $raw['siteName'] = $display['siteName'];
        }
        $raw['resourceTypeLabel'] = $display['resourceTypeLabel'];
        $raw['resourceName'] = $display['resourceName'];
        if ($operation->approvalId !== '' && $this->approvals !== null) {
            try {
                $detail = $this->approvals->show($ctx, $operation->approvalId);
                $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
                if ($approval !== []) {
                    $raw['approvalTitle'] = (string) ($approval['title'] ?? '');
                    $raw['approvalChainName'] = (string) ($approval['chainName'] ?? '');
                    $raw['approvalStatus'] = (string) ($approval['status'] ?? '');
                }
            } catch (\Throwable) {
            }
        }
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
            'approvalId' => $operation->approvalId,
            'leaseId' => $operation->leaseId,
            'epoch' => $operation->epoch,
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
