/**
 * Data adapter for Skywriter slot components. Every Skywriter call is routed
 * through the framework projected method client; no legacy dataSource methods
 * or fallback path remain.
 */

export const SKYWRITER_DATA_CALLS = {
  "getSkywriterOverview": {
    "verb": "GET",
    "path": "/skywriter/overview",
    "args": []
  },
  "getSkywriterControlPlane": {
    "verb": "GET",
    "path": "/skywriter/control-plane",
    "args": [
      "params"
    ]
  },
  "refreshSkywriterControlPlane": {
    "verb": "POST",
    "path": "/skywriter/control-plane/refresh",
    "args": [
      "payload"
    ]
  },
  "failoverSkywriterControlPlane": {
    "verb": "POST",
    "path": "/skywriter/control-plane/failover",
    "args": [
      "payload"
    ]
  },
  "fenceSkywriterControlPlane": {
    "verb": "POST",
    "path": "/skywriter/control-plane/fence",
    "args": [
      "payload"
    ]
  },
  "unfenceSkywriterControlPlane": {
    "verb": "POST",
    "path": "/skywriter/control-plane/unfence",
    "args": [
      "payload"
    ]
  },
  "listSkywriterSites": {
    "verb": "GET",
    "path": "/skywriter/sites",
    "args": [
      "params"
    ]
  },
  "getSkywriterSite": {
    "verb": "GET",
    "path": "/skywriter/sites/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterSite": {
    "verb": "POST",
    "path": "/skywriter/sites",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterSite": {
    "verb": "PATCH",
    "path": "/skywriter/sites/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterSite": {
    "verb": "DELETE",
    "path": "/skywriter/sites/{id}",
    "args": [
      "id"
    ]
  },
  "fenceSkywriterSite": {
    "verb": "POST",
    "path": "/skywriter/sites/{id}/fence",
    "args": [
      "id",
      "payload"
    ]
  },
  "unfenceSkywriterSite": {
    "verb": "POST",
    "path": "/skywriter/sites/{id}/unfence",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterClusters": {
    "verb": "GET",
    "path": "/skywriter/clusters",
    "args": [
      "params"
    ]
  },
  "getSkywriterCluster": {
    "verb": "GET",
    "path": "/skywriter/clusters/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterCluster": {
    "verb": "POST",
    "path": "/skywriter/clusters",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterCluster": {
    "verb": "PATCH",
    "path": "/skywriter/clusters/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterCluster": {
    "verb": "DELETE",
    "path": "/skywriter/clusters/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterHosts": {
    "verb": "GET",
    "path": "/skywriter/hosts",
    "args": [
      "params"
    ]
  },
  "getSkywriterHost": {
    "verb": "GET",
    "path": "/skywriter/hosts/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterHost": {
    "verb": "PATCH",
    "path": "/skywriter/hosts/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterHost": {
    "verb": "DELETE",
    "path": "/skywriter/hosts/{id}",
    "args": [
      "id"
    ]
  },
  "transitionSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/transition",
    "args": [
      "id",
      "payload"
    ]
  },
  "enrollSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/enroll",
    "args": [
      "id",
      "payload"
    ]
  },
  "reimageSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/reimage",
    "args": [
      "id",
      "payload"
    ]
  },
  "retireSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/retire",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterCmdbLinks": {
    "verb": "GET",
    "path": "/skywriter/cmdb-links",
    "args": [
      "params"
    ]
  },
  "linkSkywriterHostCmdb": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/cmdb-link",
    "args": [
      "id",
      "payload"
    ]
  },
  "unlinkSkywriterHostCmdb": {
    "verb": "DELETE",
    "path": "/skywriter/hosts/{id}/cmdb-link",
    "args": [
      "id"
    ]
  },
  "reconcileSkywriterHostCmdb": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/cmdb-reconcile",
    "args": [
      "id",
      "payload"
    ]
  },
  "fenceSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/fence",
    "args": [
      "id",
      "payload"
    ]
  },
  "unfenceSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/unfence",
    "args": [
      "id",
      "payload"
    ]
  },
  "drainSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/drain",
    "args": [
      "id",
      "payload"
    ]
  },
  "evacuateSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/evacuate",
    "args": [
      "id",
      "payload"
    ]
  },
  "resumeSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/resume",
    "args": [
      "id",
      "payload"
    ]
  },
  "replaceSkywriterHost": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/replace",
    "args": [
      "id",
      "payload"
    ]
  },
  "rebalanceSkywriterCluster": {
    "verb": "POST",
    "path": "/skywriter/clusters/{id}/rebalance",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterHealingPolicies": {
    "verb": "GET",
    "path": "/skywriter/healing-policies",
    "args": [
      "params"
    ]
  },
  "getSkywriterHealingPolicy": {
    "verb": "GET",
    "path": "/skywriter/healing-policies/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterHealingPolicy": {
    "verb": "POST",
    "path": "/skywriter/healing-policies",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterHealingPolicy": {
    "verb": "PATCH",
    "path": "/skywriter/healing-policies/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterHealingPolicy": {
    "verb": "DELETE",
    "path": "/skywriter/healing-policies/{id}",
    "args": [
      "id"
    ]
  },
  "pauseSkywriterHealingPolicy": {
    "verb": "POST",
    "path": "/skywriter/healing-policies/{id}/pause",
    "args": [
      "id",
      "payload"
    ]
  },
  "resumeSkywriterHealingPolicy": {
    "verb": "POST",
    "path": "/skywriter/healing-policies/{id}/resume",
    "args": [
      "id",
      "payload"
    ]
  },
  "evaluateSkywriterHealing": {
    "verb": "POST",
    "path": "/skywriter/healing/evaluate",
    "args": [
      "payload"
    ]
  },
  "getSkywriterHealingStatus": {
    "verb": "GET",
    "path": "/skywriter/healing/status",
    "args": []
  },
  "setSkywriterHealingKillSwitch": {
    "verb": "POST",
    "path": "/skywriter/healing/kill-switch",
    "args": [
      "payload"
    ]
  },
  "listSkywriterHealingActions": {
    "verb": "GET",
    "path": "/skywriter/healing-actions",
    "args": [
      "params"
    ]
  },
  "getSkywriterHealingAction": {
    "verb": "GET",
    "path": "/skywriter/healing-actions/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterAlertRules": {
    "verb": "GET",
    "path": "/skywriter/alert-rules",
    "args": [
      "params"
    ]
  },
  "getSkywriterAlertRule": {
    "verb": "GET",
    "path": "/skywriter/alert-rules/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterAlertRule": {
    "verb": "POST",
    "path": "/skywriter/alert-rules",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterAlertRule": {
    "verb": "PATCH",
    "path": "/skywriter/alert-rules/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterAlertRule": {
    "verb": "DELETE",
    "path": "/skywriter/alert-rules/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterAlerts": {
    "verb": "GET",
    "path": "/skywriter/alerts",
    "args": [
      "params"
    ]
  },
  "getSkywriterAlert": {
    "verb": "GET",
    "path": "/skywriter/alerts/{id}",
    "args": [
      "id"
    ]
  },
  "acknowledgeSkywriterAlert": {
    "verb": "POST",
    "path": "/skywriter/alerts/{id}/acknowledge",
    "args": [
      "id",
      "payload"
    ]
  },
  "resolveSkywriterAlert": {
    "verb": "POST",
    "path": "/skywriter/alerts/{id}/resolve",
    "args": [
      "id",
      "payload"
    ]
  },
  "suppressSkywriterAlert": {
    "verb": "POST",
    "path": "/skywriter/alerts/{id}/suppress",
    "args": [
      "id",
      "payload"
    ]
  },
  "getSkywriterHealth": {
    "verb": "GET",
    "path": "/skywriter/health",
    "args": []
  },
  "evaluateSkywriterHealth": {
    "verb": "POST",
    "path": "/skywriter/health/evaluate",
    "args": [
      "payload"
    ]
  },
  "scanSkywriterHealth": {
    "verb": "POST",
    "path": "/skywriter/health/scan",
    "args": [
      "payload"
    ]
  },
  "listSkywriterBackupPolicies": {
    "verb": "GET",
    "path": "/skywriter/backup-policies",
    "args": [
      "params"
    ]
  },
  "getSkywriterBackupPolicy": {
    "verb": "GET",
    "path": "/skywriter/backup-policies/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterBackupPolicy": {
    "verb": "POST",
    "path": "/skywriter/backup-policies",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterBackupPolicy": {
    "verb": "PATCH",
    "path": "/skywriter/backup-policies/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterBackupPolicy": {
    "verb": "DELETE",
    "path": "/skywriter/backup-policies/{id}",
    "args": [
      "id"
    ]
  },
  "runSkywriterBackupPolicy": {
    "verb": "POST",
    "path": "/skywriter/backup-policies/{id}/backup",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterReplicationPolicies": {
    "verb": "GET",
    "path": "/skywriter/replication-policies",
    "args": [
      "params"
    ]
  },
  "getSkywriterReplicationPolicy": {
    "verb": "GET",
    "path": "/skywriter/replication-policies/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterReplicationPolicy": {
    "verb": "POST",
    "path": "/skywriter/replication-policies",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterReplicationPolicy": {
    "verb": "PATCH",
    "path": "/skywriter/replication-policies/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterReplicationPolicy": {
    "verb": "DELETE",
    "path": "/skywriter/replication-policies/{id}",
    "args": [
      "id"
    ]
  },
  "syncSkywriterReplicationPolicy": {
    "verb": "POST",
    "path": "/skywriter/replication-policies/{id}/sync",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterRestorePoints": {
    "verb": "GET",
    "path": "/skywriter/restore-points",
    "args": [
      "params"
    ]
  },
  "getSkywriterRestorePoint": {
    "verb": "GET",
    "path": "/skywriter/restore-points/{id}",
    "args": [
      "id"
    ]
  },
  "deleteSkywriterRestorePoint": {
    "verb": "DELETE",
    "path": "/skywriter/restore-points/{id}",
    "args": [
      "id"
    ]
  },
  "verifySkywriterRestorePoint": {
    "verb": "POST",
    "path": "/skywriter/restore-points/{id}/verify",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterRecoveryPlans": {
    "verb": "GET",
    "path": "/skywriter/recovery-plans",
    "args": [
      "params"
    ]
  },
  "getSkywriterRecoveryPlan": {
    "verb": "GET",
    "path": "/skywriter/recovery-plans/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterRecoveryPlan": {
    "verb": "PATCH",
    "path": "/skywriter/recovery-plans/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterRecoveryPlan": {
    "verb": "DELETE",
    "path": "/skywriter/recovery-plans/{id}",
    "args": [
      "id"
    ]
  },
  "drillSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans/{id}/drill",
    "args": [
      "id",
      "payload"
    ]
  },
  "failoverSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans/{id}/failover",
    "args": [
      "id",
      "payload"
    ]
  },
  "failbackSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans/{id}/failback",
    "args": [
      "id",
      "payload"
    ]
  },
  "executeSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans/{id}/execute",
    "args": [
      "id",
      "payload"
    ]
  },
  "approveSkywriterRecoveryPlan": {
    "verb": "POST",
    "path": "/skywriter/recovery-plans/{id}/approve",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterRecoveryRuns": {
    "verb": "GET",
    "path": "/skywriter/recovery-runs",
    "args": [
      "params"
    ]
  },
  "getSkywriterRecoveryRun": {
    "verb": "GET",
    "path": "/skywriter/recovery-runs/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterRollouts": {
    "verb": "GET",
    "path": "/skywriter/rollouts",
    "args": [
      "params"
    ]
  },
  "getSkywriterRollout": {
    "verb": "GET",
    "path": "/skywriter/rollouts/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterImageRollout": {
    "verb": "POST",
    "path": "/skywriter/host-images/{imageId}/rollouts",
    "args": [
      "imageId",
      "payload"
    ]
  },
  "previewSkywriterImageRollout": {
    "verb": "POST",
    "path": "/skywriter/host-images/{imageId}/rollouts/preview",
    "args": [
      "imageId",
      "payload"
    ]
  },
  "createSkywriterConfigRollout": {
    "verb": "POST",
    "path": "/skywriter/host-configs/{configId}/rollouts",
    "args": [
      "configId",
      "payload"
    ]
  },
  "previewSkywriterConfigRollout": {
    "verb": "POST",
    "path": "/skywriter/host-configs/{configId}/rollouts/preview",
    "args": [
      "configId",
      "payload"
    ]
  },
  "pauseSkywriterRollout": {
    "verb": "POST",
    "path": "/skywriter/rollouts/{id}/pause",
    "args": [
      "id",
      "payload"
    ]
  },
  "resumeSkywriterRollout": {
    "verb": "POST",
    "path": "/skywriter/rollouts/{id}/resume",
    "args": [
      "id",
      "payload"
    ]
  },
  "approveSkywriterRollout": {
    "verb": "POST",
    "path": "/skywriter/rollouts/{id}/approve",
    "args": [
      "id",
      "payload"
    ]
  },
  "abortSkywriterRollout": {
    "verb": "POST",
    "path": "/skywriter/rollouts/{id}/abort",
    "args": [
      "id",
      "payload"
    ]
  },
  "rollbackSkywriterRollout": {
    "verb": "POST",
    "path": "/skywriter/rollouts/{id}/rollback",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterRollout": {
    "verb": "DELETE",
    "path": "/skywriter/rollouts/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterHostImages": {
    "verb": "GET",
    "path": "/skywriter/host-images",
    "args": [
      "params"
    ]
  },
  "getSkywriterHostImage": {
    "verb": "GET",
    "path": "/skywriter/host-images/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterHostImage": {
    "verb": "POST",
    "path": "/skywriter/host-images",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterHostImage": {
    "verb": "PATCH",
    "path": "/skywriter/host-images/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterHostImage": {
    "verb": "DELETE",
    "path": "/skywriter/host-images/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterHostConfigs": {
    "verb": "GET",
    "path": "/skywriter/host-configs",
    "args": [
      "params"
    ]
  },
  "getSkywriterHostConfig": {
    "verb": "GET",
    "path": "/skywriter/host-configs/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterHostConfig": {
    "verb": "POST",
    "path": "/skywriter/host-configs",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterHostConfig": {
    "verb": "PATCH",
    "path": "/skywriter/host-configs/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterHostConfig": {
    "verb": "DELETE",
    "path": "/skywriter/host-configs/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterStorageClusters": {
    "verb": "GET",
    "path": "/skywriter/storage-clusters",
    "args": [
      "params"
    ]
  },
  "getSkywriterStorageCluster": {
    "verb": "GET",
    "path": "/skywriter/storage-clusters/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterStorageCluster": {
    "verb": "POST",
    "path": "/skywriter/storage-clusters",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterStorageCluster": {
    "verb": "PATCH",
    "path": "/skywriter/storage-clusters/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterStorageCluster": {
    "verb": "DELETE",
    "path": "/skywriter/storage-clusters/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterStoragePools": {
    "verb": "GET",
    "path": "/skywriter/storage-pools",
    "args": [
      "params"
    ]
  },
  "getSkywriterStoragePool": {
    "verb": "GET",
    "path": "/skywriter/storage-pools/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterStoragePool": {
    "verb": "POST",
    "path": "/skywriter/storage-pools",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterStoragePool": {
    "verb": "PATCH",
    "path": "/skywriter/storage-pools/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterStoragePool": {
    "verb": "DELETE",
    "path": "/skywriter/storage-pools/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterFabricProfiles": {
    "verb": "GET",
    "path": "/skywriter/fabric-profiles",
    "args": [
      "params"
    ]
  },
  "getSkywriterFabricProfile": {
    "verb": "GET",
    "path": "/skywriter/fabric-profiles/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterFabricProfile": {
    "verb": "POST",
    "path": "/skywriter/fabric-profiles",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterFabricProfile": {
    "verb": "PATCH",
    "path": "/skywriter/fabric-profiles/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterFabricProfile": {
    "verb": "DELETE",
    "path": "/skywriter/fabric-profiles/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterNetworks": {
    "verb": "GET",
    "path": "/skywriter/networks",
    "args": [
      "params"
    ]
  },
  "getSkywriterNetwork": {
    "verb": "GET",
    "path": "/skywriter/networks/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterNetwork": {
    "verb": "POST",
    "path": "/skywriter/networks",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterNetwork": {
    "verb": "PATCH",
    "path": "/skywriter/networks/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterNetwork": {
    "verb": "DELETE",
    "path": "/skywriter/networks/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterSubnets": {
    "verb": "GET",
    "path": "/skywriter/subnets",
    "args": [
      "params"
    ]
  },
  "getSkywriterSubnet": {
    "verb": "GET",
    "path": "/skywriter/subnets/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterSubnet": {
    "verb": "POST",
    "path": "/skywriter/subnets",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterSubnet": {
    "verb": "PATCH",
    "path": "/skywriter/subnets/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterSubnet": {
    "verb": "DELETE",
    "path": "/skywriter/subnets/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterVolumes": {
    "verb": "GET",
    "path": "/skywriter/volumes",
    "args": [
      "params"
    ]
  },
  "getSkywriterVolume": {
    "verb": "GET",
    "path": "/skywriter/volumes/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterVolume": {
    "verb": "POST",
    "path": "/skywriter/volumes",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterVolume": {
    "verb": "PATCH",
    "path": "/skywriter/volumes/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterVolume": {
    "verb": "DELETE",
    "path": "/skywriter/volumes/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "cloneSkywriterVolume": {
    "verb": "POST",
    "path": "/skywriter/volumes/{id}/clone",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterSnapshots": {
    "verb": "GET",
    "path": "/skywriter/snapshots",
    "args": [
      "params"
    ]
  },
  "getSkywriterSnapshot": {
    "verb": "GET",
    "path": "/skywriter/snapshots/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterSnapshot": {
    "verb": "POST",
    "path": "/skywriter/snapshots",
    "args": [
      "payload"
    ]
  },
  "deleteSkywriterSnapshot": {
    "verb": "DELETE",
    "path": "/skywriter/snapshots/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterQuotas": {
    "verb": "GET",
    "path": "/skywriter/quotas",
    "args": [
      "params"
    ]
  },
  "listSkywriterUsage": {
    "verb": "GET",
    "path": "/skywriter/usage",
    "args": [
      "params"
    ]
  },
  "getSkywriterUsageRollup": {
    "verb": "GET",
    "path": "/skywriter/usage/{id}",
    "args": [
      "id"
    ]
  },
  "getSkywriterQuota": {
    "verb": "GET",
    "path": "/skywriter/quotas/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterQuota": {
    "verb": "POST",
    "path": "/skywriter/quotas",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterQuota": {
    "verb": "PATCH",
    "path": "/skywriter/quotas/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterQuota": {
    "verb": "DELETE",
    "path": "/skywriter/quotas/{id}",
    "args": [
      "id"
    ]
  },
  "evaluateSkywriterQuota": {
    "verb": "POST",
    "path": "/skywriter/quotas/{id}/evaluate",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterIpAllocations": {
    "verb": "GET",
    "path": "/skywriter/ip-allocations",
    "args": [
      "params"
    ]
  },
  "getSkywriterIpAllocation": {
    "verb": "GET",
    "path": "/skywriter/ip-allocations/{id}",
    "args": [
      "id"
    ]
  },
  "allocateSkywriterIp": {
    "verb": "POST",
    "path": "/skywriter/ip-allocations",
    "args": [
      "payload"
    ]
  },
  "releaseSkywriterIp": {
    "verb": "POST",
    "path": "/skywriter/ip-allocations/{id}/release",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterIpAllocation": {
    "verb": "DELETE",
    "path": "/skywriter/ip-allocations/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterNetworkAcls": {
    "verb": "GET",
    "path": "/skywriter/network-acls",
    "args": [
      "params"
    ]
  },
  "getSkywriterNetworkAcl": {
    "verb": "GET",
    "path": "/skywriter/network-acls/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterNetworkAcl": {
    "verb": "POST",
    "path": "/skywriter/network-acls",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterNetworkAcl": {
    "verb": "PATCH",
    "path": "/skywriter/network-acls/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterNetworkAcl": {
    "verb": "DELETE",
    "path": "/skywriter/network-acls/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterVmSpecs": {
    "verb": "GET",
    "path": "/skywriter/vm-specs",
    "args": [
      "params"
    ]
  },
  "getSkywriterVmSpec": {
    "verb": "GET",
    "path": "/skywriter/vm-specs/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterVmSpec": {
    "verb": "POST",
    "path": "/skywriter/vm-specs",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterVmSpec": {
    "verb": "PATCH",
    "path": "/skywriter/vm-specs/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterVmSpec": {
    "verb": "DELETE",
    "path": "/skywriter/vm-specs/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterVmPools": {
    "verb": "GET",
    "path": "/skywriter/vm-pools",
    "args": [
      "params"
    ]
  },
  "getSkywriterVmPool": {
    "verb": "GET",
    "path": "/skywriter/vm-pools/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterVmPool": {
    "verb": "POST",
    "path": "/skywriter/vm-pools",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterVmPool": {
    "verb": "PATCH",
    "path": "/skywriter/vm-pools/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterVmPool": {
    "verb": "DELETE",
    "path": "/skywriter/vm-pools/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterIsos": {
    "verb": "GET",
    "path": "/skywriter/isos",
    "args": [
      "params"
    ]
  },
  "getSkywriterIso": {
    "verb": "GET",
    "path": "/skywriter/isos/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterIso": {
    "verb": "POST",
    "path": "/skywriter/isos",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterIso": {
    "verb": "PATCH",
    "path": "/skywriter/isos/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterIso": {
    "verb": "DELETE",
    "path": "/skywriter/isos/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterTemplates": {
    "verb": "GET",
    "path": "/skywriter/templates",
    "args": [
      "params"
    ]
  },
  "listSkywriterGuestImages": {
    "verb": "GET",
    "path": "/skywriter/guest-images",
    "args": [
      "params"
    ]
  },
  "getSkywriterGuestImage": {
    "verb": "GET",
    "path": "/skywriter/guest-images/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterGuestImage": {
    "verb": "POST",
    "path": "/skywriter/guest-images",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterGuestImage": {
    "verb": "PATCH",
    "path": "/skywriter/guest-images/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterGuestImage": {
    "verb": "DELETE",
    "path": "/skywriter/guest-images/{id}",
    "args": [
      "id"
    ]
  },
  "previewSkywriterCloudInit": {
    "verb": "POST",
    "path": "/skywriter/cloud-init/preview",
    "args": [
      "payload"
    ]
  },
  "getSkywriterTemplate": {
    "verb": "GET",
    "path": "/skywriter/templates/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterTemplate": {
    "verb": "POST",
    "path": "/skywriter/templates",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterTemplate": {
    "verb": "PATCH",
    "path": "/skywriter/templates/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterTemplate": {
    "verb": "DELETE",
    "path": "/skywriter/templates/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "cloneSkywriterVmFromTemplate": {
    "verb": "POST",
    "path": "/skywriter/templates/{id}/clone",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterVms": {
    "verb": "GET",
    "path": "/skywriter/virtual-machines",
    "args": [
      "params"
    ]
  },
  "getSkywriterVm": {
    "verb": "GET",
    "path": "/skywriter/virtual-machines/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterVm": {
    "verb": "PATCH",
    "path": "/skywriter/virtual-machines/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterVm": {
    "verb": "DELETE",
    "path": "/skywriter/virtual-machines/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "startSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/start",
    "args": [
      "id",
      "payload"
    ]
  },
  "stopSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/stop",
    "args": [
      "id",
      "payload"
    ]
  },
  "restartSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/restart",
    "args": [
      "id",
      "payload"
    ]
  },
  "cloneSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/clone",
    "args": [
      "id",
      "payload"
    ]
  },
  "snapshotSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/snapshot",
    "args": [
      "id",
      "payload"
    ]
  },
  "convertSkywriterVmToTemplate": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/template",
    "args": [
      "id",
      "payload"
    ]
  },
  "requestSkywriterConsole": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/console",
    "args": [
      "id",
      "payload"
    ]
  },
  "migrateSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/migrate",
    "args": [
      "id",
      "payload"
    ]
  },
  "evacuateSkywriterVm": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/evacuate",
    "args": [
      "id",
      "payload"
    ]
  },
  "linkSkywriterVmCmdb": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/cmdb-link",
    "args": [
      "id",
      "payload"
    ]
  },
  "unlinkSkywriterVmCmdb": {
    "verb": "DELETE",
    "path": "/skywriter/virtual-machines/{id}/cmdb-link",
    "args": [
      "id"
    ]
  },
  "reconcileSkywriterVmCmdb": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/cmdb-reconcile",
    "args": [
      "id",
      "payload"
    ]
  },
  "attachSkywriterVmVolume": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/volumes",
    "args": [
      "id",
      "payload"
    ]
  },
  "detachSkywriterVmVolume": {
    "verb": "DELETE",
    "path": "/skywriter/virtual-machines/{id}/volumes/{volumeId}",
    "args": [
      "id",
      "volumeId"
    ]
  },
  "attachSkywriterVmNetwork": {
    "verb": "POST",
    "path": "/skywriter/virtual-machines/{id}/networks",
    "args": [
      "id",
      "payload"
    ]
  },
  "detachSkywriterVmNetwork": {
    "verb": "DELETE",
    "path": "/skywriter/virtual-machines/{id}/networks/{networkId}",
    "args": [
      "id",
      "networkId"
    ]
  },
  "listSkywriterConsoleSessions": {
    "verb": "GET",
    "path": "/skywriter/console-sessions",
    "args": [
      "params"
    ]
  },
  "getSkywriterConsoleSession": {
    "verb": "GET",
    "path": "/skywriter/console-sessions/{id}",
    "args": [
      "id"
    ]
  },
  "startSkywriterConsoleSession": {
    "verb": "POST",
    "path": "/skywriter/console-sessions/{id}/start",
    "args": [
      "id",
      "payload"
    ]
  },
  "endSkywriterConsoleSession": {
    "verb": "POST",
    "path": "/skywriter/console-sessions/{id}/end",
    "args": [
      "id"
    ]
  },
  "decideSkywriterOperationApproval": {
    "verb": "POST",
    "path": "/skywriter/operations/{id}/approval",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterLeases": {
    "verb": "GET",
    "path": "/skywriter/leases",
    "args": [
      "params"
    ]
  },
  "releaseSkywriterLease": {
    "verb": "POST",
    "path": "/skywriter/leases/{id}/release",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterSecretRefs": {
    "verb": "GET",
    "path": "/skywriter/secret-refs",
    "args": [
      "params"
    ]
  },
  "getSkywriterSecretRef": {
    "verb": "GET",
    "path": "/skywriter/secret-refs/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterSecretRef": {
    "verb": "POST",
    "path": "/skywriter/secret-refs",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterSecretRef": {
    "verb": "PATCH",
    "path": "/skywriter/secret-refs/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deactivateSkywriterSecretRef": {
    "verb": "DELETE",
    "path": "/skywriter/secret-refs/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterOperations": {
    "verb": "GET",
    "path": "/skywriter/operations",
    "args": [
      "params"
    ]
  },
  "getSkywriterOperation": {
    "verb": "GET",
    "path": "/skywriter/operations/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterOperation": {
    "verb": "POST",
    "path": "/skywriter/operations",
    "args": [
      "payload"
    ]
  },
  "cancelSkywriterOperation": {
    "verb": "POST",
    "path": "/skywriter/operations/{id}/cancel",
    "args": [
      "id"
    ]
  },
  "retrySkywriterOperation": {
    "verb": "POST",
    "path": "/skywriter/operations/{id}/retry",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterPlans": {
    "verb": "GET",
    "path": "/skywriter/plans",
    "args": [
      "params"
    ]
  },
  "getSkywriterPlan": {
    "verb": "GET",
    "path": "/skywriter/plans/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans",
    "args": [
      "payload"
    ]
  },
  "previewSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/preview",
    "args": [
      "payload"
    ]
  },
  "decideSkywriterPlanApproval": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/approval",
    "args": [
      "id",
      "payload"
    ]
  },
  "pauseSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/pause",
    "args": [
      "id"
    ]
  },
  "resumeSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/resume",
    "args": [
      "id"
    ]
  },
  "cancelSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/cancel",
    "args": [
      "id"
    ]
  },
  "retrySkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/retry",
    "args": [
      "id",
      "payload"
    ]
  },
  "rollbackSkywriterPlan": {
    "verb": "POST",
    "path": "/skywriter/plans/{id}/rollback",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterSiteCells": {
    "verb": "GET",
    "path": "/skywriter/site-cells",
    "args": [
      "params"
    ]
  },
  "getSkywriterSiteCell": {
    "verb": "GET",
    "path": "/skywriter/site-cells/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterSiteCell": {
    "verb": "PATCH",
    "path": "/skywriter/site-cells/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "enrollSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/enroll",
    "args": [
      "id",
      "payload"
    ]
  },
  "rotateSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/rotate",
    "args": [
      "id",
      "payload"
    ]
  },
  "revokeSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/revoke",
    "args": [
      "id",
      "payload"
    ]
  },
  "heartbeatSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/heartbeat",
    "args": [
      "id",
      "payload"
    ]
  },
  "refreshSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/refresh",
    "args": [
      "id",
      "payload"
    ]
  },
  "syncSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/sync",
    "args": [
      "id",
      "payload"
    ]
  },
  "relayAckSkywriterSiteCell": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/relay-ack",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterSiteSnapshots": {
    "verb": "GET",
    "path": "/skywriter/sites/{siteId}/snapshots",
    "args": [
      "siteId"
    ]
  },
  "getSkywriterSiteSnapshot": {
    "verb": "GET",
    "path": "/skywriter/sites/{siteId}/snapshots/{snapshotId}",
    "args": [
      "siteId",
      "snapshotId"
    ]
  },
  "createSkywriterSiteSnapshot": {
    "verb": "POST",
    "path": "/skywriter/sites/{siteId}/snapshots",
    "args": [
      "siteId",
      "payload"
    ]
  },
  "verifySkywriterSiteSnapshot": {
    "verb": "POST",
    "path": "/skywriter/sites/{siteId}/snapshots/{snapshotId}/verify",
    "args": [
      "siteId",
      "snapshotId",
      "payload"
    ]
  },
  "listSkywriterObservations": {
    "verb": "GET",
    "path": "/skywriter/observations",
    "args": [
      "params"
    ]
  },
  "getSkywriterObservation": {
    "verb": "GET",
    "path": "/skywriter/observations/{id}",
    "args": [
      "id"
    ]
  },
  "getSkywriterAuditLog": {
    "verb": "GET",
    "path": "/skywriter/audit-log",
    "args": [
      "params"
    ]
  },
  "getSkywriterProviderHealth": {
    "verb": "GET",
    "path": "/skywriter/provider/health",
    "args": []
  },
  "getSkywriterProviderCapabilities": {
    "verb": "GET",
    "path": "/skywriter/provider/capabilities",
    "args": []
  },
  "listSkywriterEnrollments": {
    "verb": "GET",
    "path": "/skywriter/enrollments",
    "args": [
      "params"
    ]
  },
  "getSkywriterEnrollment": {
    "verb": "GET",
    "path": "/skywriter/enrollments/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterEnrollment": {
    "verb": "POST",
    "path": "/skywriter/enrollments",
    "args": [
      "payload"
    ]
  },
  "claimSkywriterEnrollment": {
    "verb": "POST",
    "path": "/skywriter/enrollments/claim",
    "args": [
      "payload"
    ]
  },
  "rotateSkywriterEnrollment": {
    "verb": "POST",
    "path": "/skywriter/enrollments/{id}/rotate",
    "args": [
      "id",
      "payload"
    ]
  },
  "revokeSkywriterEnrollment": {
    "verb": "POST",
    "path": "/skywriter/enrollments/{id}/revoke",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterEnrollment": {
    "verb": "DELETE",
    "path": "/skywriter/enrollments/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterIdentityCredentials": {
    "verb": "GET",
    "path": "/skywriter/identity-credentials",
    "args": [
      "params"
    ]
  },
  "getSkywriterIdentityCredential": {
    "verb": "GET",
    "path": "/skywriter/identity-credentials/{id}",
    "args": [
      "id"
    ]
  },
  "rotateSkywriterSiteCellCredential": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/rotate-credential",
    "args": [
      "id",
      "payload"
    ]
  },
  "revokeSkywriterSiteCellCredential": {
    "verb": "POST",
    "path": "/skywriter/site-cells/{id}/revoke-credential",
    "args": [
      "id",
      "payload"
    ]
  },
  "rotateSkywriterHostCredential": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/rotate-credential",
    "args": [
      "id",
      "payload"
    ]
  },
  "revokeSkywriterHostCredential": {
    "verb": "POST",
    "path": "/skywriter/hosts/{id}/revoke-credential",
    "args": [
      "id",
      "payload"
    ]
  },
  "getSkywriterConsoleSigningKey": {
    "verb": "GET",
    "path": "/skywriter/console-signing-key",
    "args": []
  },
  "rotateSkywriterConsoleSigningKey": {
    "verb": "POST",
    "path": "/skywriter/console-signing-key/rotate",
    "args": [
      "payload"
    ]
  },
  "revokeSkywriterConsoleSigningKey": {
    "verb": "POST",
    "path": "/skywriter/console-signing-key/revoke",
    "args": [
      "payload"
    ]
  },
  "getSkywriterProductionReadiness": {
    "verb": "GET",
    "path": "/skywriter/production-readiness",
    "args": []
  },
  "listSkywriterRateCards": {
    "verb": "GET",
    "path": "/skywriter/rate-cards",
    "args": [
      "params"
    ]
  },
  "getSkywriterRateCard": {
    "verb": "GET",
    "path": "/skywriter/rate-cards/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterRateCard": {
    "verb": "POST",
    "path": "/skywriter/rate-cards",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterRateCard": {
    "verb": "PATCH",
    "path": "/skywriter/rate-cards/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterRateCard": {
    "verb": "DELETE",
    "path": "/skywriter/rate-cards/{id}",
    "args": [
      "id"
    ]
  },
  "decideSkywriterRateCardApproval": {
    "verb": "POST",
    "path": "/skywriter/rate-cards/{id}/approval",
    "args": [
      "id",
      "payload"
    ]
  },
  "listSkywriterBillingAccounts": {
    "verb": "GET",
    "path": "/skywriter/billing-accounts",
    "args": [
      "params"
    ]
  },
  "getSkywriterBillingAccount": {
    "verb": "GET",
    "path": "/skywriter/billing-accounts/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterBillingAccount": {
    "verb": "POST",
    "path": "/skywriter/billing-accounts",
    "args": [
      "payload"
    ]
  },
  "updateSkywriterBillingAccount": {
    "verb": "PATCH",
    "path": "/skywriter/billing-accounts/{id}",
    "args": [
      "id",
      "payload"
    ]
  },
  "deleteSkywriterBillingAccount": {
    "verb": "DELETE",
    "path": "/skywriter/billing-accounts/{id}",
    "args": [
      "id"
    ]
  },
  "listSkywriterInvoiceDrafts": {
    "verb": "GET",
    "path": "/skywriter/invoice-drafts",
    "args": [
      "params"
    ]
  },
  "getSkywriterInvoiceDraft": {
    "verb": "GET",
    "path": "/skywriter/invoice-drafts/{id}",
    "args": [
      "id"
    ]
  },
  "createSkywriterInvoiceDraft": {
    "verb": "POST",
    "path": "/skywriter/invoice-drafts",
    "args": [
      "payload"
    ]
  },
  "decideSkywriterInvoiceDraftApproval": {
    "verb": "POST",
    "path": "/skywriter/invoice-drafts/{id}/approval",
    "args": [
      "id",
      "payload"
    ]
  },
  "exportSkywriterInvoiceDraft": {
    "verb": "POST",
    "path": "/skywriter/invoice-drafts/{id}/export",
    "args": [
      "id",
      "payload"
    ]
  },
  "voidSkywriterInvoiceDraft": {
    "verb": "POST",
    "path": "/skywriter/invoice-drafts/{id}/void",
    "args": [
      "id",
      "payload"
    ]
  },
  "getSkywriterBillingShowback": {
    "verb": "GET",
    "path": "/skywriter/billing/showback",
    "args": [
      "params"
    ]
  },
  "getSkywriterSettings": {
    "verb": "GET",
    "path": "/skywriter/settings",
    "args": []
  },
  "saveSkywriterSettings": {
    "verb": "PATCH",
    "path": "/skywriter/settings",
    "args": [
      "payload"
    ]
  }
};

let activeApi = null;

export function setSkywriterDataContext(api) {
  activeApi = api || null;
}

export function clearSkywriterDataContext() {
  activeApi = null;
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function methodRegex(path) {
  const names = [];
  const source = String(path || '').split('/').map((part) => {
    const match = /^\{([A-Za-z0-9_]+)\}$/.exec(part);
    if (match) {
      names.push(match[1]);
      return '([^/]+)';
    }
    return escapeRegExp(part);
  }).join('/');
  return { regex: new RegExp('^' + source + '$'), names };
}

function resolveProjectedMethod(api, verb, path) {
  const app = api?.methodClient?.projection?.apps?.skywriter;
  if (!app || !app.objects) return null;
  for (const object of Object.values(app.objects)) {
    for (const method of Object.values(object?.methods || {})) {
      if (String(method?.httpMethod || '').toUpperCase() !== verb) continue;
      const matcher = methodRegex(method.path);
      const match = matcher.regex.exec(path);
      if (!match) continue;
      const params = {};
      matcher.names.forEach((name, index) => { params[name] = decodeURIComponent(match[index + 1] || ''); });
      return { objectId: object.id, method, params };
    }
  }
  return null;
}

async function invokeProjected(api, name, args) {
  const call = CALLS[name];
  if (!call) return { handled: false };
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = call.verb === 'GET' && Array.isArray(call.args) && call.args.includes('params') ? (argsObj.params || {}) : {};
  let body;
  if (call.verb !== 'GET' && call.verb !== 'HEAD') {
    if (Array.isArray(call.args) && call.args.includes('payload')) {
      body = argsObj.payload === undefined ? {} : argsObj.payload;
    } else if (Array.isArray(call.args) && call.args[call.args.length - 1] === 'payload') {
      body = argsObj.payload === undefined ? {} : argsObj.payload;
    } else {
      body = {};
    }
  }
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('skywriter', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
  });
  const data = payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  return { handled: true, data };
}

export const skywriterDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    return async (...args) => {
      if (!activeApi || !SKYWRITER_DATA_CALLS[prop]) {
        throw new Error('Unknown Skywriter data source method: ' + prop);
      }
      const result = await invokeProjected(activeApi, prop, args);
      if (!result.handled) return undefined;
      return result.data;
    };
  },
});

const CALLS = SKYWRITER_DATA_CALLS;
