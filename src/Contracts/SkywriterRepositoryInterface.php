<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SkywriterAlertDTO;
use TinyTickets\Dto\SkywriterCmdbLinkDTO;
use TinyTickets\Dto\SkywriterAlertRuleDTO;
use TinyTickets\Dto\SkywriterBackupPolicyDTO;
use TinyTickets\Dto\SkywriterReplicationPolicyDTO;
use TinyTickets\Dto\SkywriterRestorePointDTO;
use TinyTickets\Dto\SkywriterRecoveryPlanDTO;
use TinyTickets\Dto\SkywriterRecoveryRunDTO;
use TinyTickets\Dto\SkywriterClusterDTO;
use TinyTickets\Dto\SkywriterConsoleSessionDTO;
use TinyTickets\Dto\SkywriterControlPlaneDTO;
use TinyTickets\Dto\SkywriterFabricProfileDTO;
use TinyTickets\Dto\SkywriterHealingActionDTO;
use TinyTickets\Dto\SkywriterHealingPolicyDTO;
use TinyTickets\Dto\SkywriterHostConfigDTO;
use TinyTickets\Dto\SkywriterHostImageDTO;
use TinyTickets\Dto\SkywriterIsoDTO;
use TinyTickets\Dto\SkywriterGuestImageDTO;
use TinyTickets\Dto\SkywriterIpAllocationDTO;
use TinyTickets\Dto\SkywriterKvmHostDTO;
use TinyTickets\Dto\SkywriterLeaseDTO;
use TinyTickets\Dto\SkywriterNetworkAclDTO;
use TinyTickets\Dto\SkywriterNetworkDTO;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterPlanDTO;
use TinyTickets\Dto\SkywriterQuotaDTO;
use TinyTickets\Dto\SkywriterRolloutDTO;
use TinyTickets\Dto\SkywriterSiteEnrollmentDTO;
use TinyTickets\Dto\SkywriterCredentialIdentityDTO;
use TinyTickets\Dto\SkywriterSiteCellDTO;
use TinyTickets\Dto\SkywriterSiteDTO;
use TinyTickets\Dto\SkywriterSiteSnapshotDTO;
use TinyTickets\Dto\SkywriterSecretRefDTO;
use TinyTickets\Dto\SkywriterSnapshotDTO;
use TinyTickets\Dto\SkywriterStorageClusterDTO;
use TinyTickets\Dto\SkywriterStoragePoolDTO;
use TinyTickets\Dto\SkywriterSubnetDTO;
use TinyTickets\Dto\SkywriterTemplateDTO;
use TinyTickets\Dto\SkywriterUsageRecordDTO;
use TinyTickets\Dto\SkywriterUsageRollupDTO;
use TinyTickets\Dto\SkywriterRateCardDTO;
use TinyTickets\Dto\SkywriterBillingAccountDTO;
use TinyTickets\Dto\SkywriterInvoiceDraftDTO;
use TinyTickets\Dto\SkywriterVirtualMachineDTO;
use TinyTickets\Dto\SkywriterVmPoolDTO;
use TinyTickets\Dto\SkywriterVmSpecDTO;
use TinyTickets\Dto\SkywriterVolumeDTO;

/**
 * Skywriter persistence boundary. Platform fleet records use the platform
 * control store; tenant operations and observations use app-owned tenant
 * documents so tenant export/deletion never touches platform infrastructure.
 */
interface SkywriterRepositoryInterface
{
    /** @return SkywriterSiteDTO[] */
    public function sites(): array;

    public function findSite(string $id): ?SkywriterSiteDTO;

    public function saveSite(SkywriterSiteDTO $site): void;

    public function deleteSite(string $id): void;

    public function controlPlane(): ?SkywriterControlPlaneDTO;

    public function saveControlPlane(SkywriterControlPlaneDTO $controlPlane): void;

    /** @return SkywriterSiteCellDTO[] */
    public function siteCells(): array;

    public function findSiteCell(string $id): ?SkywriterSiteCellDTO;

    public function saveSiteCell(SkywriterSiteCellDTO $cell): void;

