<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Controllers\SkywriterController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Services\Context\SkywriterContextProvider;
use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Data\Json\JsonSkywriterRepository;
use TinyTickets\Domain\DomainDefinitionFactory;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterConsoleSessionDTO;
use TinyTickets\Dto\SkywriterHealingActionDTO;
use TinyTickets\Dto\SkywriterHealingPolicyDTO;
use TinyTickets\Dto\SkywriterIpAllocationDTO;
use TinyTickets\Dto\SkywriterIsoDTO;
use TinyTickets\Dto\SkywriterGuestImageDTO;
use TinyTickets\Dto\SkywriterNetworkAclDTO;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterQuotaDTO;
use TinyTickets\Dto\SkywriterAlertRuleDTO;
use TinyTickets\Dto\SkywriterCmdbLinkDTO;
use TinyTickets\Dto\SkywriterBackupPolicyDTO;
use TinyTickets\Dto\SkywriterReplicationPolicyDTO;
use TinyTickets\Dto\SkywriterRestorePointDTO;
use TinyTickets\Dto\SkywriterRecoveryPlanDTO;
use TinyTickets\Dto\SkywriterRolloutDTO;
use TinyTickets\Dto\SkywriterSecretRefDTO;
use TinyTickets\Dto\SkywriterSnapshotDTO;
use TinyTickets\Dto\SkywriterTemplateDTO;
use TinyTickets\Dto\SkywriterUsageRollupDTO;
use TinyTickets\Dto\SkywriterRateCardDTO;
use TinyTickets\Dto\SkywriterBillingAccountDTO;
use TinyTickets\Dto\SkywriterInvoiceDraftDTO;
use TinyTickets\Dto\SkywriterVirtualMachineDTO;
use TinyTickets\Dto\SkywriterVmPoolDTO;
use TinyTickets\Dto\SkywriterVmSpecDTO;
use TinyTickets\Dto\SkywriterVolumeDTO;
use TinyTickets\Services\AppTransferContext;
use TinyTickets\Services\AppTransferSection;
use TinyTickets\Services\HttpSkywriterProvider;
use TinyTickets\Services\LocalSkywriterProvider;
use TinyTickets\Services\SkywriterBillingService;
use TinyTickets\Services\SkywriterCmdbCorrelationService;
use TinyTickets\Services\SkywriterControlPlaneService;
use TinyTickets\Services\SkywriterHealingService;
use TinyTickets\Services\SkywriterIdentityService;
use TinyTickets\Services\SkywriterPlanService;
use TinyTickets\Services\SkywriterService;
use TinyTickets\Services\SkywriterSiteCellService;
use TinyTickets\Services\SkywriterRecoveryService;
use TinyTickets\Services\SkywriterObservabilityService;
use TinyTickets\Services\SkywriterUpgradeService;
use TinyTickets\Settings\AppSettingsDefinition;
use TinyTickets\Support\Dates;
use TinyTickets\Support\StreamHttpTransport;

/** Built-in Skywriter infrastructure control-plane app ownership. */
final class SkywriterAppProvider extends AbstractAppRuntimeProvider implements AppModelContributorInterface, AppMetaContributorInterface
{
    private ?App $app = null;
    private ?SkywriterContextProvider $contextProvider = null;

    public function appId(): string
    {
        return 'skywriter';
    }

    public function storageFilePrefixes(): array
    {
        return ['skywriter_'];
    }

    public function documents(): array
    {
        $files = [
            'skywriter_operations.json',
            'skywriter_plans.json',
            'skywriter_observations.json',
            'skywriter_callback_receipts.json',
            'skywriter_settings.json',
            'skywriter_volumes.json',
            'skywriter_snapshots.json',
            'skywriter_quotas.json',
            'skywriter_ip_allocations.json',
            'skywriter_network_acls.json',
            'skywriter_vm_specs.json',
            'skywriter_vm_pools.json',
            'skywriter_vms.json',
            'skywriter_templates.json',
            'skywriter_isos.json',
            'skywriter_guest_images.json',
            'skywriter_console_sessions.json',
            'skywriter_leases.json',
            'skywriter_secret_refs.json',
            'skywriter_usage_records.json',
            'skywriter_usage_rollups.json',
            'skywriter_healing_policies.json',
            'skywriter_healing_actions.json',
            'skywriter_rollouts.json',
            'skywriter_backup_policies.json',
            'skywriter_replication_policies.json',
            'skywriter_restore_points.json',
            'skywriter_recovery_plans.json',
            'skywriter_recovery_runs.json',
            'skywriter_alert_rules.json',
            'skywriter_alerts.json',
            'skywriter_cmdb_links.json',
            'skywriter_rate_cards.json',
            'skywriter_billing_accounts.json',
            'skywriter_invoice_drafts.json',
        ];
        $documents = [];
        foreach ($files as $file) {
            $documents[$file] = $this->doc($file);
        }
        return $documents;
    }

    public function frameworkMigration(): array
    {
        $ownership = static fn (string $file): array => [
            'file' => $file,
            'appId' => 'skywriter',
            'scope' => 'tenant',
            'collection' => 'items',
            'fields' => [
                'ownerId' => ['from' => ['ownerId', 'createdBy'], 'kind' => 'user', 'default' => null],
                'ownerTeamId' => ['from' => ['ownerTeamId'], 'kind' => 'team', 'default' => null],
                'sharedWith' => ['from' => ['sharedWith'], 'kind' => 'shares', 'default' => []],
            ],
        ];
        return [
            'ownershipDocuments' => [
                $ownership('skywriter_vms.json'),
                $ownership('skywriter_volumes.json'),
                $ownership('skywriter_snapshots.json'),
                $ownership('skywriter_quotas.json'),
                $ownership('skywriter_network_acls.json'),
                $ownership('skywriter_vm_specs.json'),
                $ownership('skywriter_vm_pools.json'),
                $ownership('skywriter_isos.json'),
                $ownership('skywriter_guest_images.json'),
                $ownership('skywriter_templates.json'),
            ],
        ];
    }

