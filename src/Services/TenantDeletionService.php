<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Apps\AppRuntimeRegistry;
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
    private readonly AppRuntimeRegistry $runtime;
    public function __construct(
        private readonly StorageInterface $store,
        private readonly AttachmentStorage $attachments,
        private readonly ?JobRepositoryInterface $jobs = null,
        private readonly ?ArchiveStorageProviderInterface $coldArchive = null,
        ?AppRuntimeRegistry $runtime = null,
        private readonly ?\TinyTickets\Support\DrawerStorage $drawerStorage = null,
    ) {
        $this->runtime = $runtime ?? AppRuntimeRegistry::builtIn();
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
        $sharedAttachmentBlobs = $this->attachments->purgeTenant($tenantId);
        if ($sharedAttachmentBlobs > 0) {
            $removed['attachmentBlobs'] = ($removed['attachmentBlobs'] ?? 0) + $sharedAttachmentBlobs;
        }
        $sharedDrawerBlobs = $this->drawerStorage?->purgeTenant($tenantId) ?? 0;
        if ($sharedDrawerBlobs > 0) {
            $removed['drawerBlobs'] = ($removed['drawerBlobs'] ?? 0) + $sharedDrawerBlobs;
        }

        foreach ($this->runtime->deletionFiles() as $file) {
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

        foreach ($this->runtime->all() as $provider) {
            foreach ($provider->purgeTenantData($tenantId, $this->store) as $kind => $count) {
                if ($count > 0) {
                    $removed[$kind] = ($removed[$kind] ?? 0) + $count;
                }
            }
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