    public function deleteSiteCell(string $id): void;

    /** @return SkywriterSiteSnapshotDTO[] newest generation first */
    public function siteSnapshots(string $siteId = ''): array;

    public function findSiteSnapshot(string $id): ?SkywriterSiteSnapshotDTO;

    public function findSiteSnapshotForSite(string $siteId, string $id): ?SkywriterSiteSnapshotDTO;

    public function saveSiteSnapshot(SkywriterSiteSnapshotDTO $snapshot, int $maxPerSite = 50): void;

    public function deleteSiteSnapshot(string $siteId, string $id): void;


    /** @return SkywriterSiteEnrollmentDTO[] */
    public function enrollments(): array;

    public function findEnrollment(string $id): ?SkywriterSiteEnrollmentDTO;

    public function findEnrollmentByTokenHash(string $tokenHash): ?SkywriterSiteEnrollmentDTO;

    public function saveEnrollment(SkywriterSiteEnrollmentDTO $enrollment): void;

    public function deleteEnrollment(string $id): void;

    /** @return SkywriterCredentialIdentityDTO[] */
    public function identityCredentials(): array;

    public function findIdentityCredential(string $id): ?SkywriterCredentialIdentityDTO;

    public function findIdentityCredentialByTarget(string $targetType, string $targetId): ?SkywriterCredentialIdentityDTO;

    public function saveIdentityCredential(SkywriterCredentialIdentityDTO $credential): void;

    public function deleteIdentityCredential(string $id): void;

    /** @return SkywriterClusterDTO[] */
    public function clusters(): array;

    public function findCluster(string $id): ?SkywriterClusterDTO;

    public function saveCluster(SkywriterClusterDTO $cluster): void;

    public function deleteCluster(string $id): void;

    /** @return SkywriterRolloutDTO[] */
    public function rolloutsForTenant(string $tenantId): array;

    public function findRollout(string $tenantId, string $id): ?SkywriterRolloutDTO;

    public function saveRollout(SkywriterRolloutDTO $rollout): void;

    public function deleteRollout(string $tenantId, string $id): void;



    /** @return SkywriterAlertRuleDTO[] */
    public function platformAlertRules(): array;

    public function findPlatformAlertRule(string $id): ?SkywriterAlertRuleDTO;

    public function savePlatformAlertRule(SkywriterAlertRuleDTO $rule): void;

    public function deletePlatformAlertRule(string $id): void;

    /** @return SkywriterAlertRuleDTO[] */
    public function alertRulesForTenant(string $tenantId): array;

    public function findAlertRule(string $tenantId, string $id): ?SkywriterAlertRuleDTO;

    public function saveAlertRule(SkywriterAlertRuleDTO $rule): void;

    public function deleteAlertRule(string $tenantId, string $id): void;

    /** @return SkywriterAlertDTO[] */
    public function platformAlerts(): array;

    public function findPlatformAlert(string $id): ?SkywriterAlertDTO;

    public function savePlatformAlert(SkywriterAlertDTO $alert, int $maxStored = 500): void;

    public function deletePlatformAlert(string $id): void;

    /** @return SkywriterAlertDTO[] */
    public function alertsForTenant(string $tenantId): array;

    public function findAlert(string $tenantId, string $id): ?SkywriterAlertDTO;

    public function saveAlert(SkywriterAlertDTO $alert, int $maxStored = 1000): void;

    public function deleteAlert(string $tenantId, string $id): void;

    /** @return SkywriterCmdbLinkDTO[] */
    public function cmdbLinksForTenant(string $tenantId): array;

    public function findCmdbLinkForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterCmdbLinkDTO;

    public function findCmdbLinkByCi(string $tenantId, string $ciId, string $ignoreLinkId = ''): ?SkywriterCmdbLinkDTO;

    public function saveCmdbLink(SkywriterCmdbLinkDTO $link): void;

    public function deleteCmdbLink(string $tenantId, string $id): void;

    /** @return SkywriterCmdbLinkDTO[] */
    public function platformCmdbLinks(): array;

