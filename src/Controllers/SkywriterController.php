<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SkywriterControlPlaneService;
use TinyTickets\Services\SkywriterPlanService;
use TinyTickets\Services\SkywriterRecoveryService;
use TinyTickets\Services\SkywriterObservabilityService;
use TinyTickets\Services\SkywriterService;
use TinyTickets\Services\SkywriterHealingService;
use TinyTickets\Services\SkywriterIdentityService;
use TinyTickets\Services\SkywriterBillingService;
use TinyTickets\Services\SkywriterCmdbCorrelationService;
use TinyTickets\Services\SkywriterSiteCellService;
use TinyTickets\Services\SkywriterUpgradeService;

/** Skywriter app API facade (thin HTTP layer over SkywriterService). */
final class SkywriterController
{
    public function __construct(
        private readonly SkywriterService $skywriter,
        private readonly AuthService $auth,
        private readonly ?SkywriterPlanService $plans = null,
        private readonly ?SkywriterSiteCellService $siteCells = null,
        private readonly ?SkywriterControlPlaneService $controlPlane = null,
        private readonly ?SkywriterHealingService $healing = null,
        private readonly ?SkywriterUpgradeService $upgrades = null,
        private readonly ?SkywriterRecoveryService $recovery = null,
        private readonly ?SkywriterObservabilityService $observability = null,
        private readonly ?SkywriterIdentityService $identity = null,
        private readonly ?SkywriterBillingService $billing = null,
        private readonly ?SkywriterCmdbCorrelationService $cmdb = null,
    ) {
    }

    private function billingService(): SkywriterBillingService
    {
        if ($this->billing === null) throw new \TinyTickets\Core\HttpException(503, 'billing_service_unavailable', 'Skywriter billing is not available.');
        return $this->billing;
    }

    private function cmdbService(): SkywriterCmdbCorrelationService
    {
        if ($this->cmdb === null) throw new \TinyTickets\Core\HttpException(503, 'cmdb_service_unavailable', 'Skywriter CMDB correlation is not available.');
        return $this->cmdb;
    }

    private function identityService(): SkywriterIdentityService
    {
        if ($this->identity === null) throw new \TinyTickets\Core\HttpException(503, 'identity_service_unavailable', 'Skywriter enrollment and identity metadata is not available.');
        return $this->identity;
    }

    private function healingService(): SkywriterHealingService
    {
        if ($this->healing === null) throw new \TinyTickets\Core\HttpException(503, 'healing_service_unavailable', 'Skywriter self-healing orchestration is not available.');
        return $this->healing;
    }

    private function observabilityService(): SkywriterObservabilityService
    {
        if ($this->observability === null) throw new \TinyTickets\Core\HttpException(503, 'observability_service_unavailable', 'Skywriter observability is not available.');
        return $this->observability;
    }

    private function recoveryService(): SkywriterRecoveryService
    {
        if ($this->recovery === null) throw new \TinyTickets\Core\HttpException(503, 'recovery_service_unavailable', 'Skywriter recovery orchestration is not available.');
        return $this->recovery;
    }

    private function upgradeService(): SkywriterUpgradeService
    {
        if ($this->upgrades === null) throw new \TinyTickets\Core\HttpException(503, 'upgrade_service_unavailable', 'Skywriter rollout orchestration is not available.');
        return $this->upgrades;
    }

    private function controlPlaneService(): SkywriterControlPlaneService
    {
        if ($this->controlPlane === null) {
            throw new \TinyTickets\Core\HttpException(503, 'control_plane_service_unavailable', 'Skywriter control-plane HA orchestration is not available.');
        }
        return $this->controlPlane;
    }

