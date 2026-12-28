<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Contracts\UiGatekeepingContributorInterface;
use TinyTickets\Controllers\SkywriterController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\SkywriterPolicies;

/** Built-in Skywriter infrastructure control-plane app module. */
final class SkywriterModule implements ModuleInterface, AuthorizationPolicyContributorInterface, UiGatekeepingContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'skywriter';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SkywriterController($app->skywriterService, $app->auth, $app->skywriterPlanService, $app->skywriterSiteCellService, $app->skywriterControlPlaneService, $app->skywriterHealingService, $app->skywriterUpgradeService, $app->skywriterRecoveryService, $app->skywriterObservabilityService, $app->skywriterIdentityService, $app->skywriterBillingService, $app->skywriterCmdbCorrelationService);
        $router->get('/api/skywriter/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->sites($r));
        $router->post('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->createSite($r));
        $router->get('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->showSite($r, $p));
        $router->patch('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->updateSite($r, $p));
        $router->delete('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->deleteSite($r, $p));
        $router->post('/api/skywriter/sites/{id}/fence', fn (Request $r, array $p) => $controller->fenceSite($r, $p));
        $router->post('/api/skywriter/sites/{id}/unfence', fn (Request $r, array $p) => $controller->unfenceSite($r, $p));
        $router->get('/api/skywriter/sites/{id}/snapshots', fn (Request $r, array $p) => $controller->siteSnapshots($r, $p));
        $router->post('/api/skywriter/sites/{id}/snapshots', fn (Request $r, array $p) => $controller->createSiteSnapshot($r, $p));
        $router->get('/api/skywriter/sites/{id}/snapshots/{snapshotId}', fn (Request $r, array $p) => $controller->showSiteSnapshot($r, $p));
        $router->post('/api/skywriter/sites/{id}/snapshots/{snapshotId}/verify', fn (Request $r, array $p) => $controller->verifySiteSnapshot($r, $p));
        $router->get('/api/skywriter/site-cells', fn (Request $r, array $p = []) => $controller->siteCells($r));
        $router->post('/api/skywriter/site-cells', fn (Request $r, array $p = []) => $controller->createSiteCell($r));
        $router->get('/api/skywriter/site-cells/{id}', fn (Request $r, array $p) => $controller->showSiteCell($r, $p));
        $router->patch('/api/skywriter/site-cells/{id}', fn (Request $r, array $p) => $controller->updateSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/enroll', fn (Request $r, array $p) => $controller->enrollSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/rotate', fn (Request $r, array $p) => $controller->rotateSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/revoke', fn (Request $r, array $p) => $controller->revokeSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/heartbeat', fn (Request $r, array $p) => $controller->heartbeatSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/refresh', fn (Request $r, array $p) => $controller->refreshSiteCellStatus($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/sync', fn (Request $r, array $p) => $controller->syncSiteCell($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/relay-ack', fn (Request $r, array $p) => $controller->relayAckSiteCell($r, $p));
        $router->get('/api/skywriter/clusters', fn (Request $r, array $p = []) => $controller->clusters($r));
        $router->post('/api/skywriter/clusters', fn (Request $r, array $p = []) => $controller->createCluster($r));
        $router->get('/api/skywriter/clusters/{id}', fn (Request $r, array $p) => $controller->showCluster($r, $p));
        $router->patch('/api/skywriter/clusters/{id}', fn (Request $r, array $p) => $controller->updateCluster($r, $p));
        $router->delete('/api/skywriter/clusters/{id}', fn (Request $r, array $p) => $controller->deleteCluster($r, $p));
        $router->get('/api/skywriter/hosts', fn (Request $r, array $p = []) => $controller->hosts($r));
        $router->post('/api/skywriter/hosts', fn (Request $r, array $p = []) => $controller->createHost($r));
        $router->get('/api/skywriter/hosts/{id}', fn (Request $r, array $p) => $controller->showHost($r, $p));
        $router->patch('/api/skywriter/hosts/{id}', fn (Request $r, array $p) => $controller->updateHost($r, $p));
        $router->delete('/api/skywriter/hosts/{id}', fn (Request $r, array $p) => $controller->deleteHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/transition', fn (Request $r, array $p) => $controller->transitionHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/enroll', fn (Request $r, array $p) => $controller->enrollHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/reimage', fn (Request $r, array $p) => $controller->reimageHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/retire', fn (Request $r, array $p) => $controller->retireHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/drain', fn (Request $r, array $p) => $controller->drainHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/evacuate', fn (Request $r, array $p) => $controller->evacuateHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/resume', fn (Request $r, array $p) => $controller->resumeHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/replace', fn (Request $r, array $p) => $controller->replaceHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/fence', fn (Request $r, array $p) => $controller->fenceHost($r, $p));
        $router->post('/api/skywriter/hosts/{id}/unfence', fn (Request $r, array $p) => $controller->unfenceHost($r, $p));
        $router->post('/api/skywriter/clusters/{id}/rebalance', fn (Request $r, array $p) => $controller->rebalanceCluster($r, $p));
        $router->get('/api/skywriter/alert-rules', fn (Request $r) => $controller->alertRules($r));
        $router->post('/api/skywriter/alert-rules', fn (Request $r) => $controller->createAlertRule($r));
        $router->get('/api/skywriter/alert-rules/{id}', fn (Request $r, array $p) => $controller->showAlertRule($r, $p));
        $router->patch('/api/skywriter/alert-rules/{id}', fn (Request $r, array $p) => $controller->updateAlertRule($r, $p));
        $router->delete('/api/skywriter/alert-rules/{id}', fn (Request $r, array $p) => $controller->deleteAlertRule($r, $p));
        $router->get('/api/skywriter/alerts', fn (Request $r) => $controller->alerts($r));
        $router->get('/api/skywriter/alerts/{id}', fn (Request $r, array $p) => $controller->showAlert($r, $p));
        $router->post('/api/skywriter/alerts/{id}/acknowledge', fn (Request $r, array $p) => $controller->acknowledgeAlert($r, $p));
        $router->post('/api/skywriter/alerts/{id}/resolve', fn (Request $r, array $p) => $controller->resolveAlert($r, $p));
        $router->post('/api/skywriter/alerts/{id}/suppress', fn (Request $r, array $p) => $controller->suppressAlert($r, $p));
        $router->get('/api/skywriter/health', fn (Request $r) => $controller->health($r));
        $router->post('/api/skywriter/health/evaluate', fn (Request $r) => $controller->evaluateHealth($r));
        $router->post('/api/skywriter/health/scan', fn (Request $r) => $controller->scanHealth($r));
        $router->get('/api/skywriter/backup-policies', fn (Request $r) => $controller->backupPolicies($r));
        $router->post('/api/skywriter/backup-policies', fn (Request $r) => $controller->createBackupPolicy($r));
        $router->get('/api/skywriter/backup-policies/{id}', fn (Request $r, array $p) => $controller->showBackupPolicy($r, $p));
        $router->patch('/api/skywriter/backup-policies/{id}', fn (Request $r, array $p) => $controller->updateBackupPolicy($r, $p));
        $router->delete('/api/skywriter/backup-policies/{id}', fn (Request $r, array $p) => $controller->deleteBackupPolicy($r, $p));
        $router->post('/api/skywriter/backup-policies/{id}/backup', fn (Request $r, array $p) => $controller->runBackupPolicy($r, $p));
        $router->get('/api/skywriter/replication-policies', fn (Request $r) => $controller->replicationPolicies($r));
        $router->post('/api/skywriter/replication-policies', fn (Request $r) => $controller->createReplicationPolicy($r));
        $router->get('/api/skywriter/replication-policies/{id}', fn (Request $r, array $p) => $controller->showReplicationPolicy($r, $p));
        $router->patch('/api/skywriter/replication-policies/{id}', fn (Request $r, array $p) => $controller->updateReplicationPolicy($r, $p));
        $router->delete('/api/skywriter/replication-policies/{id}', fn (Request $r, array $p) => $controller->deleteReplicationPolicy($r, $p));
        $router->post('/api/skywriter/replication-policies/{id}/sync', fn (Request $r, array $p) => $controller->syncReplicationPolicy($r, $p));
        $router->get('/api/skywriter/restore-points', fn (Request $r) => $controller->restorePoints($r));
        $router->get('/api/skywriter/restore-points/{id}', fn (Request $r, array $p) => $controller->showRestorePoint($r, $p));
        $router->delete('/api/skywriter/restore-points/{id}', fn (Request $r, array $p) => $controller->deleteRestorePoint($r, $p));
        $router->post('/api/skywriter/restore-points/{id}/verify', fn (Request $r, array $p) => $controller->verifyRestorePoint($r, $p));
        $router->get('/api/skywriter/recovery-plans', fn (Request $r) => $controller->recoveryPlans($r));
        $router->post('/api/skywriter/recovery-plans', fn (Request $r) => $controller->createRecoveryPlan($r));
        $router->get('/api/skywriter/recovery-plans/{id}', fn (Request $r, array $p) => $controller->showRecoveryPlan($r, $p));
        $router->patch('/api/skywriter/recovery-plans/{id}', fn (Request $r, array $p) => $controller->updateRecoveryPlan($r, $p));
        $router->delete('/api/skywriter/recovery-plans/{id}', fn (Request $r, array $p) => $controller->deleteRecoveryPlan($r, $p));
        $router->post('/api/skywriter/recovery-plans/{id}/drill', fn (Request $r, array $p) => $controller->drillRecoveryPlan($r, $p));
        $router->post('/api/skywriter/recovery-plans/{id}/failover', fn (Request $r, array $p) => $controller->failoverRecoveryPlan($r, $p));
        $router->post('/api/skywriter/recovery-plans/{id}/failback', fn (Request $r, array $p) => $controller->failbackRecoveryPlan($r, $p));
        $router->post('/api/skywriter/recovery-plans/{id}/execute', fn (Request $r, array $p) => $controller->executeRecoveryPlan($r, $p));
        $router->post('/api/skywriter/recovery-plans/{id}/approve', fn (Request $r, array $p) => $controller->approveRecoveryPlan($r, $p));
        $router->get('/api/skywriter/recovery-runs', fn (Request $r) => $controller->recoveryRuns($r));
        $router->get('/api/skywriter/recovery-runs/{id}', fn (Request $r, array $p) => $controller->showRecoveryRun($r, $p));
        $router->get('/api/skywriter/rollouts', fn (Request $r) => $controller->rollouts($r));
        $router->get('/api/skywriter/rollouts/{id}', fn (Request $r, array $p) => $controller->showRollout($r, $p));
        $router->post('/api/skywriter/rollouts/{id}/pause', fn (Request $r, array $p) => $controller->pauseRollout($r, $p));
        $router->post('/api/skywriter/rollouts/{id}/resume', fn (Request $r, array $p) => $controller->resumeRollout($r, $p));
        $router->post('/api/skywriter/rollouts/{id}/approve', fn (Request $r, array $p) => $controller->approveRollout($r, $p));
        $router->post('/api/skywriter/rollouts/{id}/abort', fn (Request $r, array $p) => $controller->abortRollout($r, $p));
        $router->post('/api/skywriter/rollouts/{id}/rollback', fn (Request $r, array $p) => $controller->rollbackRollout($r, $p));
        $router->delete('/api/skywriter/rollouts/{id}', fn (Request $r, array $p) => $controller->deleteRollout($r, $p));
        $router->post('/api/skywriter/host-images/{id}/rollouts/preview', fn (Request $r, array $p) => $controller->previewImageRollout($r, $p));
        $router->post('/api/skywriter/host-configs/{id}/rollouts/preview', fn (Request $r, array $p) => $controller->previewConfigRollout($r, $p));
        $router->post('/api/skywriter/host-images/{id}/rollouts', fn (Request $r, array $p) => $controller->createImageRollout($r, $p));
        $router->post('/api/skywriter/host-configs/{id}/rollouts', fn (Request $r, array $p) => $controller->createConfigRollout($r, $p));
        $router->get('/api/skywriter/host-images', fn (Request $r, array $p = []) => $controller->hostImages($r));
        $router->post('/api/skywriter/host-images', fn (Request $r, array $p = []) => $controller->createHostImage($r));
        $router->get('/api/skywriter/host-images/{id}', fn (Request $r, array $p) => $controller->showHostImage($r, $p));
        $router->patch('/api/skywriter/host-images/{id}', fn (Request $r, array $p) => $controller->updateHostImage($r, $p));
        $router->delete('/api/skywriter/host-images/{id}', fn (Request $r, array $p) => $controller->deleteHostImage($r, $p));
        $router->get('/api/skywriter/host-configs', fn (Request $r, array $p = []) => $controller->hostConfigs($r));
        $router->post('/api/skywriter/host-configs', fn (Request $r, array $p = []) => $controller->createHostConfig($r));
        $router->get('/api/skywriter/host-configs/{id}', fn (Request $r, array $p) => $controller->showHostConfig($r, $p));
        $router->patch('/api/skywriter/host-configs/{id}', fn (Request $r, array $p) => $controller->updateHostConfig($r, $p));
        $router->delete('/api/skywriter/host-configs/{id}', fn (Request $r, array $p) => $controller->deleteHostConfig($r, $p));
        $router->get('/api/skywriter/storage-clusters', fn (Request $r, array $p = []) => $controller->storageClusters($r));
        $router->post('/api/skywriter/storage-clusters', fn (Request $r, array $p = []) => $controller->createStorageCluster($r));
        $router->get('/api/skywriter/storage-clusters/{id}', fn (Request $r, array $p) => $controller->showStorageCluster($r, $p));
        $router->patch('/api/skywriter/storage-clusters/{id}', fn (Request $r, array $p) => $controller->updateStorageCluster($r, $p));
        $router->delete('/api/skywriter/storage-clusters/{id}', fn (Request $r, array $p) => $controller->deleteStorageCluster($r, $p));
        $router->get('/api/skywriter/storage-pools', fn (Request $r, array $p = []) => $controller->storagePools($r));
        $router->post('/api/skywriter/storage-pools', fn (Request $r, array $p = []) => $controller->createStoragePool($r));
        $router->get('/api/skywriter/storage-pools/{id}', fn (Request $r, array $p) => $controller->showStoragePool($r, $p));
        $router->patch('/api/skywriter/storage-pools/{id}', fn (Request $r, array $p) => $controller->updateStoragePool($r, $p));
        $router->delete('/api/skywriter/storage-pools/{id}', fn (Request $r, array $p) => $controller->deleteStoragePool($r, $p));
        $router->get('/api/skywriter/fabric-profiles', fn (Request $r, array $p = []) => $controller->fabricProfiles($r));
        $router->post('/api/skywriter/fabric-profiles', fn (Request $r, array $p = []) => $controller->createFabricProfile($r));
        $router->get('/api/skywriter/fabric-profiles/{id}', fn (Request $r, array $p) => $controller->showFabricProfile($r, $p));
        $router->patch('/api/skywriter/fabric-profiles/{id}', fn (Request $r, array $p) => $controller->updateFabricProfile($r, $p));
        $router->delete('/api/skywriter/fabric-profiles/{id}', fn (Request $r, array $p) => $controller->deleteFabricProfile($r, $p));
        $router->get('/api/skywriter/networks', fn (Request $r, array $p = []) => $controller->networks($r));
        $router->post('/api/skywriter/networks', fn (Request $r, array $p = []) => $controller->createNetwork($r));
        $router->get('/api/skywriter/networks/{id}', fn (Request $r, array $p) => $controller->showNetwork($r, $p));
        $router->patch('/api/skywriter/networks/{id}', fn (Request $r, array $p) => $controller->updateNetwork($r, $p));
        $router->delete('/api/skywriter/networks/{id}', fn (Request $r, array $p) => $controller->deleteNetwork($r, $p));
        $router->get('/api/skywriter/subnets', fn (Request $r, array $p = []) => $controller->subnets($r));
        $router->post('/api/skywriter/subnets', fn (Request $r, array $p = []) => $controller->createSubnet($r));
        $router->get('/api/skywriter/subnets/{id}', fn (Request $r, array $p) => $controller->showSubnet($r, $p));
        $router->patch('/api/skywriter/subnets/{id}', fn (Request $r, array $p) => $controller->updateSubnet($r, $p));
        $router->delete('/api/skywriter/subnets/{id}', fn (Request $r, array $p) => $controller->deleteSubnet($r, $p));
        $router->get('/api/skywriter/volumes', fn (Request $r, array $p = []) => $controller->volumes($r));
        $router->post('/api/skywriter/volumes', fn (Request $r, array $p = []) => $controller->createVolume($r));
        $router->get('/api/skywriter/volumes/{id}', fn (Request $r, array $p) => $controller->showVolume($r, $p));
        $router->patch('/api/skywriter/volumes/{id}', fn (Request $r, array $p) => $controller->updateVolume($r, $p));
        $router->delete('/api/skywriter/volumes/{id}', fn (Request $r, array $p) => $controller->deleteVolume($r, $p));
        $router->post('/api/skywriter/volumes/{id}/clone', fn (Request $r, array $p) => $controller->cloneVolume($r, $p));
        $router->get('/api/skywriter/snapshots', fn (Request $r, array $p = []) => $controller->snapshots($r));
        $router->post('/api/skywriter/snapshots', fn (Request $r, array $p = []) => $controller->createSnapshot($r));
        $router->get('/api/skywriter/snapshots/{id}', fn (Request $r, array $p) => $controller->showSnapshot($r, $p));
        $router->delete('/api/skywriter/snapshots/{id}', fn (Request $r, array $p) => $controller->deleteSnapshot($r, $p));
        $router->get('/api/skywriter/quotas', fn (Request $r, array $p = []) => $controller->quotas($r));
        $router->post('/api/skywriter/quotas', fn (Request $r, array $p = []) => $controller->createQuota($r));
        $router->get('/api/skywriter/quotas/{id}', fn (Request $r, array $p) => $controller->showQuota($r, $p));
        $router->patch('/api/skywriter/quotas/{id}', fn (Request $r, array $p) => $controller->updateQuota($r, $p));
        $router->delete('/api/skywriter/quotas/{id}', fn (Request $r, array $p) => $controller->deleteQuota($r, $p));
        $router->post('/api/skywriter/quotas/{id}/evaluate', fn (Request $r, array $p) => $controller->evaluateQuota($r, $p));
        $router->get('/api/skywriter/ip-allocations', fn (Request $r, array $p = []) => $controller->ipAllocations($r));
        $router->post('/api/skywriter/ip-allocations', fn (Request $r, array $p = []) => $controller->allocateIp($r));
        $router->get('/api/skywriter/ip-allocations/{id}', fn (Request $r, array $p) => $controller->showIpAllocation($r, $p));
        $router->delete('/api/skywriter/ip-allocations/{id}', fn (Request $r, array $p) => $controller->deleteIpAllocation($r, $p));
        $router->post('/api/skywriter/ip-allocations/{id}/release', fn (Request $r, array $p) => $controller->releaseIp($r, $p));
        $router->get('/api/skywriter/network-acls', fn (Request $r, array $p = []) => $controller->networkAcls($r));
        $router->post('/api/skywriter/network-acls', fn (Request $r, array $p = []) => $controller->createNetworkAcl($r));
        $router->get('/api/skywriter/network-acls/{id}', fn (Request $r, array $p) => $controller->showNetworkAcl($r, $p));
        $router->patch('/api/skywriter/network-acls/{id}', fn (Request $r, array $p) => $controller->updateNetworkAcl($r, $p));
        $router->delete('/api/skywriter/network-acls/{id}', fn (Request $r, array $p = []) => $controller->deleteNetworkAcl($r, $p));
        $router->get('/api/skywriter/vm-specs', fn (Request $r, array $p = []) => $controller->vmSpecs($r));
        $router->post('/api/skywriter/vm-specs', fn (Request $r, array $p = []) => $controller->createVmSpec($r));
        $router->get('/api/skywriter/vm-specs/{id}', fn (Request $r, array $p) => $controller->showVmSpec($r, $p));
        $router->patch('/api/skywriter/vm-specs/{id}', fn (Request $r, array $p) => $controller->updateVmSpec($r, $p));
        $router->delete('/api/skywriter/vm-specs/{id}', fn (Request $r, array $p) => $controller->deleteVmSpec($r, $p));
        $router->get('/api/skywriter/vm-pools', fn (Request $r, array $p = []) => $controller->vmPools($r));
        $router->post('/api/skywriter/vm-pools', fn (Request $r, array $p = []) => $controller->createVmPool($r));
        $router->get('/api/skywriter/vm-pools/{id}', fn (Request $r, array $p) => $controller->showVmPool($r, $p));
        $router->patch('/api/skywriter/vm-pools/{id}', fn (Request $r, array $p) => $controller->updateVmPool($r, $p));
        $router->delete('/api/skywriter/vm-pools/{id}', fn (Request $r, array $p) => $controller->deleteVmPool($r, $p));
        $router->get('/api/skywriter/isos', fn (Request $r, array $p = []) => $controller->isos($r));
        $router->post('/api/skywriter/isos', fn (Request $r, array $p = []) => $controller->createIso($r));
        $router->get('/api/skywriter/isos/{id}', fn (Request $r, array $p) => $controller->showIso($r, $p));
        $router->patch('/api/skywriter/isos/{id}', fn (Request $r, array $p) => $controller->updateIso($r, $p));
        $router->delete('/api/skywriter/isos/{id}', fn (Request $r, array $p) => $controller->deleteIso($r, $p));
        $router->get('/api/skywriter/guest-images', fn (Request $r, array $p = []) => $controller->guestImages($r));
        $router->post('/api/skywriter/guest-images', fn (Request $r, array $p = []) => $controller->createGuestImage($r));
        $router->get('/api/skywriter/guest-images/{id}', fn (Request $r, array $p) => $controller->showGuestImage($r, $p));
        $router->patch('/api/skywriter/guest-images/{id}', fn (Request $r, array $p) => $controller->updateGuestImage($r, $p));
        $router->delete('/api/skywriter/guest-images/{id}', fn (Request $r, array $p) => $controller->deleteGuestImage($r, $p));
        $router->post('/api/skywriter/cloud-init/preview', fn (Request $r, array $p = []) => $controller->previewCloudInit($r));
        $router->get('/api/skywriter/templates', fn (Request $r, array $p = []) => $controller->templates($r));
        $router->post('/api/skywriter/templates', fn (Request $r, array $p = []) => $controller->createTemplate($r));
        $router->get('/api/skywriter/templates/{id}', fn (Request $r, array $p) => $controller->showTemplate($r, $p));
        $router->patch('/api/skywriter/templates/{id}', fn (Request $r, array $p) => $controller->updateTemplate($r, $p));
        $router->delete('/api/skywriter/templates/{id}', fn (Request $r, array $p) => $controller->deleteTemplate($r, $p));
        $router->post('/api/skywriter/templates/{id}/clone', fn (Request $r, array $p) => $controller->cloneVmFromTemplate($r, $p));
        $router->get('/api/skywriter/virtual-machines', fn (Request $r, array $p = []) => $controller->vms($r));
        $router->post('/api/skywriter/virtual-machines', fn (Request $r, array $p = []) => $controller->createVm($r));
        $router->get('/api/skywriter/virtual-machines/{id}', fn (Request $r, array $p) => $controller->showVm($r, $p));
        $router->patch('/api/skywriter/virtual-machines/{id}', fn (Request $r, array $p) => $controller->updateVm($r, $p));
        $router->delete('/api/skywriter/virtual-machines/{id}', fn (Request $r, array $p) => $controller->deleteVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/start', fn (Request $r, array $p) => $controller->startVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/migrate', fn (Request $r, array $p) => $controller->migrateVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/evacuate', fn (Request $r, array $p) => $controller->evacuateVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/stop', fn (Request $r, array $p) => $controller->stopVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/restart', fn (Request $r, array $p) => $controller->restartVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/clone', fn (Request $r, array $p) => $controller->cloneVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/snapshot', fn (Request $r, array $p) => $controller->snapshotVm($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/console', fn (Request $r, array $p) => $controller->requestConsole($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/template', fn (Request $r, array $p) => $controller->convertVmToTemplate($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/volumes', fn (Request $r, array $p) => $controller->attachVmVolume($r, $p));
        $router->delete('/api/skywriter/virtual-machines/{id}/volumes/{volumeId}', fn (Request $r, array $p) => $controller->detachVmVolume($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/networks', fn (Request $r, array $p) => $controller->attachVmNetwork($r, $p));
        $router->delete('/api/skywriter/virtual-machines/{id}/networks/{networkId}', fn (Request $r, array $p) => $controller->detachVmNetwork($r, $p));
        $router->get('/api/skywriter/console-sessions', fn (Request $r, array $p = []) => $controller->consoleSessions($r));
        $router->get('/api/skywriter/console-sessions/{id}', fn (Request $r, array $p) => $controller->showConsoleSession($r, $p));
        $router->post('/api/skywriter/console-sessions/{id}/start', fn (Request $r, array $p) => $controller->startConsoleSession($r, $p));
        $router->post('/api/skywriter/console-sessions/{id}/end', fn (Request $r, array $p) => $controller->endConsoleSession($r, $p));
        $router->post('/api/skywriter/operations/{id}/approval', fn (Request $r, array $p) => $controller->decideOperationApproval($r, $p));
        $router->post('/api/skywriter/operations/{id}/lease', fn (Request $r, array $p) => $controller->acquireLease($r, $p));
        $router->get('/api/skywriter/leases', fn (Request $r, array $p = []) => $controller->leases($r));
        $router->get('/api/skywriter/leases/{id}', fn (Request $r, array $p) => $controller->showLease($r, $p));
        $router->post('/api/skywriter/leases/{id}/renew', fn (Request $r, array $p) => $controller->renewLease($r, $p));
        $router->post('/api/skywriter/leases/{id}/release', fn (Request $r, array $p) => $controller->releaseLease($r, $p));
        $router->get('/api/skywriter/secret-refs', fn (Request $r, array $p = []) => $controller->secretRefs($r));
        $router->post('/api/skywriter/secret-refs', fn (Request $r, array $p = []) => $controller->createSecretRef($r));
        $router->get('/api/skywriter/secret-refs/{id}', fn (Request $r, array $p) => $controller->showSecretRef($r, $p));
        $router->patch('/api/skywriter/secret-refs/{id}', fn (Request $r, array $p) => $controller->updateSecretRef($r, $p));
        $router->delete('/api/skywriter/secret-refs/{id}', fn (Request $r, array $p) => $controller->deactivateSecretRef($r, $p));
        $router->get('/api/skywriter/usage', fn (Request $r, array $p = []) => $controller->usage($r));
        $router->get('/api/skywriter/usage/{id}', fn (Request $r, array $p) => $controller->showUsageRollup($r, $p));
        $router->get('/api/skywriter/rate-cards', fn (Request $r, array $p = []) => $controller->rateCards($r));
        $router->post('/api/skywriter/rate-cards', fn (Request $r, array $p = []) => $controller->createRateCard($r));
        $router->get('/api/skywriter/rate-cards/{id}', fn (Request $r, array $p) => $controller->showRateCard($r, $p));
        $router->patch('/api/skywriter/rate-cards/{id}', fn (Request $r, array $p) => $controller->updateRateCard($r, $p));
        $router->delete('/api/skywriter/rate-cards/{id}', fn (Request $r, array $p) => $controller->deleteRateCard($r, $p));
        $router->post('/api/skywriter/rate-cards/{id}/approval', fn (Request $r, array $p) => $controller->decideRateCardApproval($r, $p));
        $router->get('/api/skywriter/billing-accounts', fn (Request $r, array $p = []) => $controller->billingAccounts($r));
        $router->post('/api/skywriter/billing-accounts', fn (Request $r, array $p = []) => $controller->createBillingAccount($r));
        $router->get('/api/skywriter/billing-accounts/{id}', fn (Request $r, array $p) => $controller->showBillingAccount($r, $p));
        $router->patch('/api/skywriter/billing-accounts/{id}', fn (Request $r, array $p) => $controller->updateBillingAccount($r, $p));
        $router->delete('/api/skywriter/billing-accounts/{id}', fn (Request $r, array $p) => $controller->deleteBillingAccount($r, $p));
        $router->get('/api/skywriter/invoice-drafts', fn (Request $r, array $p = []) => $controller->invoiceDrafts($r));
        $router->post('/api/skywriter/invoice-drafts', fn (Request $r, array $p = []) => $controller->createInvoiceDraft($r));
        $router->get('/api/skywriter/invoice-drafts/{id}', fn (Request $r, array $p) => $controller->showInvoiceDraft($r, $p));
        $router->post('/api/skywriter/invoice-drafts/{id}/approval', fn (Request $r, array $p) => $controller->decideInvoiceApproval($r, $p));
        $router->post('/api/skywriter/invoice-drafts/{id}/export', fn (Request $r, array $p) => $controller->exportInvoiceDraft($r, $p));
        $router->post('/api/skywriter/invoice-drafts/{id}/void', fn (Request $r, array $p) => $controller->voidInvoiceDraft($r, $p));
        $router->get('/api/skywriter/billing/showback', fn (Request $r, array $p = []) => $controller->billingShowback($r));
        $router->get('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->operations($r));
        $router->post('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->createOperation($r));
        $router->get('/api/skywriter/operations/{id}', fn (Request $r, array $p) => $controller->showOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/cancel', fn (Request $r, array $p) => $controller->cancelOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/retry', fn (Request $r, array $p) => $controller->retryOperation($r, $p));
        $router->get('/api/skywriter/plans', fn (Request $r, array $p = []) => $controller->plans($r));
        $router->post('/api/skywriter/plans', fn (Request $r, array $p = []) => $controller->createPlan($r));
        $router->post('/api/skywriter/plans/preview', fn (Request $r, array $p = []) => $controller->previewPlan($r));
        $router->get('/api/skywriter/plans/{id}', fn (Request $r, array $p) => $controller->showPlan($r, $p));
        $router->post('/api/skywriter/plans/{id}/approval', fn (Request $r, array $p) => $controller->decidePlanApproval($r, $p));
        $router->post('/api/skywriter/plans/{id}/pause', fn (Request $r, array $p) => $controller->pausePlan($r, $p));
        $router->post('/api/skywriter/plans/{id}/resume', fn (Request $r, array $p) => $controller->resumePlan($r, $p));
        $router->post('/api/skywriter/plans/{id}/cancel', fn (Request $r, array $p) => $controller->cancelPlan($r, $p));
        $router->post('/api/skywriter/plans/{id}/retry', fn (Request $r, array $p) => $controller->retryPlan($r, $p));
        $router->post('/api/skywriter/plans/{id}/rollback', fn (Request $r, array $p) => $controller->rollbackPlan($r, $p));
        $router->get('/api/skywriter/healing/status', fn (Request $r) => $controller->healingStatus($r));
        $router->post('/api/skywriter/healing/kill-switch', fn (Request $r) => $controller->healingKillSwitch($r));
        $router->post('/api/skywriter/healing/evaluate', fn (Request $r) => $controller->evaluateHealing($r));
        $router->get('/api/skywriter/healing-policies', fn (Request $r) => $controller->healingPolicies($r));
        $router->post('/api/skywriter/healing-policies', fn (Request $r) => $controller->createHealingPolicy($r));
        $router->get('/api/skywriter/healing-policies/{id}', fn (Request $r, array $p) => $controller->showHealingPolicy($r, $p));
        $router->patch('/api/skywriter/healing-policies/{id}', fn (Request $r, array $p) => $controller->updateHealingPolicy($r, $p));
        $router->delete('/api/skywriter/healing-policies/{id}', fn (Request $r, array $p) => $controller->deleteHealingPolicy($r, $p));
        $router->post('/api/skywriter/healing-policies/{id}/pause', fn (Request $r, array $p) => $controller->pauseHealingPolicy($r, $p));
        $router->post('/api/skywriter/healing-policies/{id}/resume', fn (Request $r, array $p) => $controller->resumeHealingPolicy($r, $p));
        $router->get('/api/skywriter/healing-actions', fn (Request $r) => $controller->healingActions($r));
        $router->get('/api/skywriter/healing-actions/{id}', fn (Request $r, array $p) => $controller->showHealingAction($r, $p));
        $router->get('/api/skywriter/observations', fn (Request $r, array $p = []) => $controller->observations($r));
        $router->get('/api/skywriter/observations/{id}', fn (Request $r, array $p) => $controller->showObservation($r, $p));
        $router->get('/api/skywriter/audit-log', fn (Request $r, array $p = []) => $controller->auditLog($r));
        $router->get('/api/skywriter/control-plane', fn (Request $r, array $p = []) => $controller->controlPlane($r));
        $router->post('/api/skywriter/control-plane/refresh', fn (Request $r, array $p = []) => $controller->refreshControlPlane($r));
        $router->post('/api/skywriter/control-plane/failover', fn (Request $r, array $p = []) => $controller->failoverControlPlane($r));
        $router->post('/api/skywriter/control-plane/fence', fn (Request $r, array $p = []) => $controller->fenceControlPlane($r));
        $router->post('/api/skywriter/control-plane/unfence', fn (Request $r, array $p = []) => $controller->unfenceControlPlane($r));
        $router->get('/api/skywriter/provider/health', fn (Request $r, array $p = []) => $controller->providerHealth($r));
        $router->get('/api/skywriter/provider/capabilities', fn (Request $r, array $p = []) => $controller->providerCapabilities($r));
        $router->post('/api/skywriter/provider/observed', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.observed'));
        $router->post('/api/skywriter/provider/operations', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.operations'));
        $router->post('/api/skywriter/provider/plans', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.plans'));
        $router->post('/api/skywriter/provider/usage', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.usage'));
        $router->post('/api/skywriter/provider/heartbeat', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.heartbeat'));
        $router->get('/api/skywriter/enrollments', fn (Request $r) => $controller->enrollments($r));
        $router->post('/api/skywriter/enrollments', fn (Request $r) => $controller->createEnrollment($r));
        $router->post('/api/skywriter/enrollments/claim', fn (Request $r) => $controller->claimEnrollment($r));
        $router->get('/api/skywriter/enrollments/{id}', fn (Request $r, array $p) => $controller->showEnrollment($r, $p));
        $router->post('/api/skywriter/enrollments/{id}/claim', fn (Request $r, array $p) => $controller->claimEnrollment($r, $p));
        $router->post('/api/skywriter/enrollments/{id}/rotate', fn (Request $r, array $p) => $controller->rotateEnrollment($r, $p));
        $router->post('/api/skywriter/enrollments/{id}/revoke', fn (Request $r, array $p) => $controller->revokeEnrollment($r, $p));
        $router->delete('/api/skywriter/enrollments/{id}', fn (Request $r, array $p) => $controller->deleteEnrollment($r, $p));
        $router->get('/api/skywriter/identity-credentials', fn (Request $r) => $controller->identityCredentials($r));
        $router->get('/api/skywriter/identity-credentials/{id}', fn (Request $r, array $p) => $controller->showIdentityCredential($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/rotate-credential', fn (Request $r, array $p) => $controller->rotateSiteCellCredential($r, $p));
        $router->post('/api/skywriter/site-cells/{id}/revoke-credential', fn (Request $r, array $p) => $controller->revokeSiteCellCredential($r, $p));
        $router->post('/api/skywriter/hosts/{id}/rotate-credential', fn (Request $r, array $p) => $controller->rotateHostCredential($r, $p));
        $router->post('/api/skywriter/hosts/{id}/revoke-credential', fn (Request $r, array $p) => $controller->revokeHostCredential($r, $p));
        $router->get('/api/skywriter/console-signing-key', fn (Request $r) => $controller->consoleSigningKey($r));
        $router->post('/api/skywriter/console-signing-key/rotate', fn (Request $r) => $controller->rotateConsoleSigningKey($r));
        $router->post('/api/skywriter/console-signing-key/revoke', fn (Request $r) => $controller->revokeConsoleSigningKey($r));
        $router->get('/api/skywriter/production-readiness', fn (Request $r) => $controller->productionReadiness($r));
        $router->get('/api/skywriter/settings', fn (Request $r, array $p = []) => $controller->settings($r));
        $router->get('/api/skywriter/cmdb-links', fn (Request $r, array $p = []) => $controller->cmdbLinks($r));
        $router->post('/api/skywriter/hosts/{id}/cmdb-link', fn (Request $r, array $p) => $controller->linkHostCmdb($r, $p));
        $router->delete('/api/skywriter/hosts/{id}/cmdb-link', fn (Request $r, array $p) => $controller->unlinkHostCmdb($r, $p));
        $router->post('/api/skywriter/hosts/{id}/cmdb-reconcile', fn (Request $r, array $p) => $controller->reconcileHostCmdb($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/cmdb-link', fn (Request $r, array $p) => $controller->linkVmCmdb($r, $p));
        $router->delete('/api/skywriter/virtual-machines/{id}/cmdb-link', fn (Request $r, array $p) => $controller->unlinkVmCmdb($r, $p));
        $router->post('/api/skywriter/virtual-machines/{id}/cmdb-reconcile', fn (Request $r, array $p) => $controller->reconcileVmCmdb($r, $p));
        $router->patch('/api/skywriter/settings', fn (Request $r, array $p = []) => $controller->saveSettings($r));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['skywriter'] = $app->skywriterService->metadataOptions($ctx);
        $meta['skywriterProviderModes'] = $meta['skywriter']['providerModes'] ?? [];
        $meta['skywriterSites'] = $meta['skywriter']['sites'] ?? [];
        $meta['skywriterClusters'] = $meta['skywriter']['clusters'] ?? [];
        $meta['skywriterHosts'] = $meta['skywriter']['hosts'] ?? [];
        $meta['skywriterHostImages'] = $meta['skywriter']['hostImages'] ?? [];
        $meta['skywriterHostConfigs'] = $meta['skywriter']['hostConfigs'] ?? [];
        $meta['skywriterHostStates'] = $meta['skywriter']['hostStates'] ?? [];
        $meta['skywriterClusterStatuses'] = $meta['skywriter']['clusterStatuses'] ?? [];
        $meta['skywriterHostImageFormats'] = $meta['skywriter']['hostImageFormats'] ?? [];
        $meta['skywriterHostBootModes'] = $meta['skywriter']['hostBootModes'] ?? [];
        $meta['skywriterStorageClusters'] = $meta['skywriter']['storageClusters'] ?? [];
        $meta['skywriterStoragePools'] = $meta['skywriter']['storagePools'] ?? [];
        $meta['skywriterFabricProfiles'] = $meta['skywriter']['fabricProfiles'] ?? [];
        $meta['skywriterNetworks'] = $meta['skywriter']['networks'] ?? [];
        $meta['skywriterSubnets'] = $meta['skywriter']['subnets'] ?? [];
        $meta['skywriterVolumes'] = $meta['skywriter']['volumes'] ?? [];
        $meta['skywriterSnapshots'] = $meta['skywriter']['snapshots'] ?? [];
        $meta['skywriterQuotas'] = $meta['skywriter']['quotas'] ?? [];
        $meta['skywriterIpAllocations'] = $meta['skywriter']['ipAllocations'] ?? [];
        $meta['skywriterNetworkAcls'] = $meta['skywriter']['networkAcls'] ?? [];
        $meta['skywriterStorageBackends'] = $meta['skywriter']['storageBackends'] ?? [];
        $meta['skywriterStorageDeviceClasses'] = $meta['skywriter']['storageDeviceClasses'] ?? [];
        $meta['skywriterStorageStatuses'] = $meta['skywriter']['storageStatuses'] ?? [];
        $meta['skywriterVolumeStatuses'] = $meta['skywriter']['volumeStatuses'] ?? [];
        $meta['skywriterSnapshotStatuses'] = $meta['skywriter']['snapshotStatuses'] ?? [];
        $meta['skywriterQuotaStatuses'] = $meta['skywriter']['quotaStatuses'] ?? [];
        $meta['skywriterQuotaResourceTypes'] = $meta['skywriter']['quotaResourceTypes'] ?? [];
        $meta['skywriterNetworkStatuses'] = $meta['skywriter']['networkStatuses'] ?? [];
        $meta['skywriterFabricProviders'] = $meta['skywriter']['fabricProviders'] ?? [];
        $meta['skywriterAclDirections'] = $meta['skywriter']['aclDirections'] ?? [];
        $meta['skywriterAclActions'] = $meta['skywriter']['aclActions'] ?? [];
        $meta['skywriterAclProtocols'] = $meta['skywriter']['aclProtocols'] ?? [];
        $meta['skywriterIpAllocationStatuses'] = $meta['skywriter']['ipAllocationStatuses'] ?? [];
        $meta['skywriterVmSpecs'] = $meta['skywriter']['vmSpecs'] ?? [];
        $meta['skywriterVmPools'] = $meta['skywriter']['vmPools'] ?? [];
        $meta['skywriterVms'] = $meta['skywriter']['vms'] ?? [];
        $meta['skywriterTemplates'] = $meta['skywriter']['templates'] ?? [];
        $meta['skywriterIsos'] = $meta['skywriter']['isos'] ?? [];
        $meta['skywriterConsoleSessions'] = $meta['skywriter']['consoleSessions'] ?? [];
        $meta['skywriterVmFirmware'] = $meta['skywriter']['vmFirmware'] ?? [];
        $meta['skywriterGuestImageScopes'] = $meta['skywriter']['guestImageScopes'] ?? [];
        $meta['skywriterGuestImageDistros'] = $meta['skywriter']['guestImageDistros'] ?? [];
        $meta['skywriterGuestImageArchitectures'] = $meta['skywriter']['guestImageArchitectures'] ?? [];
        $meta['skywriterGuestImageFormats'] = $meta['skywriter']['guestImageFormats'] ?? [];
        $meta['skywriterGuestImageFirmwares'] = $meta['skywriter']['guestImageFirmwares'] ?? [];
        $meta['skywriterGuestImageSourceTypes'] = $meta['skywriter']['guestImageSourceTypes'] ?? [];
        $meta['skywriterGuestImageProvisioningModes'] = $meta['skywriter']['guestImageProvisioningModes'] ?? [];
        $meta['skywriterGuestImageStatuses'] = $meta['skywriter']['guestImageStatuses'] ?? [];
        $meta['skywriterGuestImageLimits'] = $meta['skywriter']['guestImageLimits'] ?? [];
        $meta['skywriterVmDiskBuses'] = $meta['skywriter']['vmDiskBuses'] ?? [];
        $meta['skywriterVmNicModels'] = $meta['skywriter']['vmNicModels'] ?? [];
        $meta['skywriterVmBootDevices'] = $meta['skywriter']['vmBootDevices'] ?? [];
        $meta['skywriterVmPoolStatuses'] = $meta['skywriter']['vmPoolStatuses'] ?? [];
        $meta['skywriterTemplateStatuses'] = $meta['skywriter']['templateStatuses'] ?? [];
        $meta['skywriterConsoleProtocols'] = $meta['skywriter']['consoleProtocols'] ?? [];
        $meta['skywriterSecretProviders'] = $meta['skywriter']['secretProviders'] ?? [];
        $meta['skywriterSecretPurposes'] = $meta['skywriter']['secretPurposes'] ?? [];
        $meta['skywriterSecretScopes'] = $meta['skywriter']['secretScopes'] ?? [];
        $meta['skywriterSecretRefs'] = $meta['skywriter']['secretRefs'] ?? [];
        $meta['skywriterMetrics'] = $meta['skywriter']['metrics'] ?? [];
        $meta['skywriterUsageResourceTypes'] = $meta['skywriter']['usageResourceTypes'] ?? [];
        $meta['skywriterUsageSources'] = $meta['skywriter']['usageSources'] ?? [];
        $meta['skywriterUsageLimits'] = $meta['skywriter']['usageLimits'] ?? [];
        $meta['skywriterQuotaWarningPercent'] = $meta['skywriter']['quotaWarningPercent'] ?? 80;
        $meta['skywriterBillingModes'] = $meta['skywriter']['billingModes'] ?? [];
        $meta['skywriterBillingRateCardScopes'] = $meta['skywriter']['billingRateCardScopes'] ?? [];
        $meta['skywriterBillingPricingUnits'] = $meta['skywriter']['billingPricingUnits'] ?? [];
        $meta['skywriterBillingCadences'] = $meta['skywriter']['billingCadences'] ?? [];
        $meta['skywriterBillingResourceClasses'] = $meta['skywriter']['billingResourceClasses'] ?? [];
        $meta['skywriterBillingAccountStatuses'] = $meta['skywriter']['billingAccountStatuses'] ?? [];
        $meta['skywriterBillingStatementCadences'] = $meta['skywriter']['billingStatementCadences'] ?? [];
        $meta['skywriterBillingRateCardApprovalStates'] = $meta['skywriter']['billingRateCardApprovalStates'] ?? [];
        $meta['skywriterBillingInvoiceStatuses'] = $meta['skywriter']['billingInvoiceStatuses'] ?? [];
        $meta['skywriterBillingLimits'] = $meta['skywriter']['billingLimits'] ?? [];
        $meta['skywriterBillingGates'] = $meta['skywriter']['billingGates'] ?? [];
        $meta['skywriterBillingShowbackGroupings'] = $meta['skywriter']['billingShowbackGroupings'] ?? [];
        $meta['skywriterBillingAccounts'] = $meta['skywriter']['billingAccounts'] ?? [];
        $meta['skywriterProviderContract'] = $meta['skywriter']['providerContract'] ?? [];
        $meta['skywriterProviderFeatures'] = $meta['skywriter']['providerFeatures'] ?? [];
        $meta['skywriterPlanStates'] = $meta['skywriter']['planStates'] ?? [];
        $meta['skywriterPlanStepStates'] = $meta['skywriter']['planStepStates'] ?? [];
        $meta['skywriterPlanStepKinds'] = $meta['skywriter']['planStepKinds'] ?? [];
        $meta['skywriterPlanTypes'] = $meta['skywriter']['planTypes'] ?? [];
        $meta['skywriterPlanLimits'] = $meta['skywriter']['plans'] ?? [];
        $meta['skywriterSiteCells'] = $meta['skywriter']['siteCellList'] ?? [];
        $meta['skywriterSiteSnapshots'] = $meta['skywriter']['siteSnapshots'] ?? [];
        $meta['skywriterSiteCellRoles'] = $meta['skywriter']['siteCellRoles'] ?? [];
        $meta['skywriterSiteCellProtocols'] = $meta['skywriter']['siteCellProtocols'] ?? [];
        $meta['skywriterSiteCellAutonomyModes'] = $meta['skywriter']['siteCellAutonomyModes'] ?? [];
        $meta['skywriterSiteCellSharedScopes'] = $meta['skywriter']['siteCellSharedScopes'] ?? [];
        $meta['skywriterSiteCellSnapshotAlgorithms'] = $meta['skywriter']['siteCellSnapshotAlgorithms'] ?? [];
        $meta['skywriterSiteCellLimits'] = $meta['skywriter']['siteCells'] ?? [];
        $meta['skywriterResourceTypes'] = $meta['skywriter']['resourceTypes'] ?? [];
        $meta['skywriterOperationTypes'] = $meta['skywriter']['operationTypes'] ?? [];
        $meta['skywriterSiteCellStates'] = $meta['skywriter']['siteCellStates'] ?? [];
        $meta['skywriterLeaderStates'] = $meta['skywriter']['leaderStates'] ?? [];
        $meta['skywriterFencingStates'] = $meta['skywriter']['fencingStates'] ?? [];
        $meta['skywriterHaModes'] = $meta['skywriter']['haModes'] ?? [];
        $meta['skywriterControlPlaneNodeRoles'] = $meta['skywriter']['controlPlaneNodeRoles'] ?? [];
        $meta['skywriterControlPlaneNodeStates'] = $meta['skywriter']['controlPlaneNodeStates'] ?? [];
        $meta['skywriterControlPlaneReadinessStates'] = $meta['skywriter']['controlPlaneReadinessStates'] ?? [];
        $meta['skywriterFencingReasons'] = $meta['skywriter']['fencingReasons'] ?? [];
        $meta['skywriterControlPlaneLimits'] = $meta['skywriter']['controlPlane'] ?? [];
        $meta['skywriterMigrationModes'] = $meta['skywriter']['migrationModes'] ?? [];
        $meta['skywriterMigrationStates'] = $meta['skywriter']['migrationStates'] ?? [];
        $meta['skywriterHostDrainStates'] = $meta['skywriter']['hostDrainStates'] ?? [];
        $meta['skywriterDrainPolicies'] = $meta['skywriter']['drainPolicies'] ?? [];
        $meta['skywriterMaintenanceReasons'] = $meta['skywriter']['maintenanceReasons'] ?? [];
        $meta['skywriterHostMaintenanceLimits'] = $meta['skywriter']['hostMaintenance'] ?? [];
        $meta['skywriterMaintenanceWindowModes'] = $meta['skywriter']['maintenanceWindowModes'] ?? [];
        $meta['skywriterUpgradeStrategies'] = $meta['skywriter']['upgradeStrategies'] ?? [];
        $meta['skywriterSelfHealingModes'] = $meta['skywriter']['selfHealingModes'] ?? [];
        $meta['skywriterHealingScopes'] = $meta['skywriter']['healingScopes'] ?? [];
        $meta['skywriterHealingResourceTypes'] = $meta['skywriter']['healingResourceTypes'] ?? [];
        $meta['skywriterHealingTriggers'] = $meta['skywriter']['healingTriggers'] ?? [];
        $meta['skywriterHealingActions'] = $meta['skywriter']['healingActions'] ?? [];
        $meta['skywriterHealingActionStatuses'] = $meta['skywriter']['healingActionStatuses'] ?? [];
        $meta['skywriterHealingEscalationTargets'] = $meta['skywriter']['healingEscalationTargets'] ?? [];
        $meta['skywriterRolloutScopes'] = $meta['skywriter']['rolloutScopes'] ?? [];
        $meta['skywriterRolloutOrderings'] = $meta['skywriter']['rolloutOrderings'] ?? [];
        $meta['skywriterRolloutStatuses'] = $meta['skywriter']['rolloutStatuses'] ?? [];
        $meta['skywriterRolloutLimits'] = $meta['skywriter']['rollouts'] ?? [];
        $meta['skywriterBackupPolicyScopes'] = $meta['skywriter']['backupPolicyScopes'] ?? [];
        $meta['skywriterBackupSchedules'] = $meta['skywriter']['backupSchedules'] ?? [];
        $meta['skywriterBackupDestinations'] = $meta['skywriter']['backupDestinations'] ?? [];
        $meta['skywriterBackupResourceTypes'] = $meta['skywriter']['backupResourceTypes'] ?? [];
        $meta['skywriterReplicationModes'] = $meta['skywriter']['replicationModes'] ?? [];
        $meta['skywriterReplicationDirections'] = $meta['skywriter']['replicationDirections'] ?? [];
        $meta['skywriterRestorePointVerificationStates'] = $meta['skywriter']['restorePointVerificationStates'] ?? [];
        $meta['skywriterRecoveryPlanTypes'] = $meta['skywriter']['recoveryPlanTypes'] ?? [];
        $meta['skywriterRecoveryRunStates'] = $meta['skywriter']['recoveryRunStates'] ?? [];
        $meta['skywriterRecoveryRunKinds'] = $meta['skywriter']['recoveryRunKinds'] ?? [];
        $meta['skywriterRecoveryLimits'] = $meta['skywriter']['recovery'] ?? [];
        $meta['skywriterAlertScopes'] = $meta['skywriter']['alertScopes'] ?? [];
        $meta['skywriterAlertComparators'] = $meta['skywriter']['alertComparators'] ?? [];
        $meta['skywriterAlertMetrics'] = $meta['skywriter']['alertMetrics'] ?? [];
        $meta['skywriterAlertStatuses'] = $meta['skywriter']['alertStatuses'] ?? [];
        $meta['skywriterAlertSeverities'] = $meta['skywriter']['alertSeverities'] ?? [];
        $meta['skywriterObservabilityLimits'] = $meta['skywriter']['observability'] ?? [];
        $meta['skywriterCmdbLinkScopes'] = $meta['skywriter']['cmdbLinkScopes'] ?? [];
        $meta['skywriterCmdbResourceTypes'] = $meta['skywriter']['cmdbResourceTypes'] ?? [];
        $meta['skywriterCmdbLinkSyncModes'] = $meta['skywriter']['cmdbLinkSyncModes'] ?? [];
        $meta['skywriterCmdbLinkStatuses'] = $meta['skywriter']['cmdbLinkStatuses'] ?? [];
        $meta['skywriterCmdbLimits'] = $meta['skywriter']['cmdbLimits'] ?? [];
        $meta['skywriterBackupStates'] = $meta['skywriter']['backupStates'] ?? [];
        $meta['skywriterReplicationStates'] = $meta['skywriter']['replicationStates'] ?? [];
        $meta['skywriterRecoveryStates'] = $meta['skywriter']['recoveryStates'] ?? [];
        $meta['skywriterAlertSeverities'] = $meta['skywriter']['alertSeverities'] ?? [];
        $meta['skywriterEnrollmentTargetTypes'] = $meta['skywriter']['enrollmentTargetTypes'] ?? [];
        $meta['skywriterEnrollmentStatuses'] = $meta['skywriter']['enrollmentStatuses'] ?? [];
        $meta['skywriterCredentialTargetTypes'] = $meta['skywriter']['credentialTargetTypes'] ?? [];
        $meta['skywriterCredentialStatuses'] = $meta['skywriter']['credentialStatuses'] ?? [];
        $meta['skywriterDeploymentModes'] = $meta['skywriter']['deploymentModes'] ?? [];
        $meta['skywriterProductionReadinessChecks'] = $meta['skywriter']['productionReadinessChecks'] ?? [];
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return SkywriterPolicies::policy();
    }

    /**
     * UI views map to Skywriter authorization object operations; the shared
     * gatekeeper resolves role visibility and navigation from those policies.
     */
    public function uiGatekeeping(): array
    {
        $siteRead = ['object' => 'skywriter_site', 'operation' => 'read', 'scope' => 'platform'];
        $tenant = static fn (array $condition): array => $condition + ['scope' => 'tenant'];
        $platform = static fn (array $condition): array => $condition + ['scope' => 'platform'];
        $view = static fn (string $id, string $route, array $routePatterns, array $requirements, ?array $nav = null): array => array_filter([
            'id' => 'skywriter.' . $id,
            'route' => $route,
            'routePatterns' => $routePatterns,
            'require' => $requirements['require'] ?? null,
            'anyOf' => $requirements['anyOf'] ?? null,
            'nav' => $nav,
        ], static fn ($value): bool => $value !== null);
        $nav = static fn (string $group, string $key, string $labelKey, string $icon, int $order): array => [
            'group' => $group,
            'key' => $key,
            'labelKey' => $labelKey,
            'icon' => $icon,
            'order' => $order,
        ];
        return [
            'appId' => 'skywriter',
            'groups' => [
                ['id' => 'fleet', 'labelKey' => 'pages.skywriter.nav.fleet', 'icon' => 'bi-hdd-rack', 'order' => 10],
                ['id' => 'resources', 'labelKey' => 'pages.skywriter.nav.resources', 'icon' => 'bi-boxes', 'order' => 20],
                ['id' => 'operations', 'labelKey' => 'pages.skywriter.nav.operationsGroup', 'icon' => 'bi-arrow-repeat', 'order' => 30],
                ['id' => 'administration', 'labelKey' => 'shell.administration', 'icon' => 'bi-gear', 'order' => 90],
            ],
            'views' => [
                $view('overview', '/skywriter', ['/skywriter'], ['require' => [$siteRead]], $nav('fleet', 'overview', 'pages.skywriter.nav.overview', 'bi-speedometer2', 10)),
                $view('sites', '/skywriter/sites', ['/skywriter/sites', '/skywriter/sites/:id'], ['require' => [$siteRead]], $nav('fleet', 'sites', 'pages.skywriter.nav.sites', 'bi-geo-alt', 20)),
                $view('site-cells', '/skywriter/site-cells', ['/skywriter/site-cells', '/skywriter/site-cells/:id'], ['require' => [$platform(['object' => 'skywriter_site_cell', 'operation' => 'manage'])]], $nav('fleet', 'site-cells', 'pages.skywriter.nav.siteCells', 'bi-broadcast', 30)),
                $view('hosts', '/skywriter/hosts', ['/skywriter/hosts', '/skywriter/hosts/:id'], ['require' => [$platform(['object' => 'skywriter_kvm_host', 'operation' => 'manage'])]], $nav('fleet', 'hosts', 'pages.skywriter.nav.hosts', 'bi-hdd-rack', 40)),
                $view('virtual-machines', '/skywriter/virtual-machines', ['/skywriter/virtual-machines'], ['require' => [$tenant(['object' => 'skywriter_virtual_machine', 'operation' => 'read'])]], $nav('fleet', 'virtual-machines', 'pages.skywriter.nav.virtualMachines', 'bi-pc-display', 50)),
                $view('storage', '/skywriter/storage', ['/skywriter/storage'], ['require' => [$siteRead]], $nav('resources', 'storage', 'pages.skywriter.nav.storage', 'bi-hdd-stack', 10)),
                $view('networks', '/skywriter/networks', ['/skywriter/networks'], ['require' => [$siteRead]], $nav('resources', 'networks', 'pages.skywriter.nav.networks', 'bi-diagram-3', 20)),
                $view('templates', '/skywriter/templates', ['/skywriter/templates'], ['require' => [$tenant(['object' => 'skywriter_template', 'operation' => 'read'])]], $nav('resources', 'templates', 'pages.skywriter.nav.templates', 'bi-file-earmark-richtext', 30)),
                $view('images', '/skywriter/images', ['/skywriter/images'], ['require' => [$tenant(['object' => 'skywriter_guest_image', 'operation' => 'read'])]], $nav('resources', 'images', 'pages.skywriter.nav.images', 'bi-disc', 40)),
                $view('operations', '/skywriter/operations', ['/skywriter/operations', '/skywriter/operations/:id'], ['require' => [$tenant(['object' => 'skywriter_operation', 'operation' => 'read'])]], $nav('operations', 'operations', 'pages.skywriter.nav.operations', 'bi-arrow-repeat', 10)),
                $view('plans', '/skywriter/plans', ['/skywriter/plans', '/skywriter/plans/:id'], ['require' => [$tenant(['object' => 'skywriter_plan', 'operation' => 'read'])]], $nav('operations', 'plans', 'pages.skywriter.nav.plans', 'bi-diagram-3-fill', 20)),
                $view('usage', '/skywriter/usage', ['/skywriter/usage'], ['require' => [$tenant(['object' => 'skywriter_usage', 'operation' => 'read'])]], $nav('operations', 'usage', 'pages.skywriter.nav.usage', 'bi-bar-chart-line', 30)),
                $view('billing', '/skywriter/billing', ['/skywriter/billing'], ['anyOf' => [
                    $tenant(['object' => 'skywriter_rate_card', 'operation' => 'manage']),
                    $tenant(['object' => 'skywriter_invoice_draft', 'operation' => 'approve']),
                ]], $nav('operations', 'billing', 'pages.skywriter.nav.billing', 'bi-receipt', 40)),
                $view('backups', '/skywriter/backups', ['/skywriter/backups'], ['require' => [$tenant(['object' => 'skywriter_backup_policy', 'operation' => 'read'])]], $nav('operations', 'backups', 'pages.skywriter.nav.backups', 'bi-cloud-arrow-up', 50)),
                $view('recovery', '/skywriter/recovery', ['/skywriter/recovery'], ['require' => [$tenant(['object' => 'skywriter_recovery_plan', 'operation' => 'read'])]], $nav('operations', 'recovery', 'pages.skywriter.nav.recovery', 'bi-life-preserver', 60)),
                $view('upgrades', '/skywriter/upgrades', ['/skywriter/upgrades', '/skywriter/upgrades/:id'], ['anyOf' => [
                    $platform(['object' => 'skywriter_rollout', 'operation' => 'manage']),
                    $tenant(['object' => 'skywriter_rollout', 'operation' => 'approve']),
                ]], $nav('operations', 'upgrades', 'pages.skywriter.nav.upgrades', 'bi-arrow-up-circle', 70)),
                $view('healing', '/skywriter/healing', ['/skywriter/healing'], ['require' => [$tenant(['object' => 'skywriter_healing_policy', 'operation' => 'read'])]], $nav('operations', 'healing', 'pages.skywriter.nav.healing', 'bi-heart-pulse', 80)),
                $view('alerts', '/skywriter/alerts', ['/skywriter/alerts'], ['require' => [$tenant(['object' => 'skywriter_alert', 'operation' => 'read'])]], $nav('operations', 'alerts', 'pages.skywriter.nav.alerts', 'bi-bell', 90)),
                $view('approvals', '/skywriter/approvals', ['/skywriter/approvals'], ['anyOf' => [
                    $tenant(['object' => 'skywriter_operation', 'operation' => 'manage']),
                    $tenant(['object' => 'skywriter_plan', 'operation' => 'approve']),
                ]], $nav('operations', 'approvals', 'pages.skywriter.nav.approvals', 'bi-check2-square', 100)),
                $view('audit-log', '/skywriter/audit-log', ['/skywriter/audit-log'], ['require' => [$tenant(['object' => 'skywriter_audit_log', 'operation' => 'read'])]], $nav('operations', 'audit-log', 'pages.skywriter.nav.auditLog', 'bi-journal-check', 110)),
                $view('settings', '/admin/skywriter/settings', ['/admin/skywriter/settings'], ['anyOf' => [
                    $tenant(['object' => 'skywriter_settings', 'operation' => 'read']),
                    $platform(['object' => 'skywriter_site_cell', 'operation' => 'manage']),
                ]], $nav('administration', 'settings', 'pages.skywriterSettings.title', 'bi-gear', 10)),
            ],
        ];
    }
}