    public function findPlatformCmdbLinkForResource(string $resourceType, string $resourceId): ?SkywriterCmdbLinkDTO;

    public function findPlatformCmdbLinkByCi(string $ciTenantId, string $ciId, string $ignoreLinkId = ''): ?SkywriterCmdbLinkDTO;

    public function savePlatformCmdbLink(SkywriterCmdbLinkDTO $link): void;

    public function deletePlatformCmdbLink(string $id): void;

    /** @return SkywriterBackupPolicyDTO[] */
    public function platformBackupPolicies(): array;

    public function findPlatformBackupPolicy(string $id): ?SkywriterBackupPolicyDTO;

    public function savePlatformBackupPolicy(SkywriterBackupPolicyDTO $policy): void;

    public function deletePlatformBackupPolicy(string $id): void;

    /** @return SkywriterBackupPolicyDTO[] */
    public function backupPoliciesForTenant(string $tenantId): array;

    public function findBackupPolicy(string $tenantId, string $id): ?SkywriterBackupPolicyDTO;

    public function saveBackupPolicy(SkywriterBackupPolicyDTO $policy): void;

    public function deleteBackupPolicy(string $tenantId, string $id): void;

    /** @return SkywriterReplicationPolicyDTO[] */
    public function platformReplicationPolicies(): array;

    public function findPlatformReplicationPolicy(string $id): ?SkywriterReplicationPolicyDTO;

    public function savePlatformReplicationPolicy(SkywriterReplicationPolicyDTO $policy): void;

    public function deletePlatformReplicationPolicy(string $id): void;

    /** @return SkywriterReplicationPolicyDTO[] */
    public function replicationPoliciesForTenant(string $tenantId): array;

    public function findReplicationPolicy(string $tenantId, string $id): ?SkywriterReplicationPolicyDTO;

    public function saveReplicationPolicy(SkywriterReplicationPolicyDTO $policy): void;

    public function deleteReplicationPolicy(string $tenantId, string $id): void;

    /** @return SkywriterRestorePointDTO[] */
    public function platformRestorePoints(): array;

    public function findPlatformRestorePoint(string $id): ?SkywriterRestorePointDTO;

    public function savePlatformRestorePoint(SkywriterRestorePointDTO $point): void;

    public function deletePlatformRestorePoint(string $id): void;

    /** @return SkywriterRestorePointDTO[] */
    public function restorePointsForTenant(string $tenantId): array;

    public function findRestorePoint(string $tenantId, string $id): ?SkywriterRestorePointDTO;

    public function saveRestorePoint(SkywriterRestorePointDTO $point): void;

    public function deleteRestorePoint(string $tenantId, string $id): void;

    /** @return SkywriterRecoveryPlanDTO[] */
    public function platformRecoveryPlans(): array;

    public function findPlatformRecoveryPlan(string $id): ?SkywriterRecoveryPlanDTO;

    public function savePlatformRecoveryPlan(SkywriterRecoveryPlanDTO $plan): void;

    public function deletePlatformRecoveryPlan(string $id): void;

    /** @return SkywriterRecoveryPlanDTO[] */
    public function recoveryPlansForTenant(string $tenantId): array;

    public function findRecoveryPlan(string $tenantId, string $id): ?SkywriterRecoveryPlanDTO;

    public function saveRecoveryPlan(SkywriterRecoveryPlanDTO $plan): void;

    public function deleteRecoveryPlan(string $tenantId, string $id): void;

    /** @return SkywriterRecoveryRunDTO[] */
    public function recoveryRunsForTenant(string $tenantId): array;

    public function findRecoveryRun(string $tenantId, string $id): ?SkywriterRecoveryRunDTO;

    public function saveRecoveryRun(SkywriterRecoveryRunDTO $run, int $maxStored = 500): void;

    public function deleteRecoveryRun(string $tenantId, string $id): void;

    /** @return SkywriterHealingPolicyDTO[] */
    public function healingPoliciesForTenant(string $tenantId): array;

