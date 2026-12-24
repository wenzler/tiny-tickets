<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\ArchiveStorageProviderInterface;
use TinyTickets\Contracts\JobRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Support\AttachmentStorage;

/**
 * Cascade purge of a tenant's data tree (tenants/<tenantId>/), its users in
 * the global secrets.json and its attachment blobs. The tenant row itself is
 * removed by TenantService after this purge succeeds.
 */
final class TenantDeletionService
{
    private const ITEM_FILES = [
        'groups.json',
        'access_grants.json',
        'assets.json',
        'tickets.json',
        'changes.json',
        'problems.json',
        'service_requests.json',
        'knowledge.json',
        'knowledge_feedback.json',
        'knowledge_versions.json',
        'attachments.json',
        'routing_rules.json',
        'outbox.json',
        'mail_queues.json',
        'tenant_directories.json',
        'tenant_categories.json',
        'tenant_value_lists.json',
        'sla_levels.json',
        'sla_calendars.json',
        'sla_policies.json',
        'sla_alerts.json',
        'mail_agents.json',
        'change_templates.json',
        'change_calendar_windows.json',
        'releases.json',
        'feedback.json',
        'pirs.json',
        'improvement_actions.json',
        'customer_organisations.json',
        'customer_contacts.json',
        'customer_sites.json',
        'customer_contracts.json',
        'vulnerabilities.json',
        'views.json',
        'view_preferences.json', 'platform_preferences.json', 'notification_settings.json',
        'data_changes.json', 'data_management_log.json', 'governance_lifecycle_policies.json', 'governance_lifecycle_ledger.json', 'governance_lifecycle_stage2.json', 'governance_lifecycle_reviews.json', 'governance_lifecycle_approvals.json', 'governance_archive_holds.json',
        'governance_assessments.json', 'governance_assessment_templates.json', 'governance_obligations.json', 'governance_schedules.json', 'governance_findings.json', 'governance_settings.json', 'governance_audit.json',
        'service_catalog_items.json',
        'work_plaza_products.json',
        'reporting_read_model.json',
        'workspace_plugins.json',
        'app_grants.json',
        'app_grant_audit.json',
        'app_credentials.json',
        'webhook_subscriptions.json',
        'webhook_events.json',
        'webhook_deliveries.json',
        'auth_config.json',
        'auth_tokens.json',
        'tenant_quotas.json',
        'attachment_audit.json',
        'retention_runs.json',
        'report_subscriptions.json',
        'report_runs.json',
        'projects.json',
        'work_items.json',
        'sprints.json',
        'project_history.json',
        'project_access.json',
        'prince2_governance.json',
        'standups.json',
        'standup_sessions.json',
        'ceremony_sessions.json',
        'drawer_drawers.json',
        'drawer_nodes.json',
        'drawer_revisions.json',
        'drawer_files.json',
        'drawer_templates.json',
        'drawer_comments.json',
        'drawer_manifests.json',
        'drawer_connectors.json',
        'drawer_connector_audit.json',
        'drawer_connector_usage.json',
        'tasks.json',
        'approvals.json',
        'user_notifications.json',
        'major_incident_updates.json',
        'privacy_requests.json',
        'privacy_restrictions.json',
        'sale_sail_campaigns.json',
        'sale_sail_companies.json',
        'sale_sail_contacts.json',
        'sale_sail_leads.json',
        'sale_sail_opportunities.json',
        'sale_sail_offers.json',
        'sale_sail_activities.json',
        'sale_sail_mail_threads.json',
        'sale_sail_mail_messages.json',
        'sale_sail_mail_settings.json',
        'sale_sail_mail_agents.json',
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly AttachmentStorage $attachments,
        private readonly ?JobRepositoryInterface $jobs = null,
        private readonly ?ArchiveStorageProviderInterface $coldArchive = null,
    ) {
    }