    public function controlPlane(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->controlPlaneService()->status($ctx, $this->query($request, ['refresh', 'simulate']))]);
    }

    public function refreshControlPlane(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->controlPlaneService()->refresh($ctx, $request->json())]);
    }

    public function failoverControlPlane(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->controlPlaneService()->failover($ctx, $request->json())]);
    }

    public function fenceControlPlane(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->controlPlaneService()->fence($ctx, $request->json())]);
    }

    public function unfenceControlPlane(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->controlPlaneService()->unfence($ctx, $request->json())]);
    }

    public function fenceSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->fenceSite($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function unfenceSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->unfenceSite($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function fenceHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->fenceHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function unfenceHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->unfenceHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    private function planService(): SkywriterPlanService
    {
        $plans = $this->plans ?? $this->skywriter->planService();
        if ($plans === null) {
            throw new \TinyTickets\Core\HttpException(503, 'plan_service_unavailable', 'Skywriter plan orchestration is not available.');
        }
        return $plans;
    }

    private function siteCellService(): SkywriterSiteCellService
    {
        if ($this->siteCells === null) {
            throw new \TinyTickets\Core\HttpException(503, 'site_cell_service_unavailable', 'Skywriter site-cell orchestration is not available.');
        }
        return $this->siteCells;
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->overview($ctx)]);
    }

    public function sites(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listSites($ctx, $this->query($request, ['search', 'q', 'status']))]);
    }

    public function createSite(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createSite($ctx, $request->json())], 201);
    }

    public function showSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showSite($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateSite($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteSite($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function siteSnapshots(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->listSiteSnapshots($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function createSiteSnapshot(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->createSiteSnapshot($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function showSiteSnapshot(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->showSiteSnapshot($ctx, (string) ($params['id'] ?? ''), (string) ($params['snapshotId'] ?? ''))]);
    }

    public function verifySiteSnapshot(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->verifySiteSnapshot($ctx, (string) ($params['id'] ?? ''), (string) ($params['snapshotId'] ?? ''), $request->json())]);
    }

    public function siteCells(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->listSiteCells($ctx, $this->query($request, ['siteId', 'status', 'role', 'search', 'q']))]);
    }

    public function createSiteCell(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->createSiteCell($ctx, $request->json())], 201);
    }

    public function showSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->showSiteCell($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->updateSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function enrollSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->enrollSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function rotateSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->rotateSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function revokeSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->revokeSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function heartbeatSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->heartbeatSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function refreshSiteCellStatus(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->refreshSiteCellStatus($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function syncSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->syncSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function relayAckSiteCell(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->siteCellService()->relayAckSiteCell($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function clusters(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listClusters($ctx, $this->query($request, ['search', 'q', 'status', 'siteId']))]);
    }

    public function createCluster(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createCluster($ctx, $request->json())], 201);
    }

    public function showCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateCluster($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function hosts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHosts($ctx, $this->query($request, ['search', 'q', 'siteId', 'clusterId', 'state', 'observedState', 'ila']))]);
    }

    public function createHost(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHost($ctx, $request->json())], 201);
    }

    public function showHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHost($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHost($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function drainHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->drainHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function evacuateHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->evacuateHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function resumeHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->resumeHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function replaceHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->replaceHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function migrateVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->migrateVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function evacuateVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->evacuateVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function rebalanceCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->clusterRebalance($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function transitionHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->transitionHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function enrollHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->enrollHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function reimageHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->reimageHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function resolveHostIla(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->requestIlaResolution($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function retireHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->retireHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function hostImages(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHostImages($ctx, $this->query($request, ['search', 'q', 'format', 'active']))]);
    }

    public function createHostImage(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHostImage($ctx, $request->json())], 201);
    }

    public function showHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHostImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHostImage($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHostImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function hostConfigs(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHostConfigs($ctx, $this->query($request, ['search', 'q', 'siteId', 'clusterId', 'hostId']))]);
    }

    public function createHostConfig(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHostConfig($ctx, $request->json())], 201);
    }

    public function showHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHostConfig($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHostConfig($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHostConfig($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function storageClusters(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listStorageClusters($ctx, $this->query($request, ['search', 'q', 'siteId', 'status', 'backend']))]);
    }

    public function createStorageCluster(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createStorageCluster($ctx, $request->json())], 201);
    }

    public function showStorageCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showStorageCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateStorageCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateStorageCluster($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteStorageCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteStorageCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function storagePools(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listStoragePools($ctx, $this->query($request, ['search', 'q', 'storageClusterId', 'status', 'deviceClass']))]);
    }

    public function createStoragePool(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createStoragePool($ctx, $request->json())], 201);
    }

    public function showStoragePool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showStoragePool($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateStoragePool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateStoragePool($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteStoragePool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteStoragePool($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function fabricProfiles(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listFabricProfiles($ctx, $this->query($request, ['search', 'q', 'provider', 'status']))]);
    }

    public function createFabricProfile(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createFabricProfile($ctx, $request->json())], 201);
    }

    public function showFabricProfile(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showFabricProfile($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateFabricProfile(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateFabricProfile($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteFabricProfile(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteFabricProfile($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function networks(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listNetworks($ctx, $this->query($request, ['search', 'q', 'siteId', 'status', 'fabricProfileId', 'vlan']))]);
    }

    public function createNetwork(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createNetwork($ctx, $request->json())], 201);
    }

    public function showNetwork(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showNetwork($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateNetwork(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateNetwork($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteNetwork(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteNetwork($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function subnets(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listSubnets($ctx, $this->query($request, ['search', 'q', 'networkId', 'siteId', 'status']))]);
    }

    public function createSubnet(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createSubnet($ctx, $request->json())], 201);
    }

    public function showSubnet(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showSubnet($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateSubnet(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateSubnet($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteSubnet(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteSubnet($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function volumes(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listVolumes($ctx, $this->query($request, ['search', 'q', 'storagePoolId', 'siteId', 'status']))]);
    }

    public function createVolume(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createVolume($ctx, $request->json())], 201);
    }

    public function showVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showVolume($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateVolume($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteVolume($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function cloneVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->cloneVolume($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function snapshots(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listSnapshots($ctx, $this->query($request, ['search', 'q', 'volumeId', 'status']))]);
    }

    public function createSnapshot(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createSnapshot($ctx, $request->json())], 201);
    }

    public function showSnapshot(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showSnapshot($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function deleteSnapshot(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteSnapshot($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function quotas(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listQuotas($ctx, $this->query($request, ['search', 'q', 'resourceType', 'status', 'siteId']))]);
    }

    public function createQuota(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createQuota($ctx, $request->json())], 201);
    }

    public function showQuota(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showQuota($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateQuota(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateQuota($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteQuota(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteQuota($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function evaluateQuota(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->evaluateQuota($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function ipAllocations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listIpAllocations($ctx, $this->query($request, ['search', 'q', 'subnetId', 'networkId', 'status']))]);
    }

    public function allocateIp(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->allocateIp($ctx, $request->json())], 201);
    }

    public function showIpAllocation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showIpAllocation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function releaseIp(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->releaseIp($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteIpAllocation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteIpAllocation($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function networkAcls(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listNetworkAcls($ctx, $this->query($request, ['search', 'q', 'networkId', 'direction', 'action', 'protocol', 'enabled']))]);
    }

    public function createNetworkAcl(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createNetworkAcl($ctx, $request->json())], 201);
    }

    public function showNetworkAcl(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showNetworkAcl($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateNetworkAcl(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateNetworkAcl($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteNetworkAcl(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteNetworkAcl($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function vmSpecs(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listVmSpecs($ctx, $this->query($request, ['search', 'q', 'siteId']))]);
    }

    public function createVmSpec(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createVmSpec($ctx, $request->json())], 201);
    }

    public function showVmSpec(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showVmSpec($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateVmSpec(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateVmSpec($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteVmSpec(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteVmSpec($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function vmPools(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listVmPools($ctx, $this->query($request, ['search', 'q', 'siteId', 'status']))]);
    }

    public function createVmPool(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createVmPool($ctx, $request->json())], 201);
    }

    public function showVmPool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showVmPool($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateVmPool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateVmPool($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteVmPool(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteVmPool($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function isos(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listIsos($ctx, $this->query($request, ['search', 'q']))]);
    }

    public function createIso(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createIso($ctx, $request->json())], 201);
    }

    public function showIso(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showIso($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateIso(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateIso($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteIso(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteIso($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function guestImages(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listGuestImages($ctx, $this->query($request, ['search', 'q', 'scope', 'distro', 'format', 'architecture', 'status', 'active']))]);
    }

    public function createGuestImage(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createGuestImage($ctx, $request->json())], 201);
    }

    public function showGuestImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showGuestImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateGuestImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateGuestImage($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteGuestImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteGuestImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function previewCloudInit(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->previewCloudInitSeed($ctx, $request->json())]);
    }

    public function templates(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listTemplates($ctx, $this->query($request, ['search', 'q', 'status']))]);
    }

    public function createTemplate(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createTemplate($ctx, $request->json())], 201);
    }

    public function showTemplate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showTemplate($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateTemplate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateTemplate($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteTemplate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteTemplate($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function cloneVmFromTemplate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->cloneVmFromTemplate($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function convertVmToTemplate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->convertVmToTemplate($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function vms(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listVms($ctx, $this->query($request, ['search', 'q', 'siteId', 'vmPoolId', 'state', 'observedState']))]);
    }

    public function createVm(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createVm($ctx, $request->json())], 201);
    }

    public function showVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showVm($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function startVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->startVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function stopVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->stopVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function restartVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->restartVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function cloneVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->cloneVm($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function snapshotVm(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->snapshotVm($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function requestConsole(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->requestConsole($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function attachVmVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->attachVmVolume($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function detachVmVolume(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->detachVmVolume($ctx, (string) ($params['id'] ?? ''), ['volumeId' => (string) ($params['volumeId'] ?? '')])]);
    }

    public function attachVmNetwork(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->attachVmNetwork($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function detachVmNetwork(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->detachVmNetwork($ctx, (string) ($params['id'] ?? ''), ['networkId' => (string) ($params['networkId'] ?? '')])]);
    }

    public function consoleSessions(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listConsoleSessions($ctx, $this->query($request, ['vmId', 'status']))]);
    }

    public function showConsoleSession(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showConsoleSession($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function startConsoleSession(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->startConsoleSession($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function endConsoleSession(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->endConsoleSession($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function decideOperationApproval(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->decideOperationApproval($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function leases(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listLeases($ctx, $this->query($request, ['operationId', 'siteId', 'status']))]);
    }

    public function showLease(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showLease($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function acquireLease(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->acquireLease($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function renewLease(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->renewLease($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function releaseLease(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->releaseLease($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function secretRefs(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listSecretRefs($ctx, $this->query($request, ['search', 'q', 'provider', 'purpose', 'scope', 'active']))]);
    }

    public function createSecretRef(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createSecretRef($ctx, $request->json())], 201);
    }

    public function showSecretRef(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showSecretRef($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateSecretRef(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateSecretRef($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deactivateSecretRef(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deactivateSecretRef($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function usage(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listUsage($ctx, $this->query($request, [
            'search', 'q', 'projectId', 'siteId', 'resourceType', 'resourceId', 'metric', 'source',
            'periodStart', 'periodEnd', 'from', 'to', 'limit', 'offset', 'page',
        ]))]);
    }

    public function showUsageRollup(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showUsageRollup($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function operations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listOperations($ctx, $this->query($request, ['siteId', 'status', 'type']))]);
    }

    public function createOperation(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createOperation($ctx, $request->json())], 201);
    }

    public function showOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showOperation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function cancelOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->cancelOperation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function retryOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->retryOperation($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function plans(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->listPlans($ctx, $this->query($request, ['status', 'type', 'siteId', 'search', 'q']))]);
    }

    public function createPlan(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->createPlan($ctx, $request->json())], 201);
    }

    public function previewPlan(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->previewPlan($ctx, $request->json())]);
    }

    public function showPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->showPlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function decidePlanApproval(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->decidePlanApproval($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function pausePlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->pausePlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function resumePlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->resumePlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function cancelPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->cancelPlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function retryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->retryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function rollbackPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->planService()->rollbackPlan($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function healingStatus(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->status($ctx)]);
    }

    public function healingKillSwitch(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->setKillSwitch($ctx, $request->json())]);
    }

    public function healingPolicies(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->listPolicies($ctx, $this->query($request, ['scope', 'mode', 'search', 'q']))]);
    }

    public function createHealingPolicy(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->createPolicy($ctx, $request->json())], 201);
    }

    public function showHealingPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->showPolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHealingPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->updatePolicy($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHealingPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->deletePolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function pauseHealingPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->pausePolicy($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function resumeHealingPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->resumePolicy($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function evaluateHealing(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->evaluate($ctx, $request->json())]);
    }

    public function healingActions(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->listActions($ctx, $this->query($request, ['policyId', 'status', 'resourceType', 'resourceId', 'trigger', 'search', 'q', 'limit', 'offset']))]);
    }

    public function showHealingAction(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->healingService()->showAction($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function alertRules(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->listAlertRules($ctx, $this->query($request, ['scope', 'metric', 'search', 'q']))]);
    }

    public function createAlertRule(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->createAlertRule($ctx, $request->json())], 201);
    }

    public function showAlertRule(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->showAlertRule($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateAlertRule(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->updateAlertRule($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteAlertRule(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->deleteAlertRule($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function alerts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->listAlerts($ctx, $this->query($request, ['status', 'severity', 'metric', 'ruleId', 'siteId', 'search', 'q']))]);
    }

    public function showAlert(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->showAlert($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function acknowledgeAlert(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->acknowledgeAlert($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function resolveAlert(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->resolveAlert($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function suppressAlert(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->suppressAlert($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function health(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->health($ctx)]);
    }

    public function evaluateHealth(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->evaluate($ctx, $request->json())]);
    }

    public function scanHealth(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->observabilityService()->queueHealthScan($ctx, $request->json())], 202);
    }

    public function backupPolicies(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->listBackupPolicies($ctx, $this->query($request, ['scope', 'search', 'q']))]);
    }

    public function createBackupPolicy(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->createBackupPolicy($ctx, $request->json())], 201);
    }

    public function showBackupPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->showBackupPolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateBackupPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->updateBackupPolicy($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteBackupPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->deleteBackupPolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function runBackupPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->runBackupPolicy($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function replicationPolicies(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->listReplicationPolicies($ctx, $this->query($request, ['scope', 'status', 'search', 'q']))]);
    }

    public function createReplicationPolicy(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->createReplicationPolicy($ctx, $request->json())], 201);
    }

    public function showReplicationPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->showReplicationPolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateReplicationPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->updateReplicationPolicy($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteReplicationPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->deleteReplicationPolicy($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function syncReplicationPolicy(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->syncReplicationPolicy($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function restorePoints(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->listRestorePoints($ctx, $this->query($request, ['status', 'verificationStatus', 'backupPolicyId', 'search', 'q']))]);
    }

    public function showRestorePoint(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->showRestorePoint($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function deleteRestorePoint(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->deleteRestorePoint($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function verifyRestorePoint(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->verifyRestorePoint($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function recoveryPlans(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->listRecoveryPlans($ctx, $this->query($request, ['scope', 'planType', 'status', 'search', 'q']))]);
    }

    public function createRecoveryPlan(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->createRecoveryPlan($ctx, $request->json())], 201);
    }

    public function showRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->showRecoveryPlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->updateRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->deleteRecoveryPlan($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function drillRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->drillRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function failoverRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->failoverRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function failbackRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->failbackRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function executeRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->executeRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function approveRecoveryPlan(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->approveRecoveryPlan($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function recoveryRuns(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->listRecoveryRuns($ctx, $this->query($request, ['kind', 'status', 'recoveryPlanId', 'restorePointId', 'search', 'q']))]);
    }

    public function showRecoveryRun(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->recoveryService()->showRecoveryRun($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function rollouts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->listRollouts($ctx, $this->query($request, ['status', 'strategy', 'search', 'q']))]);
    }

    public function showRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->showRollout($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function createImageRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->createImageRollout($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function createConfigRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->createConfigRollout($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function previewImageRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->previewImageRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function previewConfigRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->previewConfigRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function pauseRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->pauseRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function resumeRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->resumeRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function approveRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->approveRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function abortRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->abortRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function rollbackRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->rollbackRollout($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteRollout(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->upgradeService()->deleteRollout($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function observations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listObservations($ctx, $this->query($request, ['siteId', 'resourceType', 'resourceId', 'operationId', 'state']))]);
    }

    public function showObservation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showObservation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function auditLog(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->auditLog($ctx, $this->query($request, ['search', 'q', 'action', 'limit']))]);
    }

    public function providerHealth(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->providerHealth($ctx)]);
    }

    public function providerCapabilities(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->providerCapabilities($ctx)]);
    }

    public function enrollments(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->listEnrollments($ctx, $this->query($request, ['status', 'targetType', 'siteId', 'search', 'q']))]);
    }

    public function createEnrollment(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->issueEnrollment($ctx, $request->json())], 201);
    }

    public function showEnrollment(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->showEnrollment($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function claimEnrollment(Request $request, array $params = []): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->claimEnrollment($ctx, $request->json(), (string) ($params['id'] ?? ''))]);
    }

    public function rotateEnrollment(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->rotateEnrollment($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function revokeEnrollment(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->revokeEnrollment($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteEnrollment(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->deleteEnrollment($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function identityCredentials(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->listIdentityCredentials($ctx, $this->query($request, ['targetType', 'status', 'siteId', 'search', 'q']))]);
    }

    public function showIdentityCredential(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->showIdentityCredential($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function rotateSiteCellCredential(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->rotateSiteCellCredential($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function revokeSiteCellCredential(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->revokeSiteCellCredential($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function rotateHostCredential(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->rotateHostCredential($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function revokeHostCredential(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->revokeHostCredential($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function consoleSigningKey(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->consoleSigningKey($ctx)]);
    }

    public function rotateConsoleSigningKey(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->rotateConsoleSigningKey($ctx, $request->json())]);
    }

    public function revokeConsoleSigningKey(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->revokeConsoleSigningKey($ctx, $request->json())]);
    }

    public function productionReadiness(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->identityService()->productionReadiness($ctx)]);
    }

    public function rateCards(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->listRateCards($ctx, $this->query($request, ['scope', 'scopeId', 'metric', 'resourceClass', 'approvalState', 'active', 'search', 'q']))]);
    }

    public function createRateCard(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->createRateCard($ctx, $request->json())], 201);
    }

    public function showRateCard(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->showRateCard($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateRateCard(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->updateRateCard($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteRateCard(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->deleteRateCard($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function decideRateCardApproval(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->decideRateCardApproval($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function billingAccounts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->listBillingAccounts($ctx, $this->query($request, ['status', 'currency', 'search', 'q']))]);
    }

    public function createBillingAccount(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->createBillingAccount($ctx, $request->json())], 201);
    }

    public function showBillingAccount(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->showBillingAccount($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateBillingAccount(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->updateBillingAccount($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteBillingAccount(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->deleteBillingAccount($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function invoiceDrafts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->listInvoiceDrafts($ctx, $this->query($request, ['status', 'billingAccountId', 'search', 'q']))]);
    }

    public function createInvoiceDraft(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->createInvoiceDraft($ctx, $request->json())], 201);
    }

    public function showInvoiceDraft(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->showInvoiceDraft($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function decideInvoiceApproval(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->decideInvoiceApproval($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function exportInvoiceDraft(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->exportInvoiceDraft($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function voidInvoiceDraft(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->voidInvoiceDraft($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function billingShowback(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->billingService()->showbackReport($ctx, $this->query($request, ['format', 'periodStart', 'periodEnd', 'projectId', 'siteId', 'metric', 'resourceClass', 'teamId', 'team', 'serviceId', 'service', 'ciId', 'costCenter', 'billingAccountId', 'currency', 'groupBy', 'limit', 'offset', 'search', 'q']))]);
    }

    public function cmdbLinks(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->listLinks($ctx, $this->query($request, ['resourceType', 'status', 'search', 'q']))]);
    }

    public function linkHostCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->linkResource($ctx, 'host', (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function unlinkHostCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->unlinkResource($ctx, 'host', (string) ($params['id'] ?? ''))]);
    }

    public function reconcileHostCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->reconcileResource($ctx, 'host', (string) ($params['id'] ?? ''))]);
    }

    public function linkVmCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->linkResource($ctx, 'virtual_machine', (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function unlinkVmCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->unlinkResource($ctx, 'virtual_machine', (string) ($params['id'] ?? ''))]);
    }

    public function reconcileVmCmdb(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->cmdbService()->reconcileResource($ctx, 'virtual_machine', (string) ($params['id'] ?? ''))]);
    }

    public function settings(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->settings($ctx)]);
    }

    public function saveSettings(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->saveSettings($ctx, $request->json())]);
    }

    /**
     * @param string[] $keys
     * @return array<string, mixed>
     */
    private function query(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $request->query($key, null);
            if ($value !== null && is_scalar($value)) {
                $out[$key] = trim((string) $value);
            }
        }
        return $out;
    }
}