    public function findHealingPolicy(string $tenantId, string $id): ?SkywriterHealingPolicyDTO;

    public function saveHealingPolicy(SkywriterHealingPolicyDTO $policy): void;

    public function deleteHealingPolicy(string $tenantId, string $id): void;

    /** @return SkywriterHealingPolicyDTO[] */
    public function platformHealingPolicies(): array;

    public function findPlatformHealingPolicy(string $id): ?SkywriterHealingPolicyDTO;

    public function savePlatformHealingPolicy(SkywriterHealingPolicyDTO $policy): void;

    public function deletePlatformHealingPolicy(string $id): void;

    /** @return SkywriterHealingActionDTO[] newest first */
    public function healingActionsForTenant(string $tenantId): array;

    public function findHealingAction(string $tenantId, string $id): ?SkywriterHealingActionDTO;

    public function saveHealingAction(SkywriterHealingActionDTO $action, int $maxStored = 500): void;

    public function deleteHealingAction(string $tenantId, string $id): void;

    /** @return array<string, mixed> */
    public function healingKillSwitch(): array;

    /** @param array<string, mixed> $state */
    public function saveHealingKillSwitch(array $state): void;

    /** @return SkywriterKvmHostDTO[] */
    public function hosts(): array;

    public function findHost(string $id): ?SkywriterKvmHostDTO;

    public function saveHost(SkywriterKvmHostDTO $host): void;

    public function deleteHost(string $id): void;

    /** @return SkywriterHostImageDTO[] */
    public function hostImages(): array;

    public function findHostImage(string $id): ?SkywriterHostImageDTO;

    public function saveHostImage(SkywriterHostImageDTO $image): void;

    public function deleteHostImage(string $id): void;

    /** @return SkywriterHostConfigDTO[] */
    public function hostConfigs(): array;

    public function findHostConfig(string $id): ?SkywriterHostConfigDTO;

    public function saveHostConfig(SkywriterHostConfigDTO $config): void;

    public function deleteHostConfig(string $id): void;

    /** @return SkywriterStorageClusterDTO[] */
    public function storageClusters(): array;

    public function findStorageCluster(string $id): ?SkywriterStorageClusterDTO;

    public function saveStorageCluster(SkywriterStorageClusterDTO $cluster): void;

    public function deleteStorageCluster(string $id): void;

    /** @return SkywriterStoragePoolDTO[] */
    public function storagePools(): array;

    public function findStoragePool(string $id): ?SkywriterStoragePoolDTO;

    public function saveStoragePool(SkywriterStoragePoolDTO $pool): void;

    public function deleteStoragePool(string $id): void;

    /** @return SkywriterNetworkDTO[] */
    public function networks(): array;

    public function findNetwork(string $id): ?SkywriterNetworkDTO;

    public function saveNetwork(SkywriterNetworkDTO $network): void;

    public function deleteNetwork(string $id): void;

    /** @return SkywriterSubnetDTO[] */
    public function subnets(): array;

    public function findSubnet(string $id): ?SkywriterSubnetDTO;

    public function saveSubnet(SkywriterSubnetDTO $subnet): void;

    public function deleteSubnet(string $id): void;

    /** @return SkywriterFabricProfileDTO[] */
    public function fabricProfiles(): array;

    public function findFabricProfile(string $id): ?SkywriterFabricProfileDTO;

    public function saveFabricProfile(SkywriterFabricProfileDTO $profile): void;

    public function deleteFabricProfile(string $id): void;

    /** @return SkywriterVolumeDTO[] */
    public function volumesForTenant(string $tenantId): array;

    public function findVolume(string $tenantId, string $id): ?SkywriterVolumeDTO;

    public function saveVolume(SkywriterVolumeDTO $volume): void;

    public function deleteVolume(string $tenantId, string $id): void;

    /** @return SkywriterSnapshotDTO[] */
    public function snapshotsForTenant(string $tenantId): array;

    public function findSnapshot(string $tenantId, string $id): ?SkywriterSnapshotDTO;

    public function saveSnapshot(SkywriterSnapshotDTO $snapshot): void;

