<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\PlatformControlClientInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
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
 * JSON persistence for Skywriter. Fleet sites are written to the platform
 * control document `skywriter_fleet.json`; tenant operations/observations live
 * in app-routed tenant documents under apps/skywriter/.
 */
final class JsonSkywriterRepository implements SkywriterRepositoryInterface
{
    public const FLEET_FILE = 'skywriter_fleet.json';
    public const OPERATIONS_FILE = 'skywriter_operations.json';
    public const PLANS_FILE = 'skywriter_plans.json';
    public const OBSERVATIONS_FILE = 'skywriter_observations.json';
    public const CALLBACK_RECEIPTS_FILE = 'skywriter_callback_receipts.json';
    public const VOLUMES_FILE = 'skywriter_volumes.json';
    public const SNAPSHOTS_FILE = 'skywriter_snapshots.json';
    public const QUOTAS_FILE = 'skywriter_quotas.json';
    public const IP_ALLOCATIONS_FILE = 'skywriter_ip_allocations.json';
    public const NETWORK_ACLS_FILE = 'skywriter_network_acls.json';
    public const VM_SPECS_FILE = 'skywriter_vm_specs.json';
    public const VM_POOLS_FILE = 'skywriter_vm_pools.json';
    public const VMS_FILE = 'skywriter_vms.json';
    public const HEALING_POLICIES_FILE = 'skywriter_healing_policies.json';
    public const HEALING_ACTIONS_FILE = 'skywriter_healing_actions.json';
    public const ROLLOUTS_FILE = 'skywriter_rollouts.json';
    public const ALERT_RULES_FILE = 'skywriter_alert_rules.json';
    public const ALERTS_FILE = 'skywriter_alerts.json';
    public const CMDB_LINKS_FILE = 'skywriter_cmdb_links.json';
    public const BACKUP_POLICIES_FILE = 'skywriter_backup_policies.json';
    public const REPLICATION_POLICIES_FILE = 'skywriter_replication_policies.json';
    public const RESTORE_POINTS_FILE = 'skywriter_restore_points.json';
    public const RECOVERY_PLANS_FILE = 'skywriter_recovery_plans.json';
    public const RECOVERY_RUNS_FILE = 'skywriter_recovery_runs.json';
    public const TEMPLATES_FILE = 'skywriter_templates.json';
    public const ISOS_FILE = 'skywriter_isos.json';
    public const GUEST_IMAGES_FILE = 'skywriter_guest_images.json';
    public const CONSOLE_SESSIONS_FILE = 'skywriter_console_sessions.json';
    public const LEASES_FILE = 'skywriter_leases.json';
    public const SECRET_REFS_FILE = 'skywriter_secret_refs.json';
    public const USAGE_RECORDS_FILE = 'skywriter_usage_records.json';
    public const USAGE_ROLLUPS_FILE = 'skywriter_usage_rollups.json';
    public const RATE_CARDS_FILE = 'skywriter_rate_cards.json';
    public const BILLING_ACCOUNTS_FILE = 'skywriter_billing_accounts.json';
    public const INVOICE_DRAFTS_FILE = 'skywriter_invoice_drafts.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PlatformControlClientInterface $platformControl,
    ) {
    }

    public function sites(): array
    {
        $doc = $this->platformControl->readControl(self::FLEET_FILE, self::DEFAULT_DOC);
        $sites = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (is_array($item) && ($item['id'] ?? '') !== '') {
                $sites[] = SkywriterSiteDTO::fromArray($item);
            }
        }
        usort($sites, static fn (SkywriterSiteDTO $a, SkywriterSiteDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $sites;
    }

    public function findSite(string $id): ?SkywriterSiteDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->sites() as $site) {
            if ($site->id === $id) {
                return $site;
            }
        }
        return null;
    }

    public function saveSite(SkywriterSiteDTO $site): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($site): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $site->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $site->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteSite(string $id): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    public function controlPlane(): ?SkywriterControlPlaneDTO
    {
        $doc = $this->platformControl->readControl(self::FLEET_FILE, self::DEFAULT_DOC);
        $row = $doc['control_plane'] ?? null;
        return is_array($row) && $row !== [] ? SkywriterControlPlaneDTO::fromArray($row) : null;
    }

    public function saveControlPlane(SkywriterControlPlaneDTO $controlPlane): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($controlPlane): void {
            $doc['version'] = max(1, (int) ($doc['version'] ?? 1));
            $doc['control_plane'] = $controlPlane->toArray();
        }, self::DEFAULT_DOC);
    }

    public function siteCells(): array
    {
        $cells = [];
        foreach ($this->fleetRows('site_cells') as $row) {
            if (($row['id'] ?? '') !== '') {
                $cells[] = SkywriterSiteCellDTO::fromArray($row);
            }
        }
        usort($cells, static fn (SkywriterSiteCellDTO $a, SkywriterSiteCellDTO $b): int => strnatcasecmp($a->name . ' ' . $a->id, $b->name . ' ' . $b->id));
        return $cells;
    }

    public function findSiteCell(string $id): ?SkywriterSiteCellDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->siteCells() as $cell) {
            if ($cell->id === $id) {
                return $cell;
            }
        }
        return null;
    }

    public function saveSiteCell(SkywriterSiteCellDTO $cell): void
    {
        $this->saveFleetRow('site_cells', $cell->id, $cell->toArray());
    }

    public function deleteSiteCell(string $id): void
    {
        $this->deleteFleetRow('site_cells', $id);
    }

    public function siteSnapshots(string $siteId = ''): array
    {
        $siteId = trim($siteId);
        $snapshots = [];
        foreach ($this->fleetRows('site_snapshots') as $row) {
            if (($row['id'] ?? '') !== '' && ($siteId === '' || (string) ($row['siteId'] ?? '') === $siteId)) {
                $snapshots[] = SkywriterSiteSnapshotDTO::fromArray($row);
            }
        }
        usort($snapshots, static fn (SkywriterSiteSnapshotDTO $a, SkywriterSiteSnapshotDTO $b): int => [$b->generation, $b->createdAt, $b->id] <=> [$a->generation, $a->createdAt, $a->id]);
        return $snapshots;
    }

    public function findSiteSnapshot(string $id): ?SkywriterSiteSnapshotDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->siteSnapshots() as $snapshot) {
            if ($snapshot->id === $id) {
                return $snapshot;
            }
        }
        return null;
    }

    public function findSiteSnapshotForSite(string $siteId, string $id): ?SkywriterSiteSnapshotDTO
    {
        $snapshot = $this->findSiteSnapshot($id);
        return $snapshot !== null && $snapshot->siteId === trim($siteId) ? $snapshot : null;
    }

    public function saveSiteSnapshot(SkywriterSiteSnapshotDTO $snapshot, int $maxPerSite = 50): void
    {
        $maxPerSite = max(1, min(500, $maxPerSite));
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($snapshot, $maxPerSite): void {
            $doc['version'] = 1;
            $items = is_array($doc['site_snapshots'] ?? null) ? $doc['site_snapshots'] : [];
            $row = $snapshot->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $snapshot->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $siteRows = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => is_array($item) && (string) ($item['siteId'] ?? '') === $snapshot->siteId
            ));
            if (count($siteRows) > $maxPerSite) {
                usort($siteRows, static fn (array $a, array $b): int => [(int) ($b['generation'] ?? 0), (string) ($b['createdAt'] ?? ''), (string) ($b['id'] ?? '')] <=> [(int) ($a['generation'] ?? 0), (string) ($a['createdAt'] ?? ''), (string) ($a['id'] ?? '')]);
                $keep = array_slice($siteRows, 0, $maxPerSite);
                $keepIds = array_flip(array_map(static fn (array $row): string => (string) ($row['id'] ?? ''), $keep));
                $items = array_values(array_filter(
                    $items,
                    static fn (mixed $item): bool => !is_array($item)
                        || (string) ($item['siteId'] ?? '') !== $snapshot->siteId
                        || isset($keepIds[(string) ($item['id'] ?? '')])
                ));
            }
            $doc['site_snapshots'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteSiteSnapshot(string $siteId, string $id): void
    {
        $siteId = trim($siteId);
        $id = trim($id);
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($siteId, $id): void {
            $items = is_array($doc['site_snapshots'] ?? null) ? $doc['site_snapshots'] : [];
            $doc['site_snapshots'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id && ($siteId === '' || (string) ($item['siteId'] ?? '') === $siteId))
            ));
        }, self::DEFAULT_DOC);
    }

    /** @return SkywriterSiteEnrollmentDTO[] */
    public function enrollments(): array
    {
        $out = [];
        foreach ($this->fleetRows('enrollments') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterSiteEnrollmentDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterSiteEnrollmentDTO $a, SkywriterSiteEnrollmentDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findEnrollment(string $id): ?SkywriterSiteEnrollmentDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->enrollments() as $row) { if ($row->id === $id) return $row; }
        return null;
    }

    public function findEnrollmentByTokenHash(string $tokenHash): ?SkywriterSiteEnrollmentDTO
    {
        $tokenHash = trim($tokenHash);
        if ($tokenHash === '') return null;
        foreach ($this->enrollments() as $row) { if ($row->tokenHash !== '' && hash_equals($row->tokenHash, $tokenHash)) return $row; }
        return null;
    }

    public function saveEnrollment(SkywriterSiteEnrollmentDTO $enrollment): void
    {
        $this->saveFleetRow('enrollments', $enrollment->id, $enrollment->toArray());
    }

    public function deleteEnrollment(string $id): void
    {
        $this->deleteFleetRow('enrollments', trim($id));
    }

    /** @return SkywriterCredentialIdentityDTO[] */
    public function identityCredentials(): array
    {
        $out = [];
        foreach ($this->fleetRows('identity_credentials') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterCredentialIdentityDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterCredentialIdentityDTO $a, SkywriterCredentialIdentityDTO $b): int => strcmp($b->updatedAt, $a->updatedAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findIdentityCredential(string $id): ?SkywriterCredentialIdentityDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->identityCredentials() as $row) { if ($row->id === $id) return $row; }
        return null;
    }

    public function findIdentityCredentialByTarget(string $targetType, string $targetId): ?SkywriterCredentialIdentityDTO
    {
        $targetType = trim($targetType); $targetId = trim($targetId);
        if ($targetType === '' || $targetId === '') return null;
        foreach ($this->identityCredentials() as $row) {
            if ($row->targetType === $targetType && $row->targetId === $targetId) return $row;
        }
        return null;
    }

    public function saveIdentityCredential(SkywriterCredentialIdentityDTO $credential): void
    {
        $this->saveFleetRow('identity_credentials', $credential->id, $credential->toArray());
    }

    public function deleteIdentityCredential(string $id): void
    {
        $this->deleteFleetRow('identity_credentials', trim($id));
    }

    public function clusters(): array
    {
        $clusters = [];
        foreach ($this->fleetRows('clusters') as $row) {
            if (($row['id'] ?? '') !== '') {
                $clusters[] = SkywriterClusterDTO::fromArray($row);
            }
        }
        usort($clusters, static fn (SkywriterClusterDTO $a, SkywriterClusterDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $clusters;
    }

    public function findCluster(string $id): ?SkywriterClusterDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->clusters() as $cluster) {
            if ($cluster->id === $id) {
                return $cluster;
            }
        }
        return null;
    }

    public function saveCluster(SkywriterClusterDTO $cluster): void
    {
        $this->saveFleetRow('clusters', $cluster->id, $cluster->toArray());
    }

    public function deleteCluster(string $id): void
    {
        $this->deleteFleetRow('clusters', $id);
    }

    /** @return SkywriterRolloutDTO[] */
    public function rolloutsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::ROLLOUTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterRolloutDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRolloutDTO $a, SkywriterRolloutDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findRollout(string $tenantId, string $id): ?SkywriterRolloutDTO
    {
        foreach ($this->rolloutsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveRollout(SkywriterRolloutDTO $rollout): void
    {
        $this->saveTenantRow($rollout->tenantId, self::ROLLOUTS_FILE, $rollout->id, $rollout->toArray());
    }

    public function deleteRollout(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::ROLLOUTS_FILE, trim($id));
    }

    /** @return SkywriterAlertRuleDTO[] */
    public function platformAlertRules(): array
    {
        $out = [];
        foreach ($this->fleetRows('alert_rules') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterAlertRuleDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterAlertRuleDTO $a, SkywriterAlertRuleDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findPlatformAlertRule(string $id): ?SkywriterAlertRuleDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformAlertRules() as $row) { if ($row->id === $id) return $row; }
        return null;
    }

    public function savePlatformAlertRule(SkywriterAlertRuleDTO $rule): void
    {
        $data = $rule->toArray(); $data['tenantId'] = '';
        $this->saveFleetRow('alert_rules', $rule->id, $data);
    }

    public function deletePlatformAlertRule(string $id): void
    {
        $this->deleteFleetRow('alert_rules', trim($id));
    }

    /** @return SkywriterAlertRuleDTO[] */
    public function alertRulesForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::ALERT_RULES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterAlertRuleDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterAlertRuleDTO $a, SkywriterAlertRuleDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findAlertRule(string $tenantId, string $id): ?SkywriterAlertRuleDTO
    {
        foreach ($this->alertRulesForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveAlertRule(SkywriterAlertRuleDTO $rule): void
    {
        $this->saveTenantRow($rule->tenantId, self::ALERT_RULES_FILE, $rule->id, $rule->toArray());
    }

    public function deleteAlertRule(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::ALERT_RULES_FILE, trim($id));
    }

    /** @return SkywriterAlertDTO[] */
    public function platformAlerts(): array
    {
        $out = [];
        foreach ($this->fleetRows('alerts') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterAlertDTO::fromArray($row);
        }
        return $this->sortAlerts($out);
    }

    public function findPlatformAlert(string $id): ?SkywriterAlertDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformAlerts() as $row) { if ($row->id === $id) return $row; }
        return null;
    }

    public function savePlatformAlert(SkywriterAlertDTO $alert, int $maxStored = 500): void
    {
        $maxStored = max(1, min(5000, $maxStored));
        $row = $alert->toArray();
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($alert, $row, $maxStored): void {
            $doc['version'] = 1;
            $items = is_array($doc['alerts'] ?? null) ? $doc['alerts'] : [];
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $alert->id) { $items[$index] = $row; $replaced = true; break; }
            }
            if (!$replaced) $items[] = $row;
            usort($items, static function (array $a, array $b): int {
                $activeA = (string) ($a['status'] ?? '') !== 'resolved';
                $activeB = (string) ($b['status'] ?? '') !== 'resolved';
                if ($activeA !== $activeB) return $activeA ? -1 : 1;
                return strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
            });
            if (count($items) > $maxStored) $items = array_slice($items, 0, $maxStored);
            $doc['alerts'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deletePlatformAlert(string $id): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['alerts'] ?? null) ? $doc['alerts'] : [];
            $doc['alerts'] = array_values(array_filter($items, static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)));
        }, self::DEFAULT_DOC);
    }

    /** @return SkywriterAlertDTO[] */
    public function alertsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::ALERTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterAlertDTO::fromArray($row);
        }
        return $this->sortAlerts($out);
    }

    public function findAlert(string $tenantId, string $id): ?SkywriterAlertDTO
    {
        foreach ($this->alertsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveAlert(SkywriterAlertDTO $alert, int $maxStored = 1000): void
    {
        $maxStored = max(1, min(5000, $maxStored));
        $row = $alert->toArray(); $row['tenantId'] = $alert->tenantId;
        $this->store->mutateTenant($alert->tenantId, self::ALERTS_FILE, static function (array &$doc) use ($alert, $row, $maxStored): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $alert->id) { $items[$index] = $row; $replaced = true; break; }
            }
            if (!$replaced) $items[] = $row;
            usort($items, static function (array $a, array $b): int {
                $activeA = (string) ($a['status'] ?? '') !== 'resolved';
                $activeB = (string) ($b['status'] ?? '') !== 'resolved';
                if ($activeA !== $activeB) return $activeA ? -1 : 1;
                return strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
            });
            if (count($items) > $maxStored) $items = array_slice($items, 0, $maxStored);
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteAlert(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::ALERTS_FILE, trim($id));
    }

    /** @param SkywriterAlertDTO[] $rows @return SkywriterAlertDTO[] */
    private function sortAlerts(array $rows): array
    {
        usort($rows, static function (SkywriterAlertDTO $a, SkywriterAlertDTO $b): int {
            $activeA = $a->status !== 'resolved';
            $activeB = $b->status !== 'resolved';
            if ($activeA !== $activeB) return $activeA ? -1 : 1;
            return strcmp($b->updatedAt . '|' . $b->id, $a->updatedAt . '|' . $a->id);
        });
        return $rows;
    }

    /** @return SkywriterCmdbLinkDTO[] */
    public function cmdbLinksForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::CMDB_LINKS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterCmdbLinkDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterCmdbLinkDTO $a, SkywriterCmdbLinkDTO $b): int => strcmp($b->updatedAt . '|' . $b->id, $a->updatedAt . '|' . $a->id));
        return $out;
    }

    public function findCmdbLinkForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterCmdbLinkDTO
    {
        $resourceType = trim($resourceType);
        $resourceId = trim($resourceId);
        if ($resourceId === '') return null;
        foreach ($this->cmdbLinksForTenant($tenantId) as $row) {
            if ($row->resourceType === $resourceType && $row->resourceId === $resourceId) return $row;
        }
        return null;
    }

    public function findCmdbLinkByCi(string $tenantId, string $ciId, string $ignoreLinkId = ''): ?SkywriterCmdbLinkDTO
    {
        $ciId = trim($ciId);
        if ($ciId === '') return null;
        foreach ($this->cmdbLinksForTenant($tenantId) as $row) {
            if ($row->ciId === $ciId && $row->ciTenantId === $tenantId && $row->id !== trim($ignoreLinkId)) return $row;
        }
        return null;
    }

    public function saveCmdbLink(SkywriterCmdbLinkDTO $link): void
    {
        $this->saveTenantRow($link->tenantId, self::CMDB_LINKS_FILE, $link->id, $link->toArray());
    }

    public function deleteCmdbLink(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::CMDB_LINKS_FILE, trim($id));
    }

    /** @return SkywriterCmdbLinkDTO[] */
    public function platformCmdbLinks(): array
    {
        $out = [];
        foreach ($this->fleetRows('cmdb_links') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterCmdbLinkDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterCmdbLinkDTO $a, SkywriterCmdbLinkDTO $b): int => strcmp($b->updatedAt . '|' . $b->id, $a->updatedAt . '|' . $a->id));
        return $out;
    }

    public function findPlatformCmdbLinkForResource(string $resourceType, string $resourceId): ?SkywriterCmdbLinkDTO
    {
        $resourceType = trim($resourceType);
        $resourceId = trim($resourceId);
        if ($resourceId === '') return null;
        foreach ($this->platformCmdbLinks() as $row) {
            if ($row->resourceType === $resourceType && $row->resourceId === $resourceId) return $row;
        }
        return null;
    }

    public function findPlatformCmdbLinkByCi(string $ciTenantId, string $ciId, string $ignoreLinkId = ''): ?SkywriterCmdbLinkDTO
    {
        $ciTenantId = trim($ciTenantId);
        $ciId = trim($ciId);
        if ($ciId === '') return null;
        foreach ($this->platformCmdbLinks() as $row) {
            if ($row->ciTenantId === $ciTenantId && $row->ciId === $ciId && $row->id !== trim($ignoreLinkId)) return $row;
        }
        return null;
    }

    public function savePlatformCmdbLink(SkywriterCmdbLinkDTO $link): void
    {
        $row = $link->toArray();
        $row['tenantId'] = '';
        $row['scope'] = 'platform';
        $this->saveFleetRow('cmdb_links', $link->id, $row);
    }

    public function deletePlatformCmdbLink(string $id): void
    {
        $this->deleteFleetRow('cmdb_links', trim($id));
    }

    /** @return SkywriterBackupPolicyDTO[] */
    public function platformBackupPolicies(): array
    {
        $out = [];
        foreach ($this->fleetRows('backup_policies') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterBackupPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterBackupPolicyDTO $a, SkywriterBackupPolicyDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findPlatformBackupPolicy(string $id): ?SkywriterBackupPolicyDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformBackupPolicies() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformBackupPolicy(SkywriterBackupPolicyDTO $row): void
    {
        $data = $row->toArray();
        $data['tenantId'] = '';
        $this->saveFleetRow('backup_policies', $row->id, $data);
    }

    public function deletePlatformBackupPolicy(string $id): void
    {
        $this->deleteFleetRow('backup_policies', trim($id));
    }

    /** @return SkywriterBackupPolicyDTO[] */
    public function backupPoliciesForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::BACKUP_POLICIES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterBackupPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterBackupPolicyDTO $a, SkywriterBackupPolicyDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findBackupPolicy(string $tenantId, string $id): ?SkywriterBackupPolicyDTO
    {
        foreach ($this->backupPoliciesForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveBackupPolicy(SkywriterBackupPolicyDTO $row): void
    {
        $this->saveTenantRow($row->tenantId, self::BACKUP_POLICIES_FILE, $row->id, $row->toArray());
    }

    public function deleteBackupPolicy(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::BACKUP_POLICIES_FILE, trim($id));
    }

    /** @return SkywriterReplicationPolicyDTO[] */
    public function platformReplicationPolicies(): array
    {
        $out = [];
        foreach ($this->fleetRows('replication_policies') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterReplicationPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterReplicationPolicyDTO $a, SkywriterReplicationPolicyDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findPlatformReplicationPolicy(string $id): ?SkywriterReplicationPolicyDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformReplicationPolicies() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformReplicationPolicy(SkywriterReplicationPolicyDTO $row): void
    {
        $data = $row->toArray();
        $data['tenantId'] = '';
        $this->saveFleetRow('replication_policies', $row->id, $data);
    }

    public function deletePlatformReplicationPolicy(string $id): void
    {
        $this->deleteFleetRow('replication_policies', trim($id));
    }

    /** @return SkywriterReplicationPolicyDTO[] */
    public function replicationPoliciesForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::REPLICATION_POLICIES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterReplicationPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterReplicationPolicyDTO $a, SkywriterReplicationPolicyDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findReplicationPolicy(string $tenantId, string $id): ?SkywriterReplicationPolicyDTO
    {
        foreach ($this->replicationPoliciesForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveReplicationPolicy(SkywriterReplicationPolicyDTO $row): void
    {
        $this->saveTenantRow($row->tenantId, self::REPLICATION_POLICIES_FILE, $row->id, $row->toArray());
    }

    public function deleteReplicationPolicy(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::REPLICATION_POLICIES_FILE, trim($id));
    }

    /** @return SkywriterRestorePointDTO[] */
    public function platformRestorePoints(): array
    {
        $out = [];
        foreach ($this->fleetRows('restore_points') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterRestorePointDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRestorePointDTO $a, SkywriterRestorePointDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findPlatformRestorePoint(string $id): ?SkywriterRestorePointDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformRestorePoints() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformRestorePoint(SkywriterRestorePointDTO $row): void
    {
        $data = $row->toArray();
        $data['tenantId'] = '';
        $this->saveFleetRow('restore_points', $row->id, $data);
    }

    public function deletePlatformRestorePoint(string $id): void
    {
        $this->deleteFleetRow('restore_points', trim($id));
    }

    /** @return SkywriterRestorePointDTO[] */
    public function restorePointsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::RESTORE_POINTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterRestorePointDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRestorePointDTO $a, SkywriterRestorePointDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findRestorePoint(string $tenantId, string $id): ?SkywriterRestorePointDTO
    {
        foreach ($this->restorePointsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveRestorePoint(SkywriterRestorePointDTO $row): void
    {
        $this->saveTenantRow($row->tenantId, self::RESTORE_POINTS_FILE, $row->id, $row->toArray());
    }

    public function deleteRestorePoint(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::RESTORE_POINTS_FILE, trim($id));
    }

    /** @return SkywriterRecoveryPlanDTO[] */
    public function platformRecoveryPlans(): array
    {
        $out = [];
        foreach ($this->fleetRows('recovery_plans') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterRecoveryPlanDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRecoveryPlanDTO $a, SkywriterRecoveryPlanDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findPlatformRecoveryPlan(string $id): ?SkywriterRecoveryPlanDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformRecoveryPlans() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformRecoveryPlan(SkywriterRecoveryPlanDTO $row): void
    {
        $data = $row->toArray();
        $data['tenantId'] = '';
        $this->saveFleetRow('recovery_plans', $row->id, $data);
    }

    public function deletePlatformRecoveryPlan(string $id): void
    {
        $this->deleteFleetRow('recovery_plans', trim($id));
    }

    /** @return SkywriterRecoveryPlanDTO[] */
    public function recoveryPlansForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::RECOVERY_PLANS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterRecoveryPlanDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRecoveryPlanDTO $a, SkywriterRecoveryPlanDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findRecoveryPlan(string $tenantId, string $id): ?SkywriterRecoveryPlanDTO
    {
        foreach ($this->recoveryPlansForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveRecoveryPlan(SkywriterRecoveryPlanDTO $row): void
    {
        $this->saveTenantRow($row->tenantId, self::RECOVERY_PLANS_FILE, $row->id, $row->toArray());
    }

    public function deleteRecoveryPlan(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::RECOVERY_PLANS_FILE, trim($id));
    }

    /** @return SkywriterRecoveryRunDTO[] */
    public function recoveryRunsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::RECOVERY_RUNS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterRecoveryRunDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterRecoveryRunDTO $a, SkywriterRecoveryRunDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findRecoveryRun(string $tenantId, string $id): ?SkywriterRecoveryRunDTO
    {
        foreach ($this->recoveryRunsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveRecoveryRun(SkywriterRecoveryRunDTO $run, int $maxStored = 500): void
    {
        $maxStored = max(1, min(5000, $maxStored));
        $row = $run->toArray();
        $row['tenantId'] = $run->tenantId;
        $this->store->mutateTenant($run->tenantId, self::RECOVERY_RUNS_FILE, static function (array &$doc) use ($run, $row, $maxStored): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $run->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) $items[] = $row;
            usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));
            if (count($items) > $maxStored) $items = array_slice($items, 0, $maxStored);
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteRecoveryRun(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::RECOVERY_RUNS_FILE, trim($id));
    }


    public function healingPoliciesForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::HEALING_POLICIES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $out[] = SkywriterHealingPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterHealingPolicyDTO $a, SkywriterHealingPolicyDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $out;
    }

    public function findHealingPolicy(string $tenantId, string $id): ?SkywriterHealingPolicyDTO
    {
        foreach ($this->healingPoliciesForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveHealingPolicy(SkywriterHealingPolicyDTO $policy): void
    {
        $this->saveTenantRow($policy->tenantId, self::HEALING_POLICIES_FILE, $policy->id, $policy->toArray());
    }

    public function deleteHealingPolicy(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::HEALING_POLICIES_FILE, trim($id));
    }

    /** @return SkywriterHealingPolicyDTO[] */
    public function platformHealingPolicies(): array
    {
        $out = [];
        foreach ($this->fleetRows('healing_policies') as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterHealingPolicyDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterHealingPolicyDTO $a, SkywriterHealingPolicyDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $out;
    }

    public function findPlatformHealingPolicy(string $id): ?SkywriterHealingPolicyDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformHealingPolicies() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformHealingPolicy(SkywriterHealingPolicyDTO $policy): void
    {
        $row = $policy->toArray();
        $row['tenantId'] = '';
        $this->saveFleetRow('healing_policies', $policy->id, $row);
    }

    public function deletePlatformHealingPolicy(string $id): void
    {
        $this->deleteFleetRow('healing_policies', trim($id));
    }

    /** @return SkywriterHealingActionDTO[] newest first */
    public function healingActionsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->tenantRows($tenantId, self::HEALING_ACTIONS_FILE) as $row) {
            if (($row['id'] ?? '') !== '') $out[] = SkywriterHealingActionDTO::fromArray($row);
        }
        usort($out, static fn (SkywriterHealingActionDTO $a, SkywriterHealingActionDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function findHealingAction(string $tenantId, string $id): ?SkywriterHealingActionDTO
    {
        foreach ($this->healingActionsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveHealingAction(SkywriterHealingActionDTO $action, int $maxStored = 500): void
    {
        $maxStored = max(1, min(5000, $maxStored));
        $row = $action->toArray();
        $row['tenantId'] = $action->tenantId;
        $this->store->mutateTenant($action->tenantId, self::HEALING_ACTIONS_FILE, static function (array &$doc) use ($action, $row, $maxStored): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $action->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) $items[] = $row;
            usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));
            if (count($items) > $maxStored) $items = array_slice($items, 0, $maxStored);
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteHealingAction(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::HEALING_ACTIONS_FILE, trim($id));
    }

    /** @return array<string, mixed> */
    public function healingKillSwitch(): array
    {
        $doc = $this->platformControl->readControl(self::FLEET_FILE, self::DEFAULT_DOC);
        $row = $doc['healing_kill_switch'] ?? [];
        return is_array($row) ? $row : [];
    }

    /** @param array<string, mixed> $state */
    public function saveHealingKillSwitch(array $state): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($state): void {
            $doc['version'] = max(1, (int) ($doc['version'] ?? 1));
            $doc['healing_kill_switch'] = $state;
        }, self::DEFAULT_DOC);
    }

    public function hosts(): array
    {
        $hosts = [];
        foreach ($this->fleetRows('hosts') as $row) {
            if (($row['id'] ?? '') !== '') {
                $hosts[] = SkywriterKvmHostDTO::fromArray($row);
            }
        }
        usort($hosts, static fn (SkywriterKvmHostDTO $a, SkywriterKvmHostDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $hosts;
    }

    public function findHost(string $id): ?SkywriterKvmHostDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->hosts() as $host) {
            if ($host->id === $id) {
                return $host;
            }
        }
        return null;
    }

    public function saveHost(SkywriterKvmHostDTO $host): void
    {
        $this->saveFleetRow('hosts', $host->id, $host->toArray());
    }

    public function deleteHost(string $id): void
    {
        $this->deleteFleetRow('hosts', $id);
    }

    public function hostImages(): array
    {
        $images = [];
        foreach ($this->fleetRows('host_images') as $row) {
            if (($row['id'] ?? '') !== '') {
                $images[] = SkywriterHostImageDTO::fromArray($row);
            }
        }
        usort($images, static fn (SkywriterHostImageDTO $a, SkywriterHostImageDTO $b): int => strnatcasecmp($a->name . ' ' . $a->version, $b->name . ' ' . $b->version));
        return $images;
    }

    public function findHostImage(string $id): ?SkywriterHostImageDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->hostImages() as $image) {
            if ($image->id === $id) {
                return $image;
            }
        }
        return null;
    }

    public function saveHostImage(SkywriterHostImageDTO $image): void
    {
        $this->saveFleetRow('host_images', $image->id, $image->toArray());
    }

    public function deleteHostImage(string $id): void
    {
        $this->deleteFleetRow('host_images', $id);
    }

    public function hostConfigs(): array
    {
        $configs = [];
        foreach ($this->fleetRows('host_configs') as $row) {
            if (($row['id'] ?? '') !== '') {
                $configs[] = SkywriterHostConfigDTO::fromArray($row);
            }
        }
        usort($configs, static fn (SkywriterHostConfigDTO $a, SkywriterHostConfigDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $configs;
    }

    public function findHostConfig(string $id): ?SkywriterHostConfigDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->hostConfigs() as $config) {
            if ($config->id === $id) {
                return $config;
            }
        }
        return null;
    }

    public function saveHostConfig(SkywriterHostConfigDTO $config): void
    {
        $this->saveFleetRow('host_configs', $config->id, $config->toArray());
    }

    public function deleteHostConfig(string $id): void
    {
        $this->deleteFleetRow('host_configs', $id);
    }

    public function storageClusters(): array
    {
        $items = [];
        foreach ($this->fleetRows('storage_clusters') as $row) {
            if (($row['id'] ?? '') !== '') {
                $items[] = SkywriterStorageClusterDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterStorageClusterDTO $a, SkywriterStorageClusterDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findStorageCluster(string $id): ?SkywriterStorageClusterDTO
    {
        foreach ($this->storageClusters() as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveStorageCluster(SkywriterStorageClusterDTO $cluster): void
    {
        $this->saveFleetRow('storage_clusters', $cluster->id, $cluster->toArray());
    }

    public function deleteStorageCluster(string $id): void
    {
        $this->deleteFleetRow('storage_clusters', trim($id));
    }

    public function storagePools(): array
    {
        $items = [];
        foreach ($this->fleetRows('storage_pools') as $row) {
            if (($row['id'] ?? '') !== '') {
                $items[] = SkywriterStoragePoolDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterStoragePoolDTO $a, SkywriterStoragePoolDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findStoragePool(string $id): ?SkywriterStoragePoolDTO
    {
        foreach ($this->storagePools() as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveStoragePool(SkywriterStoragePoolDTO $pool): void
    {
        $this->saveFleetRow('storage_pools', $pool->id, $pool->toArray());
    }

    public function deleteStoragePool(string $id): void
    {
        $this->deleteFleetRow('storage_pools', trim($id));
    }

    public function networks(): array
    {
        $items = [];
        foreach ($this->fleetRows('networks') as $row) {
            if (($row['id'] ?? '') !== '') {
                $items[] = SkywriterNetworkDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterNetworkDTO $a, SkywriterNetworkDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findNetwork(string $id): ?SkywriterNetworkDTO
    {
        foreach ($this->networks() as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveNetwork(SkywriterNetworkDTO $network): void
    {
        $this->saveFleetRow('networks', $network->id, $network->toArray());
    }

    public function deleteNetwork(string $id): void
    {
        $this->deleteFleetRow('networks', trim($id));
    }

    public function subnets(): array
    {
        $items = [];
        foreach ($this->fleetRows('subnets') as $row) {
            if (($row['id'] ?? '') !== '') {
                $items[] = SkywriterSubnetDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterSubnetDTO $a, SkywriterSubnetDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findSubnet(string $id): ?SkywriterSubnetDTO
    {
        foreach ($this->subnets() as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveSubnet(SkywriterSubnetDTO $subnet): void
    {
        $this->saveFleetRow('subnets', $subnet->id, $subnet->toArray());
    }

    public function deleteSubnet(string $id): void
    {
        $this->deleteFleetRow('subnets', trim($id));
    }

    public function fabricProfiles(): array
    {
        $items = [];
        foreach ($this->fleetRows('fabric_profiles') as $row) {
            if (($row['id'] ?? '') !== '') {
                $items[] = SkywriterFabricProfileDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterFabricProfileDTO $a, SkywriterFabricProfileDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findFabricProfile(string $id): ?SkywriterFabricProfileDTO
    {
        foreach ($this->fabricProfiles() as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveFabricProfile(SkywriterFabricProfileDTO $profile): void
    {
        $this->saveFleetRow('fabric_profiles', $profile->id, $profile->toArray());
    }

    public function deleteFabricProfile(string $id): void
    {
        $this->deleteFleetRow('fabric_profiles', trim($id));
    }

    public function volumesForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::VOLUMES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterVolumeDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterVolumeDTO $a, SkywriterVolumeDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findVolume(string $tenantId, string $id): ?SkywriterVolumeDTO
    {
        foreach ($this->volumesForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveVolume(SkywriterVolumeDTO $volume): void
    {
        $this->saveTenantRow($volume->tenantId, self::VOLUMES_FILE, $volume->id, $volume->toArray());
    }

    public function deleteVolume(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::VOLUMES_FILE, trim($id));
    }

    public function snapshotsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::SNAPSHOTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterSnapshotDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterSnapshotDTO $a, SkywriterSnapshotDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findSnapshot(string $tenantId, string $id): ?SkywriterSnapshotDTO
    {
        foreach ($this->snapshotsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveSnapshot(SkywriterSnapshotDTO $snapshot): void
    {
        $this->saveTenantRow($snapshot->tenantId, self::SNAPSHOTS_FILE, $snapshot->id, $snapshot->toArray());
    }

    public function deleteSnapshot(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::SNAPSHOTS_FILE, trim($id));
    }

    public function quotasForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::QUOTAS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterQuotaDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterQuotaDTO $a, SkywriterQuotaDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findQuota(string $tenantId, string $id): ?SkywriterQuotaDTO
    {
        foreach ($this->quotasForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveQuota(SkywriterQuotaDTO $quota): void
    {
        $this->saveTenantRow($quota->tenantId, self::QUOTAS_FILE, $quota->id, $quota->toArray());
    }

    public function deleteQuota(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::QUOTAS_FILE, trim($id));
    }

    public function ipAllocationsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::IP_ALLOCATIONS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterIpAllocationDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterIpAllocationDTO $a, SkywriterIpAllocationDTO $b): int => strcmp($a->address, $b->address));
        return $items;
    }

    public function findIpAllocation(string $tenantId, string $id): ?SkywriterIpAllocationDTO
    {
        foreach ($this->ipAllocationsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveIpAllocation(SkywriterIpAllocationDTO $allocation): void
    {
        $this->saveTenantRow($allocation->tenantId, self::IP_ALLOCATIONS_FILE, $allocation->id, $allocation->toArray());
    }

    public function deleteIpAllocation(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::IP_ALLOCATIONS_FILE, trim($id));
    }

    public function networkAclsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::NETWORK_ACLS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterNetworkAclDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterNetworkAclDTO $a, SkywriterNetworkAclDTO $b): int => $a->priority <=> $b->priority ?: strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findNetworkAcl(string $tenantId, string $id): ?SkywriterNetworkAclDTO
    {
        foreach ($this->networkAclsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveNetworkAcl(SkywriterNetworkAclDTO $acl): void
    {
        $this->saveTenantRow($acl->tenantId, self::NETWORK_ACLS_FILE, $acl->id, $acl->toArray());
    }

    public function deleteNetworkAcl(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::NETWORK_ACLS_FILE, trim($id));
    }

    public function vmSpecsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::VM_SPECS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterVmSpecDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterVmSpecDTO $a, SkywriterVmSpecDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findVmSpec(string $tenantId, string $id): ?SkywriterVmSpecDTO
    {
        foreach ($this->vmSpecsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveVmSpec(SkywriterVmSpecDTO $spec): void
    {
        $this->saveTenantRow($spec->tenantId, self::VM_SPECS_FILE, $spec->id, $spec->toArray());
    }

    public function deleteVmSpec(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::VM_SPECS_FILE, trim($id));
    }

    public function vmPoolsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::VM_POOLS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterVmPoolDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterVmPoolDTO $a, SkywriterVmPoolDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findVmPool(string $tenantId, string $id): ?SkywriterVmPoolDTO
    {
        foreach ($this->vmPoolsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveVmPool(SkywriterVmPoolDTO $pool): void
    {
        $this->saveTenantRow($pool->tenantId, self::VM_POOLS_FILE, $pool->id, $pool->toArray());
    }

    public function deleteVmPool(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::VM_POOLS_FILE, trim($id));
    }

    public function allVms(): array
    {
        $vms = [];
        foreach ($this->store->tenantIds() as $tenantId) {
            foreach ($this->vmsForTenant($tenantId) as $vm) {
                $vms[] = $vm;
            }
        }
        usort($vms, static fn (SkywriterVirtualMachineDTO $a, SkywriterVirtualMachineDTO $b): int => strnatcasecmp($a->name . ' ' . $a->id, $b->name . ' ' . $b->id));
        return $vms;
    }

    public function vmsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::VMS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterVirtualMachineDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterVirtualMachineDTO $a, SkywriterVirtualMachineDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findVm(string $tenantId, string $id): ?SkywriterVirtualMachineDTO
    {
        foreach ($this->vmsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveVm(SkywriterVirtualMachineDTO $vm): void
    {
        $this->saveTenantRow($vm->tenantId, self::VMS_FILE, $vm->id, $vm->toArray());
    }

    public function deleteVm(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::VMS_FILE, trim($id));
    }

    public function templatesForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::TEMPLATES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterTemplateDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterTemplateDTO $a, SkywriterTemplateDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findTemplate(string $tenantId, string $id): ?SkywriterTemplateDTO
    {
        foreach ($this->templatesForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveTemplate(SkywriterTemplateDTO $template): void
    {
        $this->saveTenantRow($template->tenantId, self::TEMPLATES_FILE, $template->id, $template->toArray());
    }

    public function deleteTemplate(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::TEMPLATES_FILE, trim($id));
    }

    /** @return SkywriterGuestImageDTO[] */
    public function guestImagesForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::GUEST_IMAGES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['scope'] ?? 'tenant') === 'tenant' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterGuestImageDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterGuestImageDTO $a, SkywriterGuestImageDTO $b): int => strnatcasecmp($a->name . ' ' . $a->version, $b->name . ' ' . $b->version));
        return $items;
    }

    public function findGuestImage(string $tenantId, string $id): ?SkywriterGuestImageDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->guestImagesForTenant($tenantId) as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function saveGuestImage(SkywriterGuestImageDTO $image): void
    {
        $row = $image->toArray();
        $row['scope'] = 'tenant';
        $row['tenantId'] = $image->tenantId;
        $this->saveTenantRow($image->tenantId, self::GUEST_IMAGES_FILE, $image->id, $row);
    }

    public function deleteGuestImage(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::GUEST_IMAGES_FILE, trim($id));
    }

    /** @return SkywriterGuestImageDTO[] */
    public function platformGuestImages(): array
    {
        $items = [];
        foreach ($this->fleetRows('guest_images') as $row) {
            if (($row['id'] ?? '') !== '') {
                $row['scope'] = 'platform';
                $row['tenantId'] = '';
                $items[] = SkywriterGuestImageDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterGuestImageDTO $a, SkywriterGuestImageDTO $b): int => strnatcasecmp($a->name . ' ' . $a->version, $b->name . ' ' . $b->version));
        return $items;
    }

    public function findPlatformGuestImage(string $id): ?SkywriterGuestImageDTO
    {
        $id = trim($id);
        if ($id === '') return null;
        foreach ($this->platformGuestImages() as $row) {
            if ($row->id === $id) return $row;
        }
        return null;
    }

    public function savePlatformGuestImage(SkywriterGuestImageDTO $image): void
    {
        $row = $image->toArray();
        $row['scope'] = 'platform';
        $row['tenantId'] = '';
        $this->saveFleetRow('guest_images', $image->id, $row);
    }

    public function deletePlatformGuestImage(string $id): void
    {
        $this->deleteFleetRow('guest_images', trim($id));
    }

    public function isosForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::ISOS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterIsoDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterIsoDTO $a, SkywriterIsoDTO $b): int => strnatcasecmp($a->name . ' ' . $a->version, $b->name . ' ' . $b->version));
        return $items;
    }

    public function findIso(string $tenantId, string $id): ?SkywriterIsoDTO
    {
        foreach ($this->isosForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveIso(SkywriterIsoDTO $iso): void
    {
        $this->saveTenantRow($iso->tenantId, self::ISOS_FILE, $iso->id, $iso->toArray());
    }

    public function deleteIso(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::ISOS_FILE, trim($id));
    }

    public function consoleSessionsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::CONSOLE_SESSIONS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterConsoleSessionDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterConsoleSessionDTO $a, SkywriterConsoleSessionDTO $b): int => strcmp($b->createdAt . '|' . $b->id, $a->createdAt . '|' . $a->id));
        return $items;
    }

    public function findConsoleSession(string $tenantId, string $id): ?SkywriterConsoleSessionDTO
    {
        foreach ($this->consoleSessionsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveConsoleSession(SkywriterConsoleSessionDTO $session): void
    {
        $this->saveTenantRow($session->tenantId, self::CONSOLE_SESSIONS_FILE, $session->id, $session->toArray());
    }

    public function deleteConsoleSession(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::CONSOLE_SESSIONS_FILE, trim($id));
    }

    public function leasesForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::LEASES_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterLeaseDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterLeaseDTO $a, SkywriterLeaseDTO $b): int => strcmp($b->createdAt . '|' . $b->id, $a->createdAt . '|' . $a->id));
        return $items;
    }

    public function findLease(string $tenantId, string $id): ?SkywriterLeaseDTO
    {
        foreach ($this->leasesForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveLease(SkywriterLeaseDTO $lease): void
    {
        $this->saveTenantRow($lease->tenantId, self::LEASES_FILE, $lease->id, $lease->toArray());
    }

    public function deleteLease(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::LEASES_FILE, trim($id));
    }

    public function secretRefsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::SECRET_REFS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterSecretRefDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterSecretRefDTO $a, SkywriterSecretRefDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $items;
    }

    public function findSecretRef(string $tenantId, string $id): ?SkywriterSecretRefDTO
    {
        foreach ($this->secretRefsForTenant($tenantId) as $row) { if ($row->id === trim($id)) return $row; }
        return null;
    }

    public function saveSecretRef(SkywriterSecretRefDTO $ref): void
    {
        $this->saveTenantRow($ref->tenantId, self::SECRET_REFS_FILE, $ref->id, $ref->toArray());
    }

    public function deleteSecretRef(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::SECRET_REFS_FILE, trim($id));
    }

    public function usageRecordsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::USAGE_RECORDS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterUsageRecordDTO::fromArray($row);
        }
        usort($items, static fn (SkywriterUsageRecordDTO $a, SkywriterUsageRecordDTO $b): int => strcmp($a->ingestedAt . '|' . $a->id, $b->ingestedAt . '|' . $b->id));
        return $items;
    }

    public function findUsageRecordByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterUsageRecordDTO
    {
        $key = trim($idempotencyKey);
        if ($key === '') {
            return null;
        }
        foreach ($this->usageRecordsForTenant($tenantId) as $row) {
            if ($row->idempotencyKey === $key) {
                return $row;
            }
        }
        return null;
    }

    public function applyUsageBatch(string $tenantId, array $records, array $rollups, int $maxRecords): void
    {
        if ($records !== []) {
            $newRows = [];
            foreach ($records as $record) {
                if ($record instanceof SkywriterUsageRecordDTO) {
                    $row = $record->toArray();
                    $row['tenantId'] = $tenantId;
                    $newRows[] = $row;
                }
            }
            if ($newRows !== []) {
                $this->store->mutateTenant($tenantId, self::USAGE_RECORDS_FILE, static function (array &$doc) use ($newRows, $maxRecords): void {
                    $doc['version'] = 1;
                    $items = is_array($doc['items'] ?? null) ? array_values(array_filter($doc['items'], 'is_array')) : [];
                    foreach ($newRows as $row) {
                        $items[] = $row;
                    }
                    $cap = max(1, $maxRecords);
                    if (count($items) > $cap) {
                        usort($items, static function (array $a, array $b): int {
                            return strcmp(
                                (string) ($a['ingestedAt'] ?? '') . '|' . (string) ($a['id'] ?? ''),
                                (string) ($b['ingestedAt'] ?? '') . '|' . (string) ($b['id'] ?? '')
                            );
                        });
                        $items = array_slice($items, -$cap);
                    }
                    $doc['items'] = array_values($items);
                }, self::DEFAULT_DOC);
            }
        }
        if ($rollups !== []) {
            $rows = [];
            foreach ($rollups as $rollup) {
                if ($rollup instanceof SkywriterUsageRollupDTO) {
                    $row = $rollup->toArray();
                    $row['tenantId'] = $tenantId;
                    $rows[] = $row;
                }
            }
            if ($rows !== []) {
                $this->store->mutateTenant($tenantId, self::USAGE_ROLLUPS_FILE, static function (array &$doc) use ($rows): void {
                    $doc['version'] = 1;
                    $items = is_array($doc['items'] ?? null) ? array_values(array_filter($doc['items'], 'is_array')) : [];
                    foreach ($rows as $row) {
                        $replaced = false;
                        foreach ($items as $index => $item) {
                            if (is_array($item) && ($item['id'] ?? null) === ($row['id'] ?? null)) {
                                $items[$index] = $row;
                                $replaced = true;
                                break;
                            }
                        }
                        if (!$replaced) {
                            $items[] = $row;
                        }
                    }
                    $doc['items'] = array_values($items);
                }, self::DEFAULT_DOC);
            }
        }
    }

    public function usageRollupsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::USAGE_ROLLUPS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) $items[] = SkywriterUsageRollupDTO::fromArray($row);
        }
        usort($items, static function (SkywriterUsageRollupDTO $a, SkywriterUsageRollupDTO $b): int {
            return strcmp(
                $b->periodStart . '|' . $a->metric . '|' . $a->resourceType . '|' . $a->resourceId . '|' . $a->id,
                $a->periodStart . '|' . $b->metric . '|' . $b->resourceType . '|' . $b->resourceId . '|' . $b->id
            );
        });
        return $items;
    }

    public function findUsageRollup(string $tenantId, string $id): ?SkywriterUsageRollupDTO
    {
        foreach ($this->usageRollupsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveUsageRollup(SkywriterUsageRollupDTO $rollup): void
    {
        $row = $rollup->toArray();
        $row['tenantId'] = $rollup->tenantId;
        $this->saveTenantRow($rollup->tenantId, self::USAGE_ROLLUPS_FILE, $rollup->id, $row);
    }

    public function deleteUsageRollup(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::USAGE_ROLLUPS_FILE, trim($id));
    }

    /** @return SkywriterRateCardDTO[] newest first */
    public function rateCardsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::RATE_CARDS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterRateCardDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterRateCardDTO $a, SkywriterRateCardDTO $b): int => strcmp($b->createdAt . '|' . $b->id, $a->createdAt . '|' . $a->id));
        return $items;
    }

    public function findRateCard(string $tenantId, string $id): ?SkywriterRateCardDTO
    {
        foreach ($this->rateCardsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveRateCard(SkywriterRateCardDTO $rateCard): void
    {
        $this->saveTenantRow($rateCard->tenantId, self::RATE_CARDS_FILE, $rateCard->id, $rateCard->toArray());
    }

    public function deleteRateCard(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::RATE_CARDS_FILE, trim($id));
    }

    /** @return SkywriterBillingAccountDTO[] newest first */
    public function billingAccountsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::BILLING_ACCOUNTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterBillingAccountDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterBillingAccountDTO $a, SkywriterBillingAccountDTO $b): int => strcmp($b->createdAt . '|' . $b->id, $a->createdAt . '|' . $a->id));
        return $items;
    }

    public function findBillingAccount(string $tenantId, string $id): ?SkywriterBillingAccountDTO
    {
        foreach ($this->billingAccountsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveBillingAccount(SkywriterBillingAccountDTO $account): void
    {
        $this->saveTenantRow($account->tenantId, self::BILLING_ACCOUNTS_FILE, $account->id, $account->toArray());
    }

    public function deleteBillingAccount(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::BILLING_ACCOUNTS_FILE, trim($id));
    }

    /** @return SkywriterInvoiceDraftDTO[] newest first */
    public function invoiceDraftsForTenant(string $tenantId): array
    {
        $items = [];
        foreach ($this->tenantRows($tenantId, self::INVOICE_DRAFTS_FILE) as $row) {
            if (($row['id'] ?? '') !== '' && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $items[] = SkywriterInvoiceDraftDTO::fromArray($row);
            }
        }
        usort($items, static fn (SkywriterInvoiceDraftDTO $a, SkywriterInvoiceDraftDTO $b): int => strcmp($b->createdAt . '|' . $b->id, $a->createdAt . '|' . $a->id));
        return $items;
    }

    public function findInvoiceDraft(string $tenantId, string $id): ?SkywriterInvoiceDraftDTO
    {
        foreach ($this->invoiceDraftsForTenant($tenantId) as $row) {
            if ($row->id === trim($id)) return $row;
        }
        return null;
    }

    public function saveInvoiceDraft(SkywriterInvoiceDraftDTO $draft): void
    {
        $this->saveTenantRow($draft->tenantId, self::INVOICE_DRAFTS_FILE, $draft->id, $draft->toArray());
    }

    public function deleteInvoiceDraft(string $tenantId, string $id): void
    {
        $this->deleteTenantRow($tenantId, self::INVOICE_DRAFTS_FILE, trim($id));
    }

    /** @return array<int, array<string, mixed>> */
    private function tenantRows(string $tenantId, string $file): array
    {
        $doc = $this->store->readTenant($tenantId, $file, self::DEFAULT_DOC);
        $rows = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string, mixed> $row */
    private function saveTenantRow(string $tenantId, string $file, string $id, array $row): void
    {
        $row['tenantId'] = $tenantId;
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id, $row): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    private function deleteTenantRow(string $tenantId, string $file, string $id): void
    {
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    /** @return array<int, array<string, mixed>> */
    private function fleetRows(string $key): array
    {
        $doc = $this->platformControl->readControl(self::FLEET_FILE, self::DEFAULT_DOC);
        $rows = is_array($doc[$key] ?? null) ? $doc[$key] : [];
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @param array<string, mixed> $row */
    private function saveFleetRow(string $key, string $id, array $row): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($key, $id, $row): void {
            $doc['version'] = max(1, (int) ($doc['version'] ?? 1));
            $rows = is_array($doc[$key] ?? null) ? $doc[$key] : [];
            $replaced = false;
            foreach ($rows as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    $rows[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $rows[] = $row;
            }
            $doc[$key] = array_values($rows);
        }, self::DEFAULT_DOC);
    }

    private function deleteFleetRow(string $key, string $id): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($key, $id): void {
            $rows = is_array($doc[$key] ?? null) ? $doc[$key] : [];
            $doc[$key] = array_values(array_filter(
                $rows,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    public function operationsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::OPERATIONS_FILE, self::DEFAULT_DOC);
        $operations = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId) {
                $operations[] = SkywriterOperationDTO::fromArray($item);
            }
        }
        usort($operations, static fn (SkywriterOperationDTO $a, SkywriterOperationDTO $b): int => strcmp(
            $b->createdAt . '|' . $b->id,
            $a->createdAt . '|' . $a->id
        ));
        return $operations;
    }

    public function findOperation(string $tenantId, string $id): ?SkywriterOperationDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->operationsForTenant($tenantId) as $operation) {
            if ($operation->id === $id) {
                return $operation;
            }
        }
        return null;
    }

    public function findOperationByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterOperationDTO
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            return null;
        }
        foreach ($this->operationsForTenant($tenantId) as $operation) {
            if ($operation->idempotencyKey !== '' && hash_equals($operation->idempotencyKey, $idempotencyKey)) {
                return $operation;
            }
        }
        return null;
    }

    public function saveOperation(SkywriterOperationDTO $operation): void
    {
        $this->store->mutateTenant($operation->tenantId, self::OPERATIONS_FILE, static function (array &$doc) use ($operation): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $operation->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $operation->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function plansForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::PLANS_FILE, self::DEFAULT_DOC);
        $plans = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId) {
                $plans[] = SkywriterPlanDTO::fromArray($item);
            }
        }
        usort($plans, static fn (SkywriterPlanDTO $a, SkywriterPlanDTO $b): int => strcmp(
            $b->createdAt . '|' . $b->id,
            $a->createdAt . '|' . $a->id
        ));
        return $plans;
    }

    public function findPlan(string $tenantId, string $id): ?SkywriterPlanDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->plansForTenant($tenantId) as $plan) {
            if ($plan->id === $id) {
                return $plan;
            }
        }
        return null;
    }

    public function savePlan(SkywriterPlanDTO $plan): void
    {
        $this->store->mutateTenant($plan->tenantId, self::PLANS_FILE, static function (array &$doc) use ($plan): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $plan->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $plan->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deletePlan(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::PLANS_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    public function observationsForTenant(string $tenantId, array $filters = []): array
    {
        $doc = $this->store->readTenant($tenantId, self::OBSERVATIONS_FILE, self::DEFAULT_DOC);
        $observations = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            foreach (['siteId', 'resourceType', 'resourceId', 'operationId', 'state'] as $field) {
                $want = isset($filters[$field]) && is_scalar($filters[$field]) ? trim((string) $filters[$field]) : '';
                if ($want !== '' && (string) ($item[$field] ?? '') !== $want) {
                    continue 2;
                }
            }
            $observations[] = SkywriterObservationDTO::fromArray($item);
        }
        usort($observations, static fn (SkywriterObservationDTO $a, SkywriterObservationDTO $b): int => strcmp(
            $b->observedAt . '|' . $b->id,
            $a->observedAt . '|' . $a->id
        ));
        return $observations;
    }

    public function findObservation(string $tenantId, string $id): ?SkywriterObservationDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->observationsForTenant($tenantId) as $observation) {
            if ($observation->id === $id) {
                return $observation;
            }
        }
        return null;
    }

    public function findLatestObservationForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterObservationDTO
    {
        $rows = $this->observationsForTenant($tenantId, [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
        ]);
        return $rows[0] ?? null;
    }

    public function saveObservation(SkywriterObservationDTO $observation): void
    {
        $this->store->mutateTenant($observation->tenantId, self::OBSERVATIONS_FILE, static function (array &$doc) use ($observation): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $observation->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $observation->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function findCallbackReceipt(string $tenantId, string $scope, string $idempotencyKey): ?array
    {
        $scope = trim($scope);
        $idempotencyKey = trim($idempotencyKey);
        if ($scope === '' || $idempotencyKey === '') {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, self::CALLBACK_RECEIPTS_FILE, self::DEFAULT_DOC);
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            if ((string) ($item['scope'] ?? '') === $scope && hash_equals((string) ($item['idempotencyKey'] ?? ''), $idempotencyKey)) {
                $result = is_array($item['result'] ?? null) ? $item['result'] : [];
                return [
                    'id' => (string) ($item['id'] ?? ''),
                    'scope' => $scope,
                    'idempotencyKey' => $idempotencyKey,
                    'payloadHash' => (string) ($item['payloadHash'] ?? ''),
                    'correlationId' => isset($item['correlationId']) ? (string) $item['correlationId'] : null,
                    'result' => $result,
                    'receivedAt' => (string) ($item['receivedAt'] ?? ''),
                    'actorName' => (string) ($item['actorName'] ?? ''),
                ];
            }
        }
        return null;
    }

    public function saveCallbackReceipt(string $tenantId, array $receipt, int $maxEntries = 500): void
    {
        $maxEntries = max(10, min(2000, $maxEntries));
        $this->store->mutateTenant($tenantId, self::CALLBACK_RECEIPTS_FILE, static function (array &$doc) use ($tenantId, $receipt, $maxEntries): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $clean = [
                'id' => (string) ($receipt['id'] ?? ''),
                'tenantId' => $tenantId,
                'scope' => (string) ($receipt['scope'] ?? ''),
                'idempotencyKey' => (string) ($receipt['idempotencyKey'] ?? ''),
                'correlationId' => isset($receipt['correlationId']) && $receipt['correlationId'] !== '' ? (string) $receipt['correlationId'] : null,
                'payloadHash' => (string) ($receipt['payloadHash'] ?? ''),
                'result' => is_array($receipt['result'] ?? null) ? $receipt['result'] : [],
                'receivedAt' => (string) ($receipt['receivedAt'] ?? ''),
                'actorName' => (string) ($receipt['actorName'] ?? ''),
                'actorType' => (string) ($receipt['actorType'] ?? 'app'),
            ];
            $items[] = $clean;
            if (count($items) > $maxEntries) {
                $items = array_slice($items, -$maxEntries);
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }
}
