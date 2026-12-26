<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\SkywriterController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\SkywriterPolicies;

/** Built-in Skywriter infrastructure control-plane app module. */
final class SkywriterModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'skywriter';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SkywriterController($app->skywriterService, $app->auth);
        $router->get('/api/skywriter/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->sites($r));
        $router->post('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->createSite($r));
        $router->get('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->showSite($r, $p));
        $router->patch('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->updateSite($r, $p));
        $router->delete('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->deleteSite($r, $p));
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
        $router->get('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->operations($r));
        $router->post('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->createOperation($r));
        $router->get('/api/skywriter/operations/{id}', fn (Request $r, array $p) => $controller->showOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/cancel', fn (Request $r, array $p) => $controller->cancelOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/retry', fn (Request $r, array $p) => $controller->retryOperation($r, $p));
        $router->get('/api/skywriter/observations', fn (Request $r, array $p = []) => $controller->observations($r));
        $router->get('/api/skywriter/observations/{id}', fn (Request $r, array $p) => $controller->showObservation($r, $p));
        $router->get('/api/skywriter/audit-log', fn (Request $r, array $p = []) => $controller->auditLog($r));
        $router->get('/api/skywriter/provider/health', fn (Request $r, array $p = []) => $controller->providerHealth($r));
        $router->get('/api/skywriter/provider/capabilities', fn (Request $r, array $p = []) => $controller->providerCapabilities($r));
        $router->post('/api/skywriter/provider/observed', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.observed'));
        $router->post('/api/skywriter/provider/operations', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.operations'));
        $router->post('/api/skywriter/provider/usage', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.usage'));
        $router->post('/api/skywriter/provider/heartbeat', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.heartbeat'));
        $router->get('/api/skywriter/settings', fn (Request $r, array $p = []) => $controller->settings($r));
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
        $meta['skywriterVmDiskBuses'] = $meta['skywriter']['vmDiskBuses'] ?? [];
        $meta['skywriterVmNicModels'] = $meta['skywriter']['vmNicModels'] ?? [];
        $meta['skywriterVmBootDevices'] = $meta['skywriter']['vmBootDevices'] ?? [];
        $meta['skywriterVmPoolStatuses'] = $meta['skywriter']['vmPoolStatuses'] ?? [];
        $meta['skywriterTemplateStatuses'] = $meta['skywriter']['templateStatuses'] ?? [];
        $meta['skywriterConsoleProtocols'] = $meta['skywriter']['consoleProtocols'] ?? [];
        $meta['skywriterSecretProviders'] = $meta['skywriter']['secretProviders'] ?? [];
        $meta['skywriterSecretPurposes'] = $meta['skywriter']['secretPurposes'] ?? [];
        $meta['skywriterSecretScopes'] = $meta['skywriter']['secretScopes'] ?? [];
        $meta['skywriterMetrics'] = $meta['skywriter']['metrics'] ?? [];
        $meta['skywriterUsageResourceTypes'] = $meta['skywriter']['usageResourceTypes'] ?? [];
        $meta['skywriterUsageSources'] = $meta['skywriter']['usageSources'] ?? [];
        $meta['skywriterUsageLimits'] = $meta['skywriter']['usageLimits'] ?? [];
        $meta['skywriterQuotaWarningPercent'] = $meta['skywriter']['quotaWarningPercent'] ?? 80;
        $meta['skywriterBillingModes'] = $meta['skywriter']['billingModes'] ?? [];
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return SkywriterPolicies::policy();
    }
}