    public function deleteSnapshot(string $tenantId, string $id): void;

    /** @return SkywriterQuotaDTO[] */
    public function quotasForTenant(string $tenantId): array;

    public function findQuota(string $tenantId, string $id): ?SkywriterQuotaDTO;

    public function saveQuota(SkywriterQuotaDTO $quota): void;

    public function deleteQuota(string $tenantId, string $id): void;

    /** @return SkywriterIpAllocationDTO[] */
    public function ipAllocationsForTenant(string $tenantId): array;

    public function findIpAllocation(string $tenantId, string $id): ?SkywriterIpAllocationDTO;

    public function saveIpAllocation(SkywriterIpAllocationDTO $allocation): void;

    public function deleteIpAllocation(string $tenantId, string $id): void;

    /** @return SkywriterNetworkAclDTO[] */
    public function networkAclsForTenant(string $tenantId): array;

    public function findNetworkAcl(string $tenantId, string $id): ?SkywriterNetworkAclDTO;

    public function saveNetworkAcl(SkywriterNetworkAclDTO $acl): void;

    public function deleteNetworkAcl(string $tenantId, string $id): void;

    /** @return SkywriterVmSpecDTO[] */
    public function vmSpecsForTenant(string $tenantId): array;

    public function findVmSpec(string $tenantId, string $id): ?SkywriterVmSpecDTO;

    public function saveVmSpec(SkywriterVmSpecDTO $spec): void;

    public function deleteVmSpec(string $tenantId, string $id): void;

    /** @return SkywriterVmPoolDTO[] */
    public function vmPoolsForTenant(string $tenantId): array;

    public function findVmPool(string $tenantId, string $id): ?SkywriterVmPoolDTO;

    public function saveVmPool(SkywriterVmPoolDTO $pool): void;

    public function deleteVmPool(string $tenantId, string $id): void;

    /** @return SkywriterVirtualMachineDTO[] */
    public function allVms(): array;

    /** @return SkywriterVirtualMachineDTO[] */
    public function vmsForTenant(string $tenantId): array;

    public function findVm(string $tenantId, string $id): ?SkywriterVirtualMachineDTO;

    public function saveVm(SkywriterVirtualMachineDTO $vm): void;

    public function deleteVm(string $tenantId, string $id): void;

    /** @return SkywriterTemplateDTO[] */
    public function templatesForTenant(string $tenantId): array;

    public function findTemplate(string $tenantId, string $id): ?SkywriterTemplateDTO;

    public function saveTemplate(SkywriterTemplateDTO $template): void;

    public function deleteTemplate(string $tenantId, string $id): void;

    /** @return SkywriterGuestImageDTO[] */
    public function guestImagesForTenant(string $tenantId): array;

    public function findGuestImage(string $tenantId, string $id): ?SkywriterGuestImageDTO;

    public function saveGuestImage(SkywriterGuestImageDTO $image): void;

    public function deleteGuestImage(string $tenantId, string $id): void;

    /** @return SkywriterGuestImageDTO[] */
    public function platformGuestImages(): array;

    public function findPlatformGuestImage(string $id): ?SkywriterGuestImageDTO;

    public function savePlatformGuestImage(SkywriterGuestImageDTO $image): void;

    public function deletePlatformGuestImage(string $id): void;

    /** @return SkywriterIsoDTO[] */
    public function isosForTenant(string $tenantId): array;

    public function findIso(string $tenantId, string $id): ?SkywriterIsoDTO;

    public function saveIso(SkywriterIsoDTO $iso): void;

    public function deleteIso(string $tenantId, string $id): void;

    /** @return SkywriterConsoleSessionDTO[] */
    public function consoleSessionsForTenant(string $tenantId): array;

    public function findConsoleSession(string $tenantId, string $id): ?SkywriterConsoleSessionDTO;

    public function saveConsoleSession(SkywriterConsoleSessionDTO $session): void;

    public function deleteConsoleSession(string $tenantId, string $id): void;

    /** @return SkywriterLeaseDTO[] */
    public function leasesForTenant(string $tenantId): array;