    public function domainEvents(): array
    {
        $defs = [];
        $events = [
            'site.created' => ['skywriter_site', 'siteId', 'siteName', ['status', 'location', 'desiredGeneration', 'observedGeneration', 'fenced', 'fencingEpoch', 'fencingReason']],
            'site.updated' => ['skywriter_site', 'siteId', 'siteName', ['status', 'location', 'desiredGeneration', 'observedGeneration', 'fenced', 'fencingEpoch', 'fencingReason']],
            'site.deleted' => ['skywriter_site', 'siteId', 'siteName', ['status', 'desiredGeneration', 'observedGeneration']],
            'site.fenced' => ['skywriter_site', 'siteId', 'siteName', ['status', 'fenced', 'fencingEpoch', 'fencingReason']],
            'site.unfenced' => ['skywriter_site', 'siteId', 'siteName', ['status', 'fenced', 'fencingEpoch', 'previousFencingEpoch']],
            'control_plane.leader_changed' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['leaderNodeId', 'previousLeaderNodeId', 'leaderEpoch', 'previousLeaderEpoch', 'fencingToken', 'readiness']],
            'control_plane.failover_completed' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['leaderNodeId', 'previousLeaderNodeId', 'leaderEpoch', 'previousLeaderEpoch', 'fencingToken', 'readiness', 'lastFailoverAt']],
            'control_plane.fenced' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['fenced', 'fencingState', 'fencingReason', 'leaderEpoch', 'readiness']],
            'control_plane.unfenced' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['fenced', 'fencingState', 'fencingReason', 'leaderEpoch', 'readiness']],
            'control_plane.readiness_changed' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['previousReadiness', 'readiness', 'quorumStatus', 'previousQuorumStatus', 'leaderEpoch']],
            'control_plane.callback_rejected' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['reason', 'leaderEpoch', 'readiness']],
            'control_plane.stale_callback_rejected' => ['skywriter_control_plane', 'controlPlaneId', 'clusterId', ['reason', 'leaderEpoch', 'expectedLeaderEpoch', 'receivedLeaderEpoch', 'operationId', 'leaseId']],
            'site_cell.created' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'role', 'status', 'protocol', 'autonomyMode', 'maxOfflineSeconds', 'upstreamCellId', 'rotationSerial']],
            'site_cell.updated' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'role', 'status', 'protocol', 'autonomyMode', 'maxOfflineSeconds', 'upstreamCellId', 'rotationSerial']],
            'site_cell.enrolled' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'role', 'status', 'protocol', 'rotationSerial', 'signingKeyRef', 'enrolledAt']],
            'site_cell.rotated' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'status', 'rotationSerial', 'rotatedAt']],
            'site_cell.revoked' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'status', 'revokedAt']],
            'site_cell.heartbeat' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'status', 'observedAt', 'lastLocalReconcileAt', 'bufferedEvents', 'lastRelayStatus', 'relayLagSeconds', 'autonomyActive', 'fromProvider']],
            'site_cell.status_changed' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'previousStatus', 'status', 'observedAt', 'autonomyActive']],
            'site_cell.autonomy_changed' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'previousAutonomyActive', 'autonomyActive', 'observedAt', 'status']],
            'site_cell.synced' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'lastSnapshotId', 'lastSnapshotGeneration', 'snapshotId', 'generation', 'digest', 'keyId', 'algorithm']],
            'site_cell.relay_acknowledged' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'sourceCellId', 'snapshotId', 'generation', 'digest', 'acknowledgedAt', 'relayLagSeconds']],
            'site_cell.relay_changed' => ['skywriter_site_cell', 'cellId', 'cellName', ['siteId', 'upstreamCellId', 'snapshotTargets']],
            'site.snapshot_generated' => ['skywriter_site_snapshot', 'snapshotId', 'siteId', ['siteId', 'generation', 'digest', 'status', 'signingAlgorithm', 'signingKeyId', 'issuedAt', 'validUntil']],
            'site.snapshot_superseded' => ['skywriter_site_snapshot', 'snapshotId', 'siteId', ['siteId', 'generation', 'digest', 'status', 'supersededBySnapshotId']],
            'site.snapshot_verified' => ['skywriter_site_snapshot', 'snapshotId', 'siteId', ['siteId', 'generation', 'digest', 'cellId', 'verifiedAt']],
            'cluster.created' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'cluster.updated' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'cluster.deleted' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'host.created' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration', 'fenced', 'fencingEpoch', 'fencingReason']],
            'host.updated' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration', 'fenced', 'fencingEpoch', 'fencingReason']],
            'host.deleted' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'host.transitioned' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'previousState', 'state', 'operationType', 'desiredGeneration', 'observedGeneration', 'approvalRef', 'fenced', 'fencingEpoch']],
            'host.drained' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'drainState', 'maintenanceReason', 'maintenanceWindow', 'fencingEpoch']],
            'host.evacuated' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'drainState', 'maintenanceReason', 'maintenanceWindow', 'fencingEpoch']],
            'host.resumed' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'drainState', 'maintenanceReason']],
            'host.replaced' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'replacementHostId', 'fenced', 'fencingEpoch', 'fencingReason']],
            'cluster.rebalanced' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'reason', 'mode']],
            'healing.policy_created' => ['skywriter_healing_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'mode', 'enabled', 'triggerCount', 'targetResourceTypes', 'platformScoped']],
            'healing.policy_updated' => ['skywriter_healing_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'mode', 'enabled', 'paused', 'triggerCount', 'targetResourceTypes', 'platformScoped']],
            'healing.policy_paused' => ['skywriter_healing_policy', 'policyId', 'policyName', ['scope', 'mode', 'paused', 'reason']],
            'healing.policy_resumed' => ['skywriter_healing_policy', 'policyId', 'policyName', ['scope', 'mode', 'paused']],
            'healing.policy_deleted' => ['skywriter_healing_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'mode', 'enabled']],
            'healing.kill_switch_changed' => ['skywriter_healing_policy', 'policyId', 'policyName', ['enabled', 'reason', 'updatedBy', 'updatedAt']],
            'healing.evaluated' => ['skywriter_healing_action', 'evaluationId', 'evaluationId', ['automatic', 'candidateCount', 'actionCount', 'summary', 'killSwitch', 'siteId']],
            'healing.action_proposed' => ['skywriter_healing_action', 'actionId', 'resourceName', ['policyId', 'policyName', 'resourceType', 'resourceId', 'siteId', 'trigger', 'action', 'status', 'reason', 'planId', 'operationId', 'approvalId', 'incidentId', 'evaluationId']],
            'healing.action_executed' => ['skywriter_healing_action', 'actionId', 'resourceName', ['policyId', 'policyName', 'resourceType', 'resourceId', 'siteId', 'trigger', 'action', 'status', 'reason', 'planId', 'operationId', 'approvalId', 'incidentId', 'evaluationId']],
            'healing.suppressed' => ['skywriter_healing_action', 'actionId', 'resourceName', ['policyId', 'policyName', 'resourceType', 'resourceId', 'siteId', 'trigger', 'action', 'status', 'reason', 'evaluationId']],
            'healing.escalated' => ['skywriter_healing_action', 'actionId', 'resourceName', ['policyId', 'policyName', 'resourceType', 'resourceId', 'siteId', 'trigger', 'action', 'status', 'reason', 'incidentId', 'evaluationId']],
            'rollout.created' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['sourceType', 'sourceId', 'strategy', 'status', 'siteId', 'planId', 'totalBatches']],
            'rollout.approval_requested' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['sourceType', 'strategy', 'status', 'siteId', 'planId']],
            'rollout.approved' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['strategy', 'status', 'siteId', 'planId', 'currentBatch']],
            'rollout.started' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['strategy', 'status', 'siteId', 'planId', 'totalBatches']],
            'rollout.batch_started' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'batch', 'batchHostIds']],
            'rollout.batch_completed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'batch', 'successCount', 'failedCount']],
            'rollout.batch_failed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'batch', 'failedHosts', 'error']],
            'rollout.paused' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'reason', 'batch', 'nextBatch']],
            'rollout.resumed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'currentBatch']],
            'rollout.aborted' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'error']],
            'rollout.completed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'successCount', 'failedCount', 'totalBatches']],
            'rollout.failed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'successCount', 'failedCount', 'error', 'failureReason']],
            'rollout.rolled_back' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'rolledBackCount', 'failedCount']],
            'rollout.rollback_failed' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId', 'planId', 'rolledBackCount', 'error', 'failureReason']],
            'rollout.deleted' => ['skywriter_rollout', 'rolloutId', 'rolloutName', ['status', 'siteId']],
            'backup_policy.created' => ['skywriter_backup_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'siteId', 'active', 'schedule', 'retentionDays', 'destinationProvider']],
            'backup_policy.updated' => ['skywriter_backup_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'siteId', 'active', 'schedule', 'retentionDays', 'destinationProvider']],
            'backup_policy.deleted' => ['skywriter_backup_policy', 'policyId', 'policyName', ['scope', 'scopeId', 'siteId']],
            'replication_policy.created' => ['skywriter_replication_policy', 'replicationPolicyId', 'policyName', ['scope', 'scopeId', 'sourceSiteId', 'targetSiteIds', 'mode', 'rpoSeconds', 'status', 'active']],
            'replication_policy.updated' => ['skywriter_replication_policy', 'replicationPolicyId', 'policyName', ['scope', 'scopeId', 'sourceSiteId', 'targetSiteIds', 'mode', 'rpoSeconds', 'status', 'active']],
            'replication_policy.deleted' => ['skywriter_replication_policy', 'replicationPolicyId', 'policyName', ['scope', 'scopeId', 'sourceSiteId', 'status']],
            'replication_policy.synced' => ['skywriter_replication_policy', 'replicationPolicyId', 'policyName', ['status', 'mode', 'rpoSeconds', 'lastLagSeconds', 'active']],
            'restore_point.created' => ['skywriter_restore_point', 'restorePointId', 'backupPolicyId', ['siteId', 'status', 'verificationStatus', 'manifestChecksum', 'scope']],
            'restore_point.verified' => ['skywriter_restore_point', 'restorePointId', 'backupPolicyId', ['siteId', 'status', 'verificationStatus', 'manifestChecksum', 'scope']],
            'restore_point.failed' => ['skywriter_restore_point', 'restorePointId', 'backupPolicyId', ['siteId', 'status', 'verificationStatus', 'manifestChecksum', 'scope', 'error']],
            'recovery_plan.created' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['scope', 'scopeId', 'planType', 'sourceSiteId', 'targetSiteId', 'status', 'restorePointId']],
            'recovery_plan.updated' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['scope', 'scopeId', 'planType', 'sourceSiteId', 'targetSiteId', 'status', 'restorePointId']],
            'recovery_plan.deleted' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['scope', 'planType', 'sourceSiteId', 'targetSiteId']],
            'recovery.run_requested' => ['skywriter_recovery_run', 'runId', 'recoveryPlanId', ['kind', 'status', 'planId', 'approvalId', 'operationId', 'restorePointId']],
            'recovery.run_approved' => ['skywriter_recovery_run', 'runId', 'recoveryPlanId', ['kind', 'status', 'planId', 'approvalId', 'operationId', 'restorePointId']],
            'recovery.run_completed' => ['skywriter_recovery_run', 'runId', 'recoveryPlanId', ['kind', 'status', 'planId', 'approvalId', 'operationId', 'restorePointId']],
            'recovery.run_failed' => ['skywriter_recovery_run', 'runId', 'recoveryPlanId', ['kind', 'status', 'planId', 'approvalId', 'operationId', 'restorePointId', 'error']],
            'recovery.drill_completed' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['runId', 'status', 'rpoSeconds', 'rtoSeconds', 'observedRpoSeconds', 'observedRtoSeconds', 'checks']],
            'recovery.drill_failed' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['runId', 'status', 'rpoSeconds', 'rtoSeconds', 'observedRpoSeconds', 'observedRtoSeconds', 'checks', 'error']],
            'recovery.failover_completed' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['runId', 'kind', 'status', 'planId', 'approvalId']],
            'recovery.failback_completed' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['runId', 'kind', 'status', 'planId', 'approvalId']],
            'recovery.restore_completed' => ['skywriter_recovery_plan', 'recoveryPlanId', 'planName', ['runId', 'kind', 'status', 'planId', 'approvalId']],
            'recovery.fencing_applied' => ['skywriter_site', 'siteId', 'siteId', ['fenced', 'fencingEpoch', 'fencingReason']],
            'alert_rule.created' => ['skywriter_alert_rule', 'ruleId', 'ruleName', ['scope', 'scopeId', 'siteId', 'metric', 'comparator', 'threshold', 'durationSeconds', 'severity', 'enabled']],
            'alert_rule.updated' => ['skywriter_alert_rule', 'ruleId', 'ruleName', ['scope', 'scopeId', 'siteId', 'metric', 'comparator', 'threshold', 'durationSeconds', 'severity', 'enabled']],
            'alert_rule.deleted' => ['skywriter_alert_rule', 'ruleId', 'ruleName', ['scope', 'scopeId', 'siteId', 'metric', 'severity']],
            'alert.opened' => ['skywriter_alert', 'alertId', 'ruleName', ['ruleId', 'scope', 'siteId', 'resourceType', 'resourceId', 'resourceName', 'metric', 'value', 'threshold', 'comparator', 'severity', 'status', 'summary', 'incidentId', 'taskId', 'planId', 'ciId', 'serviceId']],
            'alert.acknowledged' => ['skywriter_alert', 'alertId', 'ruleName', ['ruleId', 'severity', 'status', 'siteId', 'resourceType', 'resourceId']],
            'alert.suppressed' => ['skywriter_alert', 'alertId', 'ruleName', ['ruleId', 'severity', 'status', 'siteId', 'suppressionReason', 'suppressedUntil']],
            'alert.resolved' => ['skywriter_alert', 'alertId', 'ruleName', ['ruleId', 'severity', 'status', 'siteId', 'resolutionReason']],
            'alert.escalated' => ['skywriter_alert', 'alertId', 'ruleName', ['ruleId', 'severity', 'status', 'siteId', 'resourceType', 'resourceId', 'summary']],
            'cmdb.linked' => ['skywriter_cmdb_link', 'linkId', 'resourceName', ['sourceSystem', 'scope', 'resourceType', 'resourceId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'provenance']],
            'cmdb.synced' => ['skywriter_cmdb_link', 'linkId', 'resourceName', ['sourceSystem', 'scope', 'resourceType', 'resourceId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'provenance', 'lastSyncedAt']],
            'cmdb.conflict' => ['skywriter_cmdb_link', 'linkId', 'resourceName', ['sourceSystem', 'scope', 'resourceType', 'resourceId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'errorCode', 'provenance']],
            'cmdb.decommissioned' => ['skywriter_cmdb_link', 'linkId', 'resourceName', ['sourceSystem', 'scope', 'resourceType', 'resourceId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'provenance']],
            'cmdb.unlinked' => ['skywriter_cmdb_link', 'linkId', 'resourceName', ['sourceSystem', 'scope', 'resourceType', 'resourceId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'provenance']],
            'enrollment.created' => ['skywriter_site_enrollment', 'enrollmentId', 'enrollmentId', ['siteId', 'targetType', 'targetId', 'status', 'tokenPrefix', 'expiresAt', 'uses', 'maxUses', 'description']],
            'enrollment.claimed' => ['skywriter_site_enrollment', 'enrollmentId', 'enrollmentId', ['siteId', 'targetType', 'targetId', 'status', 'tokenPrefix', 'expiresAt', 'uses', 'maxUses', 'description']],
            'enrollment.rotated' => ['skywriter_site_enrollment', 'enrollmentId', 'enrollmentId', ['siteId', 'targetType', 'targetId', 'status', 'tokenPrefix', 'expiresAt', 'uses', 'maxUses', 'description']],
            'enrollment.revoked' => ['skywriter_site_enrollment', 'enrollmentId', 'enrollmentId', ['siteId', 'targetType', 'targetId', 'status', 'tokenPrefix', 'expiresAt', 'uses', 'maxUses', 'description', 'revocationReason']],
            'identity.credential_issued' => ['skywriter_identity_credential', 'credentialId', 'credentialId', ['targetType', 'targetId', 'siteId', 'status', 'certificateSerial', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'keyId', 'keyVersion', 'rotationSerial', 'lastRotatedAt', 'expiresAt']],
            'identity.credential_rotated' => ['skywriter_identity_credential', 'credentialId', 'credentialId', ['targetType', 'targetId', 'siteId', 'status', 'certificateSerial', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'keyId', 'keyVersion', 'rotationSerial', 'lastRotatedAt', 'expiresAt']],
            'identity.credential_revoked' => ['skywriter_identity_credential', 'credentialId', 'credentialId', ['targetType', 'targetId', 'siteId', 'status', 'certificateSerial', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'keyId', 'keyVersion', 'rotationSerial', 'lastRotatedAt', 'expiresAt', 'revokeReason']],
            'console_signing_key.rotated' => ['skywriter_console_signing_key', 'credentialId', 'keyId', ['targetType', 'targetId', 'status', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'keyId', 'keyVersion', 'rotationSerial', 'lastRotatedAt', 'expiresAt']],
            'console_signing_key.revoked' => ['skywriter_console_signing_key', 'credentialId', 'keyId', ['targetType', 'targetId', 'status', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'keyId', 'keyVersion', 'rotationSerial', 'lastRotatedAt', 'expiresAt', 'revokeReason']],
            'deployment_mode.changed' => ['skywriter_settings', 'mode', 'mode', ['previousMode', 'mode']],
            'rate_card.created' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['scope', 'projectId', 'siteId', 'metric', 'resourceClass', 'active', 'approvalState', 'lineCount']],
            'rate_card.updated' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['scope', 'projectId', 'siteId', 'metric', 'resourceClass', 'active', 'approvalState', 'lineCount']],
            'rate_card.approval_requested' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['approvalId', 'approvalState', 'scope', 'metric', 'resourceClass']],
            'rate_card.approved' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['approvalState', 'approvalStatus', 'scope', 'metric', 'resourceClass']],
            'rate_card.rejected' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['approvalState', 'approvalStatus', 'scope', 'metric', 'resourceClass']],
            'rate_card.deleted' => ['skywriter_rate_card', 'rateCardId', 'rateCardName', ['scope', 'projectId', 'siteId', 'metric', 'resourceClass']],
            'billing_account.created' => ['skywriter_billing_account', 'billingAccountId', 'billingAccountName', ['currency', 'statementCadence', 'status', 'costCenter', 'customerOrganisationId', 'contractId', 'projectId']],
            'billing_account.updated' => ['skywriter_billing_account', 'billingAccountId', 'billingAccountName', ['currency', 'statementCadence', 'status', 'costCenter', 'customerOrganisationId', 'contractId', 'projectId']],
            'billing_account.deleted' => ['skywriter_billing_account', 'billingAccountId', 'billingAccountName', ['currency', 'statementCadence', 'status', 'costCenter', 'customerOrganisationId', 'contractId', 'projectId']],
            'invoice.draft_created' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['billingAccountId', 'periodStart', 'periodEnd', 'status', 'currency', 'snapshotHash', 'lineCount', 'sourceRollupCount']],
            'invoice.approval_requested' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['approvalId', 'status', 'billingAccountId', 'periodStart', 'periodEnd', 'currency', 'snapshotHash']],
            'invoice.approved' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['approvalStatus', 'status', 'billingAccountId', 'periodStart', 'periodEnd', 'currency', 'snapshotHash']],
            'invoice.rejected' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['approvalStatus', 'status', 'billingAccountId', 'periodStart', 'periodEnd', 'currency', 'snapshotHash']],
            'invoice.exported' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['status', 'billingAccountId', 'periodStart', 'periodEnd', 'currency', 'snapshotHash', 'format', 'externalRef']],
            'invoice.voided' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['status', 'billingAccountId', 'periodStart', 'periodEnd', 'currency', 'snapshotHash', 'voidReason']],
            'billing.period_closed' => ['skywriter_invoice_draft', 'invoiceDraftId', 'invoiceDraftId', ['billingAccountId', 'periodStart', 'periodEnd', 'snapshotHash', 'lineCount', 'sourceRollupCount']],
            'virtual_machine.migration_started' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'sourceHostId', 'targetHostId', 'migrationMode', 'migrationState']],
            'virtual_machine.migrated' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'sourceHostId', 'targetHostId', 'migrationMode', 'migrationState', 'operationType']],
            'virtual_machine.evacuated' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'sourceHostId', 'targetHostId', 'migrationMode', 'migrationState', 'operationType']],
            'virtual_machine.migration_failed' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'sourceHostId', 'targetHostId', 'migrationMode', 'migrationState', 'status']],
            'host.fenced' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'fenced', 'fencingEpoch', 'fencingReason']],
            'host.unfenced' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'state', 'fenced', 'fencingEpoch', 'previousFencingEpoch']],
            'host_image.created' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_image.updated' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_image.deleted' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_config.created' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'host_config.updated' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'host_config.deleted' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'storage_cluster.created' => ['skywriter_storage_cluster', 'storageClusterId', 'storageClusterName', ['siteId', 'backend', 'status', 'desiredGeneration']],
            'storage_cluster.updated' => ['skywriter_storage_cluster', 'storageClusterId', 'storageClusterName', ['siteId', 'backend', 'status', 'desiredGeneration']],
            'storage_cluster.deleted' => ['skywriter_storage_cluster', 'storageClusterId', 'storageClusterName', ['siteId', 'backend', 'status', 'desiredGeneration']],
            'storage_pool.created' => ['skywriter_storage_pool', 'storagePoolId', 'storagePoolName', ['storageClusterId', 'siteId', 'deviceClass', 'status', 'desiredGeneration']],
            'storage_pool.updated' => ['skywriter_storage_pool', 'storagePoolId', 'storagePoolName', ['storageClusterId', 'siteId', 'deviceClass', 'status', 'desiredGeneration']],
            'storage_pool.deleted' => ['skywriter_storage_pool', 'storagePoolId', 'storagePoolName', ['storageClusterId', 'siteId', 'deviceClass', 'status', 'desiredGeneration']],
            'fabric_profile.created' => ['skywriter_fabric_profile', 'fabricProfileId', 'fabricProfileName', ['provider', 'status']],
            'fabric_profile.updated' => ['skywriter_fabric_profile', 'fabricProfileId', 'fabricProfileName', ['provider', 'status']],
            'fabric_profile.deleted' => ['skywriter_fabric_profile', 'fabricProfileId', 'fabricProfileName', ['provider', 'status']],
            'network.created' => ['skywriter_network', 'networkId', 'networkName', ['siteId', 'fabricProfileId', 'vlan', 'status', 'desiredGeneration']],
            'network.updated' => ['skywriter_network', 'networkId', 'networkName', ['siteId', 'fabricProfileId', 'vlan', 'status', 'desiredGeneration']],
            'network.deleted' => ['skywriter_network', 'networkId', 'networkName', ['siteId', 'fabricProfileId', 'vlan', 'status', 'desiredGeneration']],
            'subnet.created' => ['skywriter_subnet', 'subnetId', 'subnetName', ['networkId', 'siteId', 'cidr', 'gateway', 'status', 'desiredGeneration']],
            'subnet.updated' => ['skywriter_subnet', 'subnetId', 'subnetName', ['networkId', 'siteId', 'cidr', 'gateway', 'status', 'desiredGeneration']],
            'subnet.deleted' => ['skywriter_subnet', 'subnetId', 'subnetName', ['networkId', 'siteId', 'cidr', 'gateway', 'status', 'desiredGeneration']],
            'volume.created' => ['skywriter_volume', 'volumeId', 'volumeName', ['storagePoolId', 'siteId', 'sizeGiB', 'status', 'sourceVolumeId', 'sourceSnapshotId', 'desiredGeneration']],
            'volume.updated' => ['skywriter_volume', 'volumeId', 'volumeName', ['storagePoolId', 'siteId', 'sizeGiB', 'status', 'desiredGeneration']],
            'volume.deleted' => ['skywriter_volume', 'volumeId', 'volumeName', ['storagePoolId', 'siteId', 'sizeGiB', 'status']],
            'snapshot.created' => ['skywriter_snapshot', 'snapshotId', 'snapshotName', ['volumeId', 'siteId', 'sizeGiB', 'status', 'desiredGeneration']],
            'snapshot.deleted' => ['skywriter_snapshot', 'snapshotId', 'snapshotName', ['volumeId', 'siteId', 'sizeGiB', 'status']],
            'quota.created' => ['skywriter_quota', 'quotaId', 'quotaName', ['resourceType', 'limitValue', 'siteId', 'status', 'desiredGeneration']],
            'quota.updated' => ['skywriter_quota', 'quotaId', 'quotaName', ['resourceType', 'limitValue', 'siteId', 'status', 'desiredGeneration']],
            'quota.deleted' => ['skywriter_quota', 'quotaId', 'quotaName', ['resourceType', 'limitValue', 'siteId', 'status']],
            'ip_allocation.created' => ['skywriter_ip_allocation', 'allocationId', 'address', ['subnetId', 'networkId', 'siteId', 'status', 'desiredGeneration']],
            'ip_allocation.released' => ['skywriter_ip_allocation', 'allocationId', 'address', ['subnetId', 'networkId', 'siteId', 'status']],
            'ip_allocation.deleted' => ['skywriter_ip_allocation', 'allocationId', 'address', ['subnetId', 'networkId', 'status']],
            'network_acl.created' => ['skywriter_network_acl', 'networkAclId', 'networkAclName', ['networkId', 'siteId', 'direction', 'action', 'protocol', 'enabled', 'desiredGeneration']],
            'network_acl.updated' => ['skywriter_network_acl', 'networkAclId', 'networkAclName', ['networkId', 'siteId', 'direction', 'action', 'protocol', 'enabled', 'desiredGeneration']],
            'network_acl.deleted' => ['skywriter_network_acl', 'networkAclId', 'networkAclName', ['networkId', 'siteId', 'direction', 'action', 'protocol']],
            'vm_spec.created' => ['skywriter_vm_spec', 'vmSpecId', 'vmSpecName', ['siteId', 'cpuCores', 'memoryGiB']],
            'vm_spec.updated' => ['skywriter_vm_spec', 'vmSpecId', 'vmSpecName', ['siteId', 'cpuCores', 'memoryGiB']],
            'vm_spec.deleted' => ['skywriter_vm_spec', 'vmSpecId', 'vmSpecName', ['siteId']],
            'vm_pool.created' => ['skywriter_vm_pool', 'vmPoolId', 'vmPoolName', ['siteId', 'status', 'maxVms']],
            'vm_pool.updated' => ['skywriter_vm_pool', 'vmPoolId', 'vmPoolName', ['siteId', 'status', 'maxVms']],
            'vm_pool.deleted' => ['skywriter_vm_pool', 'vmPoolId', 'vmPoolName', ['siteId', 'status']],
            'iso.created' => ['skywriter_iso', 'isoId', 'isoName', ['version', 'active']],
            'iso.updated' => ['skywriter_iso', 'isoId', 'isoName', ['version', 'active']],
            'iso.deleted' => ['skywriter_iso', 'isoId', 'isoName', ['version', 'active']],
            'guest_image.created' => ['skywriter_guest_image', 'guestImageId', 'guestImageName', ['scope', 'distro', 'version', 'release', 'architecture', 'format', 'status', 'active', 'cloudInit', 'guestTools', 'firmwares', 'provisioningModes']],
            'guest_image.updated' => ['skywriter_guest_image', 'guestImageId', 'guestImageName', ['scope', 'distro', 'version', 'release', 'architecture', 'format', 'status', 'active', 'cloudInit', 'guestTools', 'firmwares', 'provisioningModes']],
            'guest_image.deleted' => ['skywriter_guest_image', 'guestImageId', 'guestImageName', ['scope', 'distro', 'version', 'release', 'architecture', 'format', 'status', 'active']],
            'template.created' => ['skywriter_template', 'templateId', 'templateName', ['siteId', 'guestImageId', 'status', 'desiredGeneration']],
            'template.updated' => ['skywriter_template', 'templateId', 'templateName', ['siteId', 'guestImageId', 'status', 'desiredGeneration']],
            'template.deleted' => ['skywriter_template', 'templateId', 'templateName', ['siteId', 'status']],
            'virtual_machine.created' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'vmPoolId', 'templateId', 'guestImageId', 'cloudInitConfigured', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'virtual_machine.updated' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'guestImageId', 'cloudInitConfigured', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'virtual_machine.deleted' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'virtual_machine.transitioned' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'previousState', 'state', 'operationType', 'desiredGeneration', 'observedGeneration']],
            'virtual_machine.snapshot_requested' => ['skywriter_virtual_machine', 'virtualMachineId', 'virtualMachineName', ['siteId', 'snapshotName', 'operationId']],
            'console_session.requested' => ['skywriter_console_session', 'sessionId', 'sessionId', ['vmId', 'siteId', 'protocol', 'expiresAt']],
            'console_session.started' => ['skywriter_console_session', 'sessionId', 'sessionId', ['vmId', 'siteId', 'protocol', 'origin', 'startedAt']],
            'console_session.ended' => ['skywriter_console_session', 'sessionId', 'sessionId', ['vmId', 'siteId', 'protocol', 'endedAt']],
            'operation.requested' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'approvalId']],
            'operation.approved' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'approvalId']],
            'operation.leased' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'leaseId', 'epoch']],
            'operation.running' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'approvalId', 'leaseId', 'epoch']],
            'operation.created' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration']],
            'operation.succeeded' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.failed' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.cancelled' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.retried' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'previousOperationId', 'siteId', 'desiredGeneration']],
            'plan.requested' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'stepCount', 'rollbackOnFailure']],
            'plan.planned' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'stepCount']],
            'plan.approval_requested' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'approvalId', 'desiredGeneration', 'stepCount']],
            'plan.approved' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'approvalId', 'desiredGeneration']],
            'plan.leased' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch', 'desiredGeneration']],
            'plan.running' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch', 'desiredGeneration']],
            'plan.paused' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch']],
            'plan.resumed' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch']],
            'plan.retried' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'stepKey', 'siteId', 'desiredGeneration']],
            'plan.succeeded' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'leaseId', 'epoch', 'stepCount']],
            'plan.failed' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'leaseId', 'epoch', 'stepCount']],
            'plan.cancelled' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch']],
            'plan.rolling_back' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch', 'desiredGeneration']],
            'plan.rolled_back' => ['skywriter_plan', 'planId', 'planType', ['type', 'status', 'siteId', 'leaseId', 'epoch', 'stepCount']],
            'plan.step_running' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'operationType', 'attempts', 'siteId', 'leaseId', 'epoch']],
            'plan.step_succeeded' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'operationType', 'attempts', 'siteId', 'leaseId', 'epoch']],
            'plan.step_failed' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'operationType', 'attempts', 'siteId', 'leaseId', 'epoch']],
            'plan.step_compensating' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'operationType', 'attempts', 'compensationForStepId', 'leaseId', 'epoch']],
            'plan.step_compensated' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'operationType', 'attempts', 'compensationForStepId', 'leaseId', 'epoch']],
            'plan.step_cancelled' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'operationId', 'attempts']],
            'plan.step_updated' => ['skywriter_plan', 'planId', 'planType', ['stepId', 'stepKey', 'stepType', 'stepStatus', 'completedAt', 'startedAt']],
            'approval.requested' => ['skywriter_operation', 'operationId', 'operationType', ['approvalId', 'gate', 'status', 'siteId', 'desiredGeneration']],
            'approval.decided' => ['skywriter_operation', 'operationId', 'operationType', ['approvalId', 'gate', 'status', 'decision', 'siteId']],
            'lease.acquired' => ['skywriter_lease', 'leaseId', 'operationId', ['siteId', 'epoch', 'holder', 'desiredGeneration', 'expiresAt']],
            'lease.renewed' => ['skywriter_lease', 'leaseId', 'operationId', ['siteId', 'epoch', 'expiresAt']],
            'lease.released' => ['skywriter_lease', 'leaseId', 'operationId', ['siteId', 'epoch', 'reason']],
            'lease.expired' => ['skywriter_lease', 'leaseId', 'operationId', ['siteId', 'epoch', 'expiresAt']],
            'secret_ref.created' => ['skywriter_secret_ref', 'secretRefId', 'secretRefName', ['provider', 'purpose', 'scope', 'active', 'rotationPolicyDays', 'expiresAt']],
            'secret_ref.updated' => ['skywriter_secret_ref', 'secretRefId', 'secretRefName', ['provider', 'purpose', 'scope', 'active', 'rotationPolicyDays', 'expiresAt']],
            'secret_ref.deactivated' => ['skywriter_secret_ref', 'secretRefId', 'secretRefName', ['provider', 'purpose', 'scope', 'active']],
            'usage.recorded' => ['skywriter_usage', 'usageId', 'usageMetric', ['usageMetric', 'metricCount', 'recordCount', 'ingestedCount', 'duplicateCount', 'rollupCount', 'periodStart', 'periodEnd']],
            'usage.rolled_up' => ['skywriter_usage_rollup', 'rollupId', 'usageMetric', ['usageMetric', 'metricCount', 'rollupCount', 'recordCount', 'periodStart', 'periodEnd']],
            'quota.threshold_reached' => ['skywriter_quota', 'quotaId', 'quotaName', ['resourceType', 'limitValue', 'currentUsage', 'requested', 'projected', 'siteId', 'status']],
            'observation.recorded' => ['skywriter_observation', 'observationId', 'resourceId', ['state', 'resourceType', 'siteId', 'operationId', 'desiredGeneration', 'observedGeneration']],
            'provider.usage_received' => ['skywriter_usage', 'receiptId', 'scope', ['recordCount', 'ingestedCount', 'duplicateCount', 'rollupCount', 'periodStart', 'periodEnd']],
            'provider.heartbeat' => ['skywriter_site', 'siteId', 'siteId', ['status', 'observedAt']],
        ];
        foreach ($events as $type => [$entityType, $idKey, $refKey, $detailKeys]) {
            $outcome = in_array($type, ['operation.failed', 'plan.failed', 'plan.step_failed', 'cmdb.conflict'], true)
                ? 'error'
                : (in_array($type, ['observation.recorded', 'operation.created', 'plan.requested', 'plan.planned', 'plan.running', 'plan.paused', 'plan.resumed', 'plan.step_running', 'plan.step_updated', 'site_cell.heartbeat', 'site_cell.status_changed', 'site_cell.autonomy_changed', 'site.snapshot_verified', 'control_plane.readiness_changed', 'control_plane.fenced', 'control_plane.unfenced', 'control_plane.callback_rejected', 'control_plane.stale_callback_rejected', 'virtual_machine.migration_started', 'virtual_machine.migration_failed', 'healing.evaluated', 'healing.action_proposed', 'healing.suppressed', 'healing.kill_switch_changed', 'rollout.created', 'rollout.approval_requested', 'rollout.paused', 'rollout.resumed', 'rollout.aborted', 'backup_policy.created', 'backup_policy.updated', 'replication_policy.created', 'replication_policy.updated', 'restore_point.created', 'recovery_plan.created', 'recovery_plan.updated', 'recovery.run_requested', 'recovery.run_approved', 'alert_rule.created', 'alert_rule.updated', 'alert.opened', 'alert.acknowledged', 'alert.suppressed', 'alert.resolved', 'alert.escalated', 'enrollment.created', 'enrollment.claimed', 'enrollment.rotated', 'enrollment.revoked', 'identity.credential_issued', 'identity.credential_rotated', 'identity.credential_revoked', 'console_signing_key.rotated', 'console_signing_key.revoked', 'deployment_mode.changed', 'rate_card.created', 'rate_card.updated', 'rate_card.approval_requested', 'billing_account.created', 'billing_account.updated', 'invoice.draft_created', 'invoice.approval_requested', 'billing.period_closed', 'guest_image.created', 'guest_image.updated', 'guest_image.deleted', 'cmdb.linked', 'cmdb.synced', 'cmdb.decommissioned', 'cmdb.unlinked'], true) ? 'info' : 'success');
            $defs[] = DomainDefinitionFactory::event('skywriter', $type, $entityType, $idKey, $refKey);
            $defs[] = DomainDefinitionFactory::audit('skywriter', $type, $entityType, $idKey, $refKey, $detailKeys, $outcome);
        }
        return $defs;
    }

    public function modules(): array
    {
        return [];
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return \TinyTickets\Apps\SkywriterAppModel::definition(
            fn (string $objectId, string $operation, string $controllerMethod): mixed => $this->methodBinding($objectId, $operation, $controllerMethod),
            fn (string $id): mixed => $this->explicitBinding($id)
        );
    }

    public function registerSupportServices(App $app): void
    {
        $this->app = $app;
        $this->contextProvider = new SkywriterContextProvider($app->teamHierarchy);
    }

    private function methodBinding(string $objectId, string $operation, string $controllerMethod): mixed
    {
        if ($this->app === null) {
            return 'skywriter.method.' . $operation;
        }
        return function (array $params, Request $request, EvaluationContext $context, PolicyDecisionResult $decision) use ($controllerMethod): Response {
            $app = $this->app;
            $controller = new SkywriterController(
                $app->skywriterService,
                $app->auth,
                $app->skywriterPlanService,
                $app->skywriterSiteCellService,
                $app->skywriterControlPlaneService,
                $app->skywriterHealingService,
                $app->skywriterUpgradeService,
                $app->skywriterRecoveryService,
                $app->skywriterObservabilityService,
                $app->skywriterIdentityService,
                $app->skywriterBillingService,
                $app->skywriterCmdbCorrelationService,
            );
            $response = $controller->{$controllerMethod}($request, $params);
            if ($response instanceof Response && is_array($response->data) && is_array($response->data['data'] ?? null) && isset($response->data['data']['items']) && is_array($response->data['data']['items'])) {
                $data = $response->data['data'];
                if (!isset($data['rows'])) {
                    $data['rows'] = $data['items'];
                }
                if (!isset($data['total'])) {
                    $data['total'] = count($data['items']);
                }
                $response->data['data'] = $data;
            }
            return $response;
        };
    }

    private function explicitBinding(string $id): mixed
    {
        if ($this->app === null) {
            return 'skywriter.route.' . $id;
        }
        return function (array $params, Request $request, AuthContextDTO $ctx, $definition, $model) use ($id): Response {
            $operation = str_starts_with($id, 'provider.') ? $id : 'provider.' . $id;
            return $this->app->providerOperationController->dispatchAlias($request, 'skywriter', $operation);
        };
    }

    public function operations(): array
    {
        $callback = static fn (string $kind): \Closure => static function (App $app, AuthContextDTO $ctx, string $callingApp, array $params) use ($kind): array {
            $payload = [];
            foreach ($params as $key => $value) {
                if (!str_starts_with((string) $key, '_')) {
                    $payload[(string) $key] = $value;
                }
            }
            return $app->skywriterService->ingestProviderCallback(
                $kind,
                $ctx,
                $payload,
                (string) ($params['_idempotencyKey'] ?? ''),
                (string) ($params['_correlationId'] ?? '')
            );
        };
        $op = static fn (string $kind, string $scope, string $description): AppProviderOperation => new AppProviderOperation(
            provider: 'skywriter',
            name: 'provider.' . $kind,
            handler: $callback($kind),
            scopes: [$scope],
            actorless: true,
            mutating: true,
            idempotent: true,
            httpMethod: 'POST',
            path: '/api/skywriter/provider/' . $kind,
            successStatus: 200,
            description: $description,
            providerManagedIdempotency: true,
        );
        return [
            $op('observed', 'provider.observed', 'Ingest a bounded observed-state projection from the Skywriter control plane.'),
            $op('operations', 'provider.operations', 'Ingest an operation status transition/result from the Skywriter control plane.'),
            $op('plans', 'provider.plans', 'Ingest a bounded plan/step progress transition from the Skywriter control plane.'),
            $op('usage', 'provider.usage', 'Ingest bounded usage records/summaries from the Skywriter usage worker (stage 1 receipt only).'),
            $op('heartbeat', 'provider.heartbeat', 'Ingest a Skywriter control/site heartbeat summary.'),
        ];
    }

    public function registerRepositories(App $app): void
    {
        $this->app = $app;
        $app->skywriterRepo = new JsonSkywriterRepository($app->store, $app->platformControl);
    }

    public function registerServices(App $app): void
    {
        $this->app = $app;
        $httpProviderFactory = static function (array $settings): SkywriterProviderInterface {
            $providerOptions = HttpSkywriterProvider::optionsFromSettings($settings);
            $transport = new StreamHttpTransport(
                max(1, min(30, (int) ($settings['timeoutSeconds'] ?? 10))),
                max(1024, min(1_048_576, (int) ($settings['maxResponseBytes'] ?? 1_048_576))),
                $providerOptions
            );
            return new HttpSkywriterProvider(
                (string) ($settings['baseUrl'] ?? ''),
                $transport,
                $providerOptions
            );
        };
        $app->skywriterService = new SkywriterService(
            $app->skywriterRepo,
            new LocalSkywriterProvider(),
            $app->itsm,
            $app->workspacePlugins,
            $app->appSettings,
            $app->authorization,
            $app->domainEvents,
            $app->domainAuditService,
            $app->readOnly,
            $httpProviderFactory,
            $app->appGrants,
            $app->approvalService,
            static fn (string $tenantId, string $projectId): bool => isset($app->projectsRepo) && $app->projectsRepo->find($tenantId, $projectId) !== null,
            static fn (): mixed => $app->assetsRepo ?? null
        );
        $app->skywriterPlanService = new SkywriterPlanService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->userNotificationService,
            $app->tenantsRepo,
            $app->readOnly,
            $app->approvalService
        );
        $app->skywriterService->setPlanService($app->skywriterPlanService);
        $app->skywriterSiteCellService = new SkywriterSiteCellService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly
        );
        $app->skywriterService->setSiteCellService($app->skywriterSiteCellService);
        $app->skywriterIdentityService = new SkywriterIdentityService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->appSettings,
            $app->readOnly
        );
        $app->skywriterService->setIdentityService($app->skywriterIdentityService);
        $app->skywriterSiteCellService->setIdentityService($app->skywriterIdentityService);
        $app->skywriterControlPlaneService = new SkywriterControlPlaneService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly
        );
        $app->skywriterService->setControlPlaneService($app->skywriterControlPlaneService);
        $app->skywriterHealingService = new SkywriterHealingService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly,
            $app->userNotificationService ?? null,
            static function (AuthContextDTO $ctx, array $input) use ($app): array {
                return $app->ticketService->create($ctx, $input);
            },
            static fn (string $tenantId, string $projectId): bool => isset($app->projectsRepo) && $app->projectsRepo->find($tenantId, $projectId) !== null
        );
        $app->skywriterService->setHealingService($app->skywriterHealingService);
        $app->skywriterUpgradeService = new SkywriterUpgradeService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly,
            $app->userNotificationService ?? null
        );
        $app->skywriterRecoveryService = new SkywriterRecoveryService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly,
            $app->userNotificationService ?? null,
            static fn (string $tenantId, string $projectId): bool => isset($app->projectsRepo) && $app->projectsRepo->find($tenantId, $projectId) !== null
        );

        $app->skywriterObservabilityService = new SkywriterObservabilityService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly,
            $app->userNotificationService ?? null,
            static fn (string $tenantId, string $projectId): bool => isset($app->projectsRepo) && $app->projectsRepo->find($tenantId, $projectId) !== null,
            static fn (string $tenantId): mixed => $app->tenantsRepo->find($tenantId),
            static function (string $tenantId, array $roles) use ($app): array {
                $ids = [];
                foreach ($app->usersRepo->forTenant($tenantId) as $user) {
                    if (!$user->active) continue;
                    $matched = false;
                    foreach ($roles as $role) {
                        if (method_exists($user, 'hasRole') && $user->hasRole((string) $role)) { $matched = true; break; }
                        foreach (($user->assignments ?? []) as $assignment) {
                            if ((string) ($assignment->role ?? '') === (string) $role) { $matched = true; break 2; }
                        }
                    }
                    if ($matched) $ids[] = $user->id;
                }
                return array_values(array_unique($ids));
            },
            static fn (AuthContextDTO $ctx, array $input): array => $app->ticketService->create($ctx, $input),
            static fn (AuthContextDTO $ctx, array $input): array => $app->taskService->create($ctx, $input),
            static fn (): mixed => $app->assetsRepo ?? null
        );
        $app->skywriterService->setObservabilityService($app->skywriterObservabilityService);
        $app->skywriterCmdbCorrelationService = new SkywriterCmdbCorrelationService(
            $app->skywriterRepo,
            $app->assetService,
            $app->assetsRepo,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->readOnly,
            static fn (string $tenantId): mixed => $app->tenantsRepo->find($tenantId)
        );
        $app->skywriterService->setCmdbCorrelationService($app->skywriterCmdbCorrelationService);
        $app->skywriterBillingService = new SkywriterBillingService(
            $app->skywriterRepo,
            $app->skywriterService,
            $app->itsm,
            $app->workspacePlugins,
            $app->authorization,
            $app->domainEvents,
            $app->appSettings,
            $app->readOnly,
            $app->approvalService,
            static function (string $tenantId, string $projectId) use ($app): ?array {
                if (!isset($app->projectsRepo)) return null;
                $project = $app->projectsRepo->find($tenantId, $projectId);
                return $project !== null ? ['id' => $project->id, 'name' => $project->name] : null;
            },
            static function (string $tenantId, string $orgId) use ($app): ?array {
                if (!isset($app->customerOrganisationsRepo)) return null;
                $org = $app->customerOrganisationsRepo->find($tenantId, $orgId);
                return $org !== null ? ['id' => $org->id, 'name' => $org->name] : null;
            },
            static function (string $tenantId, string $contractId) use ($app): ?array {
                if (!isset($app->contractsRepo)) return null;
                $contract = $app->contractsRepo->find($tenantId, $contractId);
                return $contract !== null ? ['id' => $contract->id, 'name' => $contract->name, 'organisationId' => $contract->organisationId] : null;
            },
            static fn (): mixed => $app->assetsRepo ?? null
        );
        if (isset($app->workflowParents)) {
            $app->workflowParents->setSkywriterService($app->skywriterService);
            $app->workflowParents->setSkywriterBillingService($app->skywriterBillingService);
        }
    }

    public function appSettings(App $app): array
    {
        $controlPlaneConfig = $app->itsm->get('skywriter', []);
        $maxFailoverEndpoints = max(1, min(10, (int) ($controlPlaneConfig['controlPlane']['maxFailoverEndpoints'] ?? 3)));
        $billingModeIds = array_values(array_filter(array_map(
            static fn (mixed $row): string => is_array($row) ? (string) ($row['id'] ?? '') : (is_string($row) ? $row : ''),
            is_array($controlPlaneConfig['billingModes'] ?? null) ? $controlPlaneConfig['billingModes'] : []
        ), static fn (string $id): bool => $id !== ''));
        if ($billingModeIds === []) $billingModeIds = ['disabled', 'showback', 'chargeback'];
        return [
            new AppSettingsDefinition(
                id: 'skywriter_settings',
                appId: 'skywriter',
                file: 'skywriter_settings.json',
                fields: [
                    'providerMode' => [
                        'type' => 'enum',
                        'options' => ['local', 'http'],
                        'default' => 'local',
                        'storage_key' => 'providerMode',
                    ],
                    'baseUrl' => ['type' => 'string', 'default' => '', 'max' => 500, 'storage_key' => 'baseUrl'],
                    'allowedHosts' => ['type' => 'string_list', 'default' => [], 'storage_key' => 'allowedHosts'],
                    'allowPrivateHosts' => ['type' => 'bool', 'default' => false, 'storage_key' => 'allowPrivateHosts'],
                    'verifyTls' => ['type' => 'bool', 'default' => true, 'storage_key' => 'verifyTls'],
                    'mtlsCertPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'mtlsCertPath'],
                    'mtlsKeyPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'mtlsKeyPath'],
                    'caCertPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'caCertPath'],
                    'timeoutSeconds' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 30, 'storage_key' => 'timeoutSeconds'],
                    'maxResponseBytes' => ['type' => 'int', 'default' => 1048576, 'min' => 1024, 'max' => 1048576, 'storage_key' => 'maxResponseBytes'],
                    'retryCount' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 5, 'storage_key' => 'retryCount'],
                    'haMode' => [
                        'type' => 'enum',
                        'options' => ['single', 'leader_standby'],
                        'default' => 'single',
                        'storage_key' => 'haMode',
                    ],
                    'failoverEndpoints' => ['type' => 'string_list', 'default' => [], 'storage_key' => 'failoverEndpoints'],
                    'readReplicaMaxLagSeconds' => ['type' => 'int', 'default' => 60, 'min' => 1, 'max' => 86400, 'storage_key' => 'readReplicaMaxLagSeconds'],
                    'billingMode' => [
                        'type' => 'enum',
                        'options' => $billingModeIds,
                        'default' => 'disabled',
                        'storage_key' => 'billingMode',
                    ],
                    'billingAckFinanceReview' => ['type' => 'bool', 'default' => false, 'storage_key' => 'billingAckFinanceReview'],
                    'deploymentMode' => [
                        'type' => 'enum',
                        'options' => ['development', 'production'],
                        'default' => 'development',
                        'storage_key' => 'deploymentMode',
                    ],
                    'productionAckAuthHardening' => ['type' => 'bool', 'default' => false, 'storage_key' => 'productionAckAuthHardening'],
                    'productionAckProviderHardening' => ['type' => 'bool', 'default' => false, 'storage_key' => 'productionAckProviderHardening'],
                ],
                permissions: ['read' => 'app:skywriter:view', 'manage' => 'app:skywriter:settings.manage'],
                defaultDocumentLabel: 'Skywriter settings',
                customValidator: static function (array $doc) use ($maxFailoverEndpoints, $billingModeIds): array {
                    $errors = [];
                    $mode = (string) ($doc['providerMode'] ?? 'local');
                    $baseUrl = trim((string) ($doc['baseUrl'] ?? ''));
                    $allowedHosts = is_array($doc['allowedHosts'] ?? null) ? $doc['allowedHosts'] : [];
                    if (count($allowedHosts) > 50) {
                        $errors['allowedHosts'] = 'Up to 50 allowed provider hosts can be configured.';
                    } else {
                        foreach ($allowedHosts as $hostPattern) {
                            $value = strtolower(trim((string) $hostPattern));
                            if ($value === '' || preg_match('/^(\*\.)?[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $value) !== 1) {
                                $errors['allowedHosts'] = 'Enter valid provider host names such as skywriter-control.example.';
                                break;
                            }
                        }
                    }
                    if ($baseUrl !== '') {
                        $parts = @parse_url($baseUrl);
                        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                            $errors['baseUrl'] = 'Enter a valid absolute HTTPS provider URL.';
                        } elseif (strtolower((string) $parts['scheme']) !== 'https') {
                            $errors['baseUrl'] = 'The Skywriter provider base URL must use HTTPS.';
                        } elseif (isset($parts['user']) || isset($parts['pass'])) {
                            $errors['baseUrl'] = 'The provider URL must not contain embedded credentials.';
                        } elseif (isset($parts['query']) || isset($parts['fragment'])) {
                            $errors['baseUrl'] = 'The provider base URL must not contain a query string or fragment.';
                        } elseif (strlen($baseUrl) > 500) {
                            $errors['baseUrl'] = 'The provider base URL must be 500 characters or fewer.';
                        } else {
                            $host = strtolower(rtrim((string) $parts['host'], '.'));
                            if ($allowedHosts !== []) {
                                $matched = false;
                                foreach ($allowedHosts as $pattern) {
                                    $pattern = strtolower(rtrim(trim((string) $pattern), '.'));
                                    if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)) && $host !== substr($pattern, 2))) {
                                        $matched = true;
                                        break;
                                    }
                                }
                                if (!$matched) {
                                    $errors['baseUrl'] = 'The provider host must be listed in the allowed provider hosts.';
                                }
                            }
                        }
                    }
                    if ($mode === 'http' && $baseUrl === '') {
                        $errors['baseUrl'] = 'Enter the provider base URL for remote HTTP mode.';
                    }
                    $haMode = (string) ($doc['haMode'] ?? 'single');
                    if (!in_array($haMode, ['single', 'leader_standby'], true)) {
                        $errors['haMode'] = 'Select a valid control-plane HA mode.';
                    }
                    $failoverEndpoints = is_array($doc['failoverEndpoints'] ?? null) ? $doc['failoverEndpoints'] : [];
                    if (count($failoverEndpoints) > $maxFailoverEndpoints) {
                        $errors['failoverEndpoints'] = 'At most ' . $maxFailoverEndpoints . ' failover endpoints can be configured.';
                    } else {
                        $validateEndpoint = static function (string $endpoint, array $allowedHosts): string {
                            $endpoint = trim($endpoint);
                            if ($endpoint === '' || strlen($endpoint) > 500) {
                                return 'Enter a valid absolute HTTPS failover endpoint of 500 characters or fewer.';
                            }
                            $parts = @parse_url($endpoint);
                            if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                                return 'Enter a valid absolute HTTPS failover endpoint.';
                            }
                            if (strtolower((string) $parts['scheme']) !== 'https') {
                                return 'Failover endpoints must use HTTPS.';
                            }
                            if (isset($parts['user']) || isset($parts['pass'])) {
                                return 'Failover endpoints must not contain embedded credentials.';
                            }
                            if (isset($parts['query']) || isset($parts['fragment'])) {
                                return 'Failover endpoints must not contain a query string or fragment.';
                            }
                            if ($allowedHosts !== []) {
                                $host = strtolower(rtrim((string) $parts['host'], '.'));
                                $matched = false;
                                foreach ($allowedHosts as $pattern) {
                                    $pattern = strtolower(rtrim(trim((string) $pattern), '.'));
                                    if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)) && $host !== substr($pattern, 2))) {
                                        $matched = true;
                                        break;
                                    }
                                }
                                if (!$matched) {
                                    return 'Each failover endpoint host must be listed in the allowed provider hosts.';
                                }
                            }
                            return '';
                        };
                        $seenEndpoints = [];
                        foreach ($failoverEndpoints as $endpoint) {
                            if (!is_string($endpoint)) {
                                $errors['failoverEndpoints'] = 'Failover endpoints must be a list of HTTPS URLs.';
                                break;
                            }
                            $endpointError = $validateEndpoint($endpoint, $allowedHosts);
                            if ($endpointError !== '') {
                                $errors['failoverEndpoints'] = $endpointError;
                                break;
                            }
                            $normalized = rtrim(trim($endpoint), '/');
                            if (isset($seenEndpoints[$normalized])) {
                                $errors['failoverEndpoints'] = 'Failover endpoints must be unique.';
                                break;
                            }
                            $seenEndpoints[$normalized] = true;
                        }
                    }
                    $maxLag = (int) ($doc['readReplicaMaxLagSeconds'] ?? 60);
                    if ($maxLag < 1 || $maxLag > 86400) {
                        $errors['readReplicaMaxLagSeconds'] = 'Read-replica staleness threshold must be between 1 and 86400 seconds.';
                    }
                    $pathPattern = '#^/[A-Za-z0-9._/-]{1,250}$#';
                    foreach (['mtlsCertPath', 'mtlsKeyPath', 'caCertPath'] as $pathField) {
                        $pathValue = trim((string) ($doc[$pathField] ?? ''));
                        if ($pathValue === '') {
                            continue;
                        }
                        if (preg_match($pathPattern, $pathValue) !== 1 || str_contains($pathValue, '..')) {
                            $errors[$pathField] = 'Enter an absolute path inside the container without ".." segments.';
                        }
                    }
                    $certPath = trim((string) ($doc['mtlsCertPath'] ?? ''));
                    $keyPath = trim((string) ($doc['mtlsKeyPath'] ?? ''));
                    if (($certPath === '') !== ($keyPath === '')) {
                        $errors[$certPath === '' ? 'mtlsCertPath' : 'mtlsKeyPath'] = 'Set both the client certificate and client key paths, or leave both empty.';
                    }
                    $billingMode = (string) ($doc['billingMode'] ?? 'disabled');
                    if (!in_array($billingMode, $billingModeIds, true)) {
                        $errors['billingMode'] = 'Select a valid Skywriter billing mode.';
                    } elseif ($billingMode !== 'disabled' && ($doc['billingAckFinanceReview'] ?? false) !== true) {
                        $errors['billingAckFinanceReview'] = 'Acknowledge the finance/legal review before enabling billing or showback.';
                    }
                    $deploymentMode = (string) ($doc['deploymentMode'] ?? 'development');
                    if (!in_array($deploymentMode, ['development', 'production'], true)) {
                        $errors['deploymentMode'] = 'Select development or production deployment mode.';
                    } elseif ($deploymentMode === 'production') {
                        if ($mode !== 'http') {
                            $errors['providerMode'] = 'Production deployment mode requires the remote HTTP provider.';
                        }
                        if (($doc['productionAckAuthHardening'] ?? false) !== true || ($doc['productionAckProviderHardening'] ?? false) !== true) {
                            $errors['deploymentMode'] = 'Acknowledge auth hardening #13 and provider hardening #69 before enabling production mode.';
                        }
                    }
                    return $errors;
                },
                exportPolicy: 'include',
                audit: true,
                writeTimestamps: true,
                metadata: ['schema' => 'skywriter-settings-v1'],
                authorize: static function (\TinyTickets\Dto\AuthContextDTO $ctx, string $operation): bool {
                    $manage = $ctx->isMasterAdmin()
                        || $ctx->isPlatformAdmin()
                        || $ctx->tenantCan('core:admin.tenant')
                        || $ctx->can('app:skywriter:settings.manage');
                    if ($operation === 'manage') {
                        return $manage;
                    }
                    return $manage || $ctx->can('app:skywriter:settings.read');
                },
            ),
        ];
    }

    public function transferSections(): array
    {
        return [
            'skywriterSettings' => new AppTransferSection(
                name: 'skywriterSettings',
                phase: 'blueprint',
                fullOnly: false,
                transactionsOnly: false,
                idField: null,
                setTenantId: false,
                export: static function (App $app, string $tenantId, bool $full = false): array {
                    $row = $app->appSettings->export($tenantId, 'skywriter_settings');
                    return $row === [] ? [] : [$row];
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->appSettings->import($ctx->realTenant(), 'skywriter_settings', $row);
                },
            ),
            'skywriterHealingPolicies' => new AppTransferSection(
                name: 'skywriterHealingPolicies',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swhp',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterHealingPolicyDTO $policy): array => $policy->toArray(),
                    $app->skywriterRepo->healingPoliciesForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') {
                        $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    }
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveHealingPolicy(SkywriterHealingPolicyDTO::fromArray($row));
                },
            ),
            'skywriterAlertRules' => new AppTransferSection(
                name: 'skywriterAlertRules', phase: 'transactions', fullOnly: true, idPrefix: 'swar', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterAlertRuleDTO $row): array => $row->toArray(), $app->skywriterRepo->alertRulesForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveAlertRule(SkywriterAlertRuleDTO::fromArray($row)); },
            ),
            'skywriterBackupPolicies' => new AppTransferSection(
                name: 'skywriterBackupPolicies', phase: 'transactions', fullOnly: true, idPrefix: 'swbp', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterBackupPolicyDTO $row): array => $row->toArray(), $app->skywriterRepo->backupPoliciesForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    $raw['secretRefId'] = is_string($raw['secretRefId'] ?? null) && $raw['secretRefId'] !== '' ? ($ctx->plannedIds['skywriterSecretRefs'][$raw['secretRefId']] ?? '') : '';
                    $raw['lastRestorePointId'] = ''; $raw['lastRunAt'] = ''; $raw['lastRunStatus'] = ''; $raw['nextRunAt'] = '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveBackupPolicy(SkywriterBackupPolicyDTO::fromArray($row)); },
            ),
            'skywriterReplicationPolicies' => new AppTransferSection(
                name: 'skywriterReplicationPolicies', phase: 'transactions', fullOnly: true, idPrefix: 'swrpl', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterReplicationPolicyDTO $row): array => $row->toArray(), $app->skywriterRepo->replicationPoliciesForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    $raw['status'] = 'pending'; $raw['lastSyncAt'] = ''; $raw['nextSyncAt'] = ''; $raw['lastLagSeconds'] = 0; $raw['lastRunStatus'] = '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveReplicationPolicy(SkywriterReplicationPolicyDTO::fromArray($row)); },
            ),
            'skywriterRestorePoints' => new AppTransferSection(
                name: 'skywriterRestorePoints', phase: 'transactions', fullOnly: true, idPrefix: 'swrp', setTenantId: true, dependsOn: ['skywriterBackupPolicies'],
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterRestorePointDTO $row): array => $row->toArray(), $app->skywriterRepo->restorePointsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    $oldPolicy = is_string($raw['backupPolicyId'] ?? null) ? $raw['backupPolicyId'] : '';
                    $raw['backupPolicyId'] = $oldPolicy !== '' ? ($ctx->plannedIds['skywriterBackupPolicies'][$oldPolicy] ?? '') : '';
                    $raw['externalId'] = ''; $raw['operationId'] = ''; $raw['verificationStatus'] = 'unverified'; $raw['verifiedAt'] = '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveRestorePoint(SkywriterRestorePointDTO::fromArray($row)); },
            ),
            'skywriterRecoveryPlans' => new AppTransferSection(
                name: 'skywriterRecoveryPlans', phase: 'transactions', fullOnly: true, idPrefix: 'swrcp', setTenantId: true, dependsOn: ['skywriterRestorePoints', 'skywriterBackupPolicies', 'skywriterReplicationPolicies'],
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterRecoveryPlanDTO $row): array => $row->toArray(), $app->skywriterRepo->recoveryPlansForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    if (($raw['scope'] ?? '') === 'project') $raw['scopeId'] = $raw['scopeId'] !== '' ? ($ctx->maps['project'][$raw['scopeId']] ?? '') : '';
                    foreach (['backupPolicyId' => 'skywriterBackupPolicies', 'replicationPolicyId' => 'skywriterReplicationPolicies', 'restorePointId' => 'skywriterRestorePoints'] as $field => $section) {
                        $old = is_string($raw[$field] ?? null) ? $raw[$field] : '';
                        $raw[$field] = $old !== '' ? ($ctx->plannedIds[$section][$old] ?? '') : '';
                    }
                    $raw['status'] = 'planned'; $raw['lastDrillRunId'] = ''; $raw['lastDrillAt'] = ''; $raw['lastDrillStatus'] = '';
                    $raw['lastRunId'] = ''; $raw['lastRunAt'] = ''; $raw['lastRunStatus'] = ''; $raw['currentRunId'] = ''; $raw['planId'] = ''; $raw['approvalId'] = '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveRecoveryPlan(SkywriterRecoveryPlanDTO::fromArray($row)); },
            ),
            'skywriterOperations' => new AppTransferSection(
                name: 'skywriterOperations',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swop',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterOperationDTO $operation): array => $operation->toArray(),
                    $app->skywriterRepo->operationsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['requestedBy'] = $this->mapId($raw['requestedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['providerOperationId'] = '';
                    $raw['approvalId'] = '';
                    $raw['leaseId'] = '';
                    $raw['epoch'] = 0;
                    $raw['input'] = is_array($raw['input'] ?? null) ? $raw['input'] : [];
                    $raw['result'] = is_array($raw['result'] ?? null) ? $raw['result'] : [];
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveOperation(SkywriterOperationDTO::fromArray($row));
                },
            ),
            'skywriterObservations' => new AppTransferSection(
                name: 'skywriterObservations',
                phase: 'transactions',
                fullOnly: true,
                dependsOn: ['skywriterOperations'],
                idPrefix: 'swobs',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterObservationDTO $observation): array => $observation->toArray(),
                    $app->skywriterRepo->observationsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $oldOperationId = isset($raw['operationId']) && is_string($raw['operationId']) ? $raw['operationId'] : '';
                    if ($oldOperationId !== '') {
                        $raw['operationId'] = $ctx->plannedIds['skywriterOperations'][$oldOperationId] ?? null;
                    }
                    $raw['observed'] = is_array($raw['observed'] ?? null) ? $raw['observed'] : [];
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveObservation(SkywriterObservationDTO::fromArray($row));
                },
            ),
            'skywriterVolumes' => new AppTransferSection(
                name: 'skywriterVolumes',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swvol',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterVolumeDTO $volume): array => $volume->toArray(),
                    $app->skywriterRepo->volumesForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $oldSource = is_string($raw['sourceVolumeId'] ?? null) ? $raw['sourceVolumeId'] : '';
                    $raw['sourceVolumeId'] = $oldSource !== '' ? ($ctx->plannedIds['skywriterVolumes'][$oldSource] ?? null) : null;
                    $oldSnapshotSource = is_string($raw['sourceSnapshotId'] ?? null) ? $raw['sourceSnapshotId'] : '';
                    $raw['sourceSnapshotId'] = $oldSnapshotSource !== '' ? ($ctx->plannedIds['skywriterSnapshots'][$oldSnapshotSource] ?? null) : null;
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveVolume(SkywriterVolumeDTO::fromArray($row));
                },
            ),
            'skywriterSnapshots' => new AppTransferSection(
                name: 'skywriterSnapshots',
                phase: 'transactions',
                fullOnly: true,
                dependsOn: ['skywriterVolumes'],
                idPrefix: 'swsnap',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterSnapshotDTO $snapshot): array => $snapshot->toArray(),
                    $app->skywriterRepo->snapshotsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $oldVolumeId = is_string($raw['volumeId'] ?? null) ? $raw['volumeId'] : '';
                    $raw['volumeId'] = $ctx->plannedIds['skywriterVolumes'][$oldVolumeId] ?? '';
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveSnapshot(SkywriterSnapshotDTO::fromArray($row));
                },
            ),
            'skywriterQuotas' => new AppTransferSection(
                name: 'skywriterQuotas',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swquo',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterQuotaDTO $quota): array => $quota->toArray(),
                    $app->skywriterRepo->quotasForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveQuota(SkywriterQuotaDTO::fromArray($row));
                },
            ),
            'skywriterIpAllocations' => new AppTransferSection(
                name: 'skywriterIpAllocations',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swip',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterIpAllocationDTO $allocation): array => $allocation->toArray(),
                    $app->skywriterRepo->ipAllocationsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveIpAllocation(SkywriterIpAllocationDTO::fromArray($row));
                },
            ),
            'skywriterNetworkAcls' => new AppTransferSection(
                name: 'skywriterNetworkAcls',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swacl',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterNetworkAclDTO $acl): array => $acl->toArray(),
                    $app->skywriterRepo->networkAclsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveNetworkAcl(SkywriterNetworkAclDTO::fromArray($row));
                },
            ),
            'skywriterVmSpecs' => new AppTransferSection(
                name: 'skywriterVmSpecs', phase: 'transactions', fullOnly: true, idPrefix: 'swspec', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterVmSpecDTO $row): array => $row->toArray(), $app->skywriterRepo->vmSpecsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array { $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? ''; $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? ''; return $this->mapSkywriterOwnership($raw, $ctx); },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveVmSpec(SkywriterVmSpecDTO::fromArray($row)); },
            ),
            'skywriterVmPools' => new AppTransferSection(
                name: 'skywriterVmPools', phase: 'transactions', fullOnly: true, idPrefix: 'swvmpool', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterVmPoolDTO $row): array => $row->toArray(), $app->skywriterRepo->vmPoolsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array { $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? ''; $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? ''; return $this->mapSkywriterOwnership($raw, $ctx); },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveVmPool(SkywriterVmPoolDTO::fromArray($row)); },
            ),
            'skywriterGuestImages' => new AppTransferSection(
                name: 'skywriterGuestImages', phase: 'transactions', fullOnly: true, idPrefix: 'swgimg', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterGuestImageDTO $row): array => $row->toArray(), $app->skywriterRepo->guestImagesForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['scope'] = 'tenant';
                    $raw['tenantId'] = $ctx->targetTenantId;
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveGuestImage(SkywriterGuestImageDTO::fromArray($row)); },
            ),
            'skywriterTemplates' => new AppTransferSection(
                name: 'skywriterTemplates', phase: 'transactions', fullOnly: true, idPrefix: 'swtmpl', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterTemplateDTO $row): array => $row->toArray(), $app->skywriterRepo->templatesForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['sourceVmId'] = isset($raw['sourceVmId']) && is_string($raw['sourceVmId']) && $raw['sourceVmId'] !== '' ? ($ctx->plannedIds['skywriterVms'][$raw['sourceVmId']] ?? null) : null;
                    $raw['vmSpecId'] = isset($raw['vmSpecId']) && is_string($raw['vmSpecId']) && $raw['vmSpecId'] !== '' ? ($ctx->plannedIds['skywriterVmSpecs'][$raw['vmSpecId']] ?? null) : null;
                    $guestImageId = is_string($raw['guestImageId'] ?? null) ? $raw['guestImageId'] : (is_string($raw['config']['guestImageId'] ?? null) ? $raw['config']['guestImageId'] : '');
                    if ($guestImageId !== '' && isset($ctx->plannedIds['skywriterGuestImages'][$guestImageId])) {
                        $raw['guestImageId'] = $ctx->plannedIds['skywriterGuestImages'][$guestImageId];
                        if (is_array($raw['config'] ?? null)) $raw['config']['guestImageId'] = $raw['guestImageId'];
                    }
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveTemplate(SkywriterTemplateDTO::fromArray($row)); },
            ),
            'skywriterIsos' => new AppTransferSection(
                name: 'skywriterIsos', phase: 'transactions', fullOnly: true, idPrefix: 'swiso', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterIsoDTO $row): array => $row->toArray(), $app->skywriterRepo->isosForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array { $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? ''; $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? ''; return $this->mapSkywriterOwnership($raw, $ctx); },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveIso(SkywriterIsoDTO::fromArray($row)); },
            ),
            'skywriterVirtualMachines' => new AppTransferSection(
                name: 'skywriterVirtualMachines', phase: 'transactions', fullOnly: true, dependsOn: ['skywriterVolumes', 'skywriterVmPools', 'skywriterVmSpecs', 'skywriterTemplates'], idPrefix: 'swvm', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterVirtualMachineDTO $row): array => $row->toArray(), $app->skywriterRepo->vmsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    foreach (['templateId' => 'skywriterTemplates', 'vmSpecId' => 'skywriterVmSpecs', 'vmPoolId' => 'skywriterVmPools', 'sourceVmId' => 'skywriterVirtualMachines'] as $field => $section) {
                        $old = is_string($raw[$field] ?? null) ? $raw[$field] : '';
                        $raw[$field] = $old !== '' ? ($ctx->plannedIds[$section][$old] ?? null) : null;
                    }
                    $volumes = [];
                    foreach ((is_array($raw['attachedVolumeIds'] ?? null) ? $raw['attachedVolumeIds'] : []) as $oldVolume) {
                        if (is_string($oldVolume) && isset($ctx->plannedIds['skywriterVolumes'][$oldVolume])) $volumes[] = $ctx->plannedIds['skywriterVolumes'][$oldVolume];
                    }
                    $raw['attachedVolumeIds'] = $volumes;
                    $oldCi = is_string($raw['ciId'] ?? null) ? $raw['ciId'] : '';
                    $raw['ciId'] = $oldCi !== '' ? ($ctx->maps['asset'][$oldCi] ?? null) : null;
                    $oldGuest = is_string($raw['guestImageId'] ?? null) ? $raw['guestImageId'] : '';
                    if ($oldGuest !== '' && isset($ctx->plannedIds['skywriterGuestImages'][$oldGuest])) {
                        $raw['guestImageId'] = $ctx->plannedIds['skywriterGuestImages'][$oldGuest];
                    }
                    if (is_array($raw['cloudInit'] ?? null) && $raw['cloudInit'] !== []) {
                        $host = (string) ($raw['cloudInit']['hostname'] ?? '');
                        $raw['cloudInit']['instanceId'] = 'iid-' . substr(hash('sha256', $ctx->targetTenantId . '|' . (string) ($raw['id'] ?? '') . '|' . $host), 0, 32);
                        $raw['cloudInit']['seedId'] = 'swseed_' . substr(hash('sha256', 'seed|' . $ctx->targetTenantId . '|' . (string) ($raw['id'] ?? '') . '|' . $raw['cloudInit']['instanceId']), 0, 24);
                    }
                    return $this->mapSkywriterOwnership($raw, $ctx);
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveVm(SkywriterVirtualMachineDTO::fromArray($row)); },
            ),
            'skywriterCmdbLinks' => new AppTransferSection(
                name: 'skywriterCmdbLinks', phase: 'transactions', fullOnly: true, dependsOn: ['skywriterVirtualMachines'], idPrefix: 'swcmdb', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterCmdbLinkDTO $row): array => $row->toArray(), $app->skywriterRepo->cmdbLinksForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $oldCi = is_string($raw['ciId'] ?? null) ? $raw['ciId'] : '';
                    $raw['ciId'] = $oldCi !== '' ? ($ctx->maps['asset'][$oldCi] ?? '') : '';
                    $raw['ciTenantId'] = $ctx->targetTenantId;
                    if ($raw['ciId'] === '' && ($raw['resourceType'] ?? '') === 'virtual_machine') {
                        $raw['status'] = 'orphaned';
                        $raw['errorCode'] = 'ci_not_found';
                    }
                    $oldResource = is_string($raw['resourceId'] ?? null) ? $raw['resourceId'] : '';
                    if (($raw['resourceType'] ?? '') === 'virtual_machine' && $oldResource !== '') {
                        $raw['resourceId'] = $ctx->plannedIds['skywriterVirtualMachines'][$oldResource] ?? $oldResource;
                    }
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveCmdbLink(SkywriterCmdbLinkDTO::fromArray($row)); },
            ),
            'skywriterSecretRefs' => new AppTransferSection(
                name: 'skywriterSecretRefs', phase: 'transactions', fullOnly: true, idPrefix: 'swsec', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_values(array_map(
                    static fn (SkywriterSecretRefDTO $row): array => $row->toArray(),
                    array_filter($app->skywriterRepo->secretRefsForTenant($tenantId), static fn (SkywriterSecretRefDTO $row): bool => $row->scope === 'tenant')
                )),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['lastResolvedAt'] = null;
                    $raw['lastRotatedAt'] = null;
                    $raw['metadata'] = is_array($raw['metadata'] ?? null) ? $raw['metadata'] : [];
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveSecretRef(SkywriterSecretRefDTO::fromArray($row));
                },
            ),
            'skywriterUsageRollups' => new AppTransferSection(
                name: 'skywriterUsageRollups',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swroll',
                setTenantId: true,
                dependsOn: ['skywriterVolumes', 'skywriterSnapshots', 'skywriterQuotas', 'skywriterVirtualMachines', 'skywriterTemplates', 'skywriterIsos'],
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterUsageRollupDTO $rollup): array => $rollup->toArray(),
                    $app->skywriterRepo->usageRollupsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['projectId'] = $this->mapId($raw['projectId'] ?? null, $ctx->maps['project'] ?? []) ?? null;
                    $section = match ((string) ($raw['resourceType'] ?? '')) {
                        'volume' => 'skywriterVolumes',
                        'snapshot' => 'skywriterSnapshots',
                        'virtual_machine' => 'skywriterVirtualMachines',
                        'template' => 'skywriterTemplates',
                        'iso' => 'skywriterIsos',
                        'quota' => 'skywriterQuotas',
                        default => '',
                    };
                    if ($section !== '' && is_string($raw['resourceId'] ?? null) && $raw['resourceId'] !== '') {
                        $raw['resourceId'] = $ctx->plannedIds[$section][$raw['resourceId']] ?? '';
                    }
                    $sources = [];
                    foreach ((is_array($raw['sources'] ?? null) ? $raw['sources'] : []) as $source) {
                        if (is_string($source) && $source !== '' && !in_array($source, $sources, true)) $sources[] = $source;
                    }
                    $raw['sources'] = $sources;
                    $raw['lastIngestedAt'] = '';
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveUsageRollup(SkywriterUsageRollupDTO::fromArray($row));
                },
            ),
            'skywriterRateCards' => new AppTransferSection(
                name: 'skywriterRateCards', phase: 'transactions', fullOnly: true, idPrefix: 'swrc', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static function (SkywriterRateCardDTO $row): array {
                    $data = $row->toArray();
                    unset($data['approvalId'], $data['approvedBy'], $data['approvedAt']);
                    return $data;
                }, $app->skywriterRepo->rateCardsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['approvedBy'] = $this->mapId($raw['approvedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['projectId'] = isset($raw['projectId']) && is_string($raw['projectId']) && $raw['projectId'] !== '' ? ($ctx->maps['project'][$raw['projectId']] ?? null) : null;
                    $raw['siteId'] = isset($raw['siteId']) && is_string($raw['siteId']) && $raw['siteId'] !== '' ? $raw['siteId'] : null;
                    $raw['approvalId'] = '';
                    $raw['approvalState'] = 'pending_approval';
                    $raw['approvedBy'] = '';
                    $raw['approvedAt'] = '';
                    $raw['updatedAt'] = Dates::now();
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $card = SkywriterRateCardDTO::fromArray($row);
                    $ctx->app->skywriterRepo->saveRateCard($card);
                    if (isset($ctx->app->skywriterBillingService)) {
                        $approvalCtx = $ctx->auth->tenant->id === $ctx->targetTenantId
                            ? $ctx->auth
                            : $ctx->app->auth->contextForUser($ctx->auth->user, $ctx->targetTenantId);
                        $ctx->app->skywriterBillingService->queueTransferredRateCardApproval($approvalCtx, $card);
                    }
                },
            ),
            'skywriterBillingAccounts' => new AppTransferSection(
                name: 'skywriterBillingAccounts', phase: 'transactions', fullOnly: true, idPrefix: 'swba', setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static fn (SkywriterBillingAccountDTO $row): array => $row->toArray(), $app->skywriterRepo->billingAccountsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    foreach (['customerOrganisationId' => 'org', 'contractId' => 'contract', 'projectId' => 'project'] as $field => $mapKey) {
                        $old = is_string($raw[$field] ?? null) ? $raw[$field] : '';
                        $raw[$field] = $old !== '' ? ($ctx->maps[$mapKey][$old] ?? null) : null;
                    }
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void { $ctx->app->skywriterRepo->saveBillingAccount(SkywriterBillingAccountDTO::fromArray($row)); },
            ),
            'skywriterInvoiceDrafts' => new AppTransferSection(
                name: 'skywriterInvoiceDrafts', phase: 'transactions', fullOnly: true, idPrefix: 'swinv', setTenantId: true,
                dependsOn: ['skywriterBillingAccounts', 'skywriterRateCards', 'skywriterUsageRollups'],
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(static function (SkywriterInvoiceDraftDTO $row): array {
                    $data = $row->toArray();
                    unset($data['approvalId'], $data['approvedBy'], $data['approvedAt'], $data['exportedBy'], $data['exportedAt'], $data['voidedBy'], $data['voidedAt']);
                    return $data;
                }, $app->skywriterRepo->invoiceDraftsForTenant($tenantId)),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['billingAccountId'] = isset($raw['billingAccountId']) && is_string($raw['billingAccountId']) ? ($ctx->plannedIds['skywriterBillingAccounts'][$raw['billingAccountId']] ?? '') : '';
                    $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['updatedBy'] = $this->mapId($raw['updatedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['status'] = 'pending_approval';
                    $raw['approvalId'] = '';
                    $raw['approvedBy'] = '';
                    $raw['approvedAt'] = '';
                    $raw['exportedBy'] = '';
                    $raw['exportedAt'] = '';
                    $raw['exportFormat'] = '';
                    $raw['externalRef'] = '';
                    $raw['voidedBy'] = '';
                    $raw['voidedAt'] = '';
                    $raw['voidReason'] = '';
                    $raw['regeneratedFrom'] = '';
                    $rollupMap = $ctx->plannedIds['skywriterUsageRollups'] ?? [];
                    $raw['sourceRollupIds'] = $this->mapList($raw['sourceRollupIds'] ?? [], $rollupMap);
                    $lines = [];
                    foreach ((is_array($raw['lines'] ?? null) ? $raw['lines'] : []) as $line) {
                        if (!is_array($line)) continue;
                        $line['projectId'] = isset($line['projectId']) && is_string($line['projectId']) && $line['projectId'] !== '' ? ($ctx->maps['project'][$line['projectId']] ?? '') : ($line['projectId'] ?? null);
                        $oldSource = is_array($line['sourceRollupIds'] ?? null) ? $line['sourceRollupIds'] : [];
                        $line['sourceRollupIds'] = $this->mapList($oldSource, $rollupMap);
                        foreach (['rateCardId'] as $refField) {
                            if (isset($line[$refField]) && is_string($line[$refField]) && $line[$refField] !== '') $line[$refField] = $ctx->plannedIds['skywriterRateCards'][$line[$refField]] ?? '';
                        }
                        $lines[] = $line;
                    }
                    $raw['lines'] = $lines;
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $draft = SkywriterInvoiceDraftDTO::fromArray($row);
                    $ctx->app->skywriterRepo->saveInvoiceDraft($draft);
                    if (isset($ctx->app->skywriterBillingService)) {
                        $approvalCtx = $ctx->auth->tenant->id === $ctx->targetTenantId
                            ? $ctx->auth
                            : $ctx->app->auth->contextForUser($ctx->auth->user, $ctx->targetTenantId);
                        $ctx->app->skywriterBillingService->queueTransferredInvoiceApproval($approvalCtx, $draft);
                    }
                },
            ),
        ];
    }

    /** @param array<string,mixed> $raw */
    private function mapSkywriterOwnership(array $raw, AppTransferContext $ctx): array
    {
        $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? $raw['createdBy'] ?? null, $ctx->maps['user']);
        $raw['ownerTeamId'] = $this->mapId($raw['ownerTeamId'] ?? null, $ctx->maps['group']);
        if (is_array($raw['sharedWith'] ?? null)) {
            $raw['sharedWith'] = array_values(array_filter(array_map(static function (mixed $share) use ($ctx): mixed {
                if (is_string($share)) {
                    return $ctx->maps['group'][$share] ?? null;
                }
                if (is_array($share) && isset($share['teamId']) && is_string($share['teamId'])) {
                    $mapped = $ctx->maps['group'][$share['teamId']] ?? null;
                    if ($mapped !== null) {
                        $share['teamId'] = $mapped;
                        return $share;
                    }
                }
                return null;
            }, $raw['sharedWith'])));
        }
        return $raw;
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

}