    /** @return array<string,int> removed object counts by data file/kind */
    public function purgeTenantData(string $tenantId): array
    {
        $removed = [];

        // Remove attachment blobs first, then the tenant tree below.
        if ($this->store->tenantFileExists($tenantId, 'attachments.json')) {
            $attachments = $this->store->readTenant($tenantId, 'attachments.json', ['version' => 1, 'items' => []]);
            $blobCount = 0;
            foreach (($attachments['items'] ?? []) as $item) {
                if (is_array($item) && is_string($item['id'] ?? null)) {
                    $this->attachments->delete($item['id'], $tenantId, \TinyTickets\Support\AttachmentStorage::appForEntityType((string) ($item['entityType'] ?? 'ticket')));
                    $blobCount++;
                }
            }
            if ($blobCount > 0) {
                $removed['attachmentBlobs'] = $blobCount;
            }
        }

        foreach (self::ITEM_FILES as $file) {
            if (!$this->store->tenantFileExists($tenantId, $file)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
            $count = count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
            if ($count > 0) {
                $removed[$file] = $count;
            }
        }

        // Purge tenant-scoped durable job records (global runtime file/table).
        $removedJobs = $this->jobs?->purgeTenant($tenantId) ?? 0;
        if ($removedJobs > 0) {
            $removed['jobs'] = $removedJobs;
        }

        // Remove stage-2 long-term archive packages outside the tenant tree.
        $coldRemoved = $this->coldArchive?->purgeTenant($tenantId) ?? 0;
        if ($coldRemoved > 0) {
            $removed['coldArchivePackages'] = $coldRemoved;
        }

        // Remove the whole tenant tree including archives, counters and preferences.
        $this->store->deleteTenantDirectory($tenantId);

        // Purge global auth runtime state (sessions, audit, MFA, challenges, OIDC states)
        // for this tenant's users before the user records are removed below.
        $tenantUserIds = [];
        foreach (($this->store->read('secrets.json', ['users' => []])['users'] ?? []) as $userRow) {
            if (is_array($userRow) && ($userRow['tenantId'] ?? null) === $tenantId && is_string($userRow['id'] ?? null)) {
                $tenantUserIds[$userRow['id']] = true;
            }
        }
        $removedAuth = 0;
        foreach (['auth_sessions.json', 'auth_events.json', 'auth_mfa_challenges.json', 'auth_oidc_states.json'] as $authFile) {
            if (!$this->store->read($authFile, ['version' => 1, 'items' => []])) {
                continue;
            }
            $removedAuth += (int) $this->store->mutate($authFile, static function (array &$doc) use ($tenantId, $tenantUserIds): int {
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $kept = [];
                $removed = 0;
                foreach ($items as $item) {
                    if (is_array($item) && ((string) ($item['tenantId'] ?? '') === $tenantId || isset($tenantUserIds[(string) ($item['userId'] ?? '')]))) {
                        $removed++;
                        continue;
                    }
                    $kept[] = $item;
                }
                $doc['items'] = array_values($kept);
                return $removed;
            }, ['version' => 1, 'items' => []]);
        }
        if ($this->store->read('auth_mfa.json', ['version' => 1, 'users' => []]) !== []) {
            $removedAuth += (int) $this->store->mutate('auth_mfa.json', static function (array &$doc) use ($tenantUserIds): int {
                $users = is_array($doc['users'] ?? null) ? $doc['users'] : [];
                $removed = 0;
                foreach (array_keys($tenantUserIds) as $uid) {
                    if (array_key_exists($uid, $users)) {
                        unset($users[$uid]);
                        $removed++;
                    }
                }
                $doc['users'] = $users;
                return $removed;
            }, ['version' => 1, 'users' => []]);
        }
        if ($removedAuth > 0) {
            $removed['authState'] = $removedAuth;
        }

        // Remove tenant-bound users while keeping global master accounts (tenantId null).
        $removedUsers = 0;
        $this->store->mutate('secrets.json', static function (array &$doc) use ($tenantId, &$removedUsers): void {
            $users = is_array($doc['users'] ?? null) ? $doc['users'] : [];
            $kept = [];
            foreach ($users as $user) {
                if (is_array($user) && ($user['tenantId'] ?? null) === $tenantId) {
                    $removedUsers++;
                    continue;
                }
                $kept[] = $user;
            }
            $doc['users'] = array_values($kept);
        }, ['version' => 1, 'users' => []]);
        if ($removedUsers > 0) {
            $removed['users'] = $removedUsers;
        }

        return $removed;
    }
}