    public function findLease(string $tenantId, string $id): ?SkywriterLeaseDTO;

    public function saveLease(SkywriterLeaseDTO $lease): void;

    public function deleteLease(string $tenantId, string $id): void;

    /** @return SkywriterSecretRefDTO[] */
    public function secretRefsForTenant(string $tenantId): array;

    public function findSecretRef(string $tenantId, string $id): ?SkywriterSecretRefDTO;

    public function saveSecretRef(SkywriterSecretRefDTO $ref): void;

    public function deleteSecretRef(string $tenantId, string $id): void;

    /** @return SkywriterUsageRecordDTO[] oldest first */
    public function usageRecordsForTenant(string $tenantId): array;

    public function findUsageRecordByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterUsageRecordDTO;

    /**
     * Persist a validated usage batch and bounded rollups. Records are capped
     * per tenant (oldest dropped) and rollups upserted by id.
     *
     * @param SkywriterUsageRecordDTO[] $records
     * @param SkywriterUsageRollupDTO[] $rollups
     */
    public function applyUsageBatch(string $tenantId, array $records, array $rollups, int $maxRecords): void;

    /** @return SkywriterUsageRollupDTO[] newest period first */
    public function usageRollupsForTenant(string $tenantId): array;

    public function findUsageRollup(string $tenantId, string $id): ?SkywriterUsageRollupDTO;

    public function saveUsageRollup(SkywriterUsageRollupDTO $rollup): void;

    public function deleteUsageRollup(string $tenantId, string $id): void;

    /** @return SkywriterOperationDTO[] newest first */
    public function operationsForTenant(string $tenantId): array;

    public function findOperation(string $tenantId, string $id): ?SkywriterOperationDTO;

    public function findOperationByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterOperationDTO;

    public function saveOperation(SkywriterOperationDTO $operation): void;

    /** @return SkywriterPlanDTO[] newest first */
    public function plansForTenant(string $tenantId): array;

    public function findPlan(string $tenantId, string $id): ?SkywriterPlanDTO;

    public function savePlan(SkywriterPlanDTO $plan): void;

    public function deletePlan(string $tenantId, string $id): void;

    /** @return SkywriterRateCardDTO[] newest first */
    public function rateCardsForTenant(string $tenantId): array;

    public function findRateCard(string $tenantId, string $id): ?SkywriterRateCardDTO;

    public function saveRateCard(SkywriterRateCardDTO $rateCard): void;

    public function deleteRateCard(string $tenantId, string $id): void;

    /** @return SkywriterBillingAccountDTO[] newest first */
    public function billingAccountsForTenant(string $tenantId): array;

    public function findBillingAccount(string $tenantId, string $id): ?SkywriterBillingAccountDTO;

    public function saveBillingAccount(SkywriterBillingAccountDTO $account): void;

    public function deleteBillingAccount(string $tenantId, string $id): void;

    /** @return SkywriterInvoiceDraftDTO[] newest first */
    public function invoiceDraftsForTenant(string $tenantId): array;

    public function findInvoiceDraft(string $tenantId, string $id): ?SkywriterInvoiceDraftDTO;

    public function saveInvoiceDraft(SkywriterInvoiceDraftDTO $draft): void;

    public function deleteInvoiceDraft(string $tenantId, string $id): void;

    /** @param array<string, string> $filters @return SkywriterObservationDTO[] newest first */
    public function observationsForTenant(string $tenantId, array $filters = []): array;

    public function findObservation(string $tenantId, string $id): ?SkywriterObservationDTO;

    public function findLatestObservationForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterObservationDTO;

    public function saveObservation(SkywriterObservationDTO $observation): void;

    /** @return array<string, mixed>|null stored idempotency receipt for one callback scope/key */
    public function findCallbackReceipt(string $tenantId, string $scope, string $idempotencyKey): ?array;

    /** @param array<string, mixed> $receipt bounded receipt without raw secret/payload bodies */
    public function saveCallbackReceipt(string $tenantId, array $receipt, int $maxEntries = 500): void;
}
