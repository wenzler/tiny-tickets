<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Support\AttachmentStorage;

/**
 * Cascade purge of all tenant-scoped JSON records, counters, users and
 * attachment blobs when a master administrator deletes a tenant. The tenant
 * row itself is removed by TenantService after this purge succeeds.
 */
final class TenantDeletionService
{
    private const ITEM_FILES = [
        'groups.json',
        'assets.json',
        'tickets.json',
        'changes.json',
        'problems.json',
        'service_requests.json',
        'knowledge.json',
        'attachments.json',
        'routing_rules.json',
        'outbox.json',
        'mail_queues.json',
        'tenant_directories.json',
        'tenant_categories.json',
        'tenant_value_lists.json',
        'sla_levels.json',
        'mail_agents.json',
        'change_templates.json',
        'change_calendar_windows.json',
        'feedback.json',
        'pirs.json',
        'improvement_actions.json',
        'customer_organisations.json',
        'customer_contacts.json',
        'customer_sites.json',
        'customer_contracts.json',
        'vulnerabilities.json',
        'views.json',
        'view_preferences.json',
    ];

    private const COUNTER_BUCKETS = [
        'ticketCounters', 'assetCounters', 'changeCounters',
        'problemCounters', 'serviceRequestCounters', 'knowledgeCounters',
    ];

    public function __construct(
        private readonly JsonFileStore $store,
        private readonly AttachmentStorage $attachments,
    ) {
    }

    /** @return array<string,int> removed object counts by data file/kind */
    public function purgeTenantData(string $tenantId): array
    {
        $removed = [];

        // Remove attachment blobs first, then their metadata (attachments.json below).
        $attachmentsPath = $this->store->directory() . '/attachments.json';
        if (is_file($attachmentsPath)) {
            $attachments = $this->store->read('attachments.json', ['version' => 1, 'items' => []]);
            $blobCount = 0;
            foreach (($attachments['items'] ?? []) as $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && is_string($item['id'] ?? null)) {
                    $this->attachments->delete($item['id']);
                    $blobCount++;
                }
            }
            if ($blobCount > 0) {
                $removed['attachmentBlobs'] = $blobCount;
            }
        }

        foreach (self::ITEM_FILES as $file) {
            $path = $this->store->directory() . '/' . $file;
            if (!is_file($path)) {
                continue;
            }
            $count = 0;
            $this->store->mutate($file, static function (array &$doc) use ($tenantId, &$count): void {
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $kept = [];
                foreach ($items as $item) {
                    if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                        $count++;
                        continue;
                    }
                    $kept[] = $item;
                }
                $doc['items'] = array_values($kept);
            }, ['version' => 1, 'items' => []]);
            if ($count > 0) {
                $removed[$file] = $count;
            }
        }

        $countersPath = $this->store->directory() . '/counters.json';
        if (is_file($countersPath)) {
            $this->store->mutate('counters.json', static function (array &$doc) use ($tenantId): void {
                foreach (self::COUNTER_BUCKETS as $bucket) {
                    if (is_array($doc[$bucket] ?? null)) {
                        unset($doc[$bucket][$tenantId]);
                    }
                }
            }, ['version' => 1]);
        }

        $secretsPath = $this->store->directory() . '/secrets.json';
        if (is_file($secretsPath)) {
            $removedUsers = 0;
            $this->store->mutate('secrets.json', static function (array &$doc) use ($tenantId, &$removedUsers): void {
                $users = is_array($doc['users'] ?? null) ? $doc['users'] : [];
                $kept = [];
                foreach ($users as $user) {
                    if (is_array($user) && ($user['tenantId'] ?? null) === $tenantId) {
                        $removedUsers++;
                        continue;
                    }
                    $kept[] = $user; // Global master accounts (tenantId null) remain untouched.
                }
                $doc['users'] = array_values($kept);
            }, ['version' => 1, 'users' => []]);
            if ($removedUsers > 0) {
                $removed['users'] = $removedUsers;
            }
        }

        return $removed;
    }
}
