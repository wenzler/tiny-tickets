<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TenantDirectoryDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Just-in-time LDAP/AD user provisioning and directory sync.
 *
 * The configured directory tree scope + user filter defines the exact userbase
 * a tenant may serve. Nobody is bulk-imported: a directory user becomes a
 * tenant user and customer contact only when they sign in (form or Basic auth)
 * or when an agent adds/logs a request for them. Group memberships are mapped
 * to tenant roles on every login/provisioning; tenant admins never need to
 * pre-create the whole company.
 */
final class DirectoryProvisioningService
{
    public function __construct(
        private readonly DirectoryService $directories,
        private readonly TenantDirectoryRepositoryInterface $directoryRepo,
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly CustomerService $customers,
        private readonly ItsmConfig $config,
        private readonly bool $readOnly = false,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /**
     * Authenticate a login (existing LDAP user or lazy JIT provisioning).
     * Returns the synced/provisioned user on success, null otherwise.
     */
    public function authenticate(string $email, string $password, ?string $tenantId = null): ?UserDTO
    {
        $email = strtolower(trim($email));
        if ($email === '' || $password === '') {
            return null;
        }
        $existing = $tenantId !== null ? $this->users->findByTenantEmail($tenantId, $email) : $this->users->findByEmail($email);
        if ($existing !== null) {
            if ($tenantId !== null && $existing->tenantId !== $tenantId) {
                return null;
            }
            if (!$existing->active || $existing->apiOnly || $existing->accountType === 'service') {
                return null;
            }
            if ($existing->authSource !== 'ldap' || $existing->tenantId === null) {
                return null;
            }
            $directory = $this->directoryRepo->find($existing->tenantId);
            if ($directory === null || !$directory->enabled) {
                return null;
            }
            $entry = $this->directories->authenticateEntry($directory, $email, $password);
            if ($entry === null) {
                return null;
            }
            if ($this->readOnly) {
                return $existing;
            }
            return $this->syncExisting($existing, $directory, $entry);
        }

        if ($this->readOnly) {
            return null;
        }
        foreach ($this->directories->enabledDirectories() as $directory) {
            if ($tenantId !== null && $directory->tenantId !== $tenantId) {
                continue;
            }
            if (!$directory->autoProvision) {
                continue;
            }
            $entry = $this->directories->authenticateEntry($directory, $email, $password);
            if ($entry === null) {
                continue;
            }
            $resolvedEmail = strtolower(trim((string) ($entry['email'] ?? '')));
            if ($resolvedEmail === '' || !filter_var($resolvedEmail, FILTER_VALIDATE_EMAIL)) {
                $resolvedEmail = $email;
            }
            $already = $this->users->findByTenantEmail($directory->tenantId, $resolvedEmail);
            if ($already !== null) {
                if ($already->tenantId === $directory->tenantId && $already->authSource === 'ldap' && $already->active) {
                    return $this->syncExisting($already, $directory, $entry);
                }
                continue;
            }
            $user = $this->provisionUser($directory, $entry, $resolvedEmail);
            if ($user !== null) {
                return $user;
            }
        }
        return null;
    }

    /**
     * Ensure a directory user exists as a tenant user/contact when an agent
     * selects/logs a request for them. Only searches the active tenant's
     * configured tree scope and only when auto-provisioning is enabled.
     */
    public function ensureRequesterFromDirectory(AuthContextDTO $ctx, string $email): ?UserDTO
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $existing = $this->users->findByTenantEmail($ctx->tenant->id, $email);
        if ($existing !== null) {
            return $existing;
        }
        $directory = $this->directoryRepo->find($ctx->tenant->id);
        if ($directory === null || !$directory->enabled || !$directory->autoProvision) {
            return null;
        }
        $entry = $this->directories->findEntry($directory, $email);
        if ($entry === null) {
            return null;
        }
        $resolvedEmail = strtolower(trim((string) ($entry['email'] ?? '')));
        if ($resolvedEmail === '' || !filter_var($resolvedEmail, FILTER_VALIDATE_EMAIL)) {
            $resolvedEmail = $email;
        }
        $existing = $this->users->findByTenantEmail($ctx->tenant->id, $resolvedEmail);
        if ($existing !== null) {
            return $existing;
        }
        if ($this->readOnly) {
            return null;
        }
        $entry['email'] = $resolvedEmail;
        $user = $this->provisionUser($directory, $entry, $resolvedEmail);
        if ($user !== null) {
            return $user;
        }
        return null;
    }

    /**
     * Sync profile fields, mapped roles and linked customer contact for an
     * existing directory user (called on login).
     *
     * @param array<string, mixed> $entry
     */
    public function syncExisting(UserDTO $user, TenantDirectoryDTO $directory, array $entry): UserDTO
    {
        $name = trim((string) ($entry['name'] ?? ''));
        if ($name !== '' && $name !== $user->name) {
            $user->name = $name;
        }
        foreach (['title', 'phone', 'location'] as $field) {
            $value = trim((string) ($entry[$field] ?? ''));
            if ($value !== '' && $value !== ($user->{$field} ?? '')) {
                $user->{$field} = $value;
            }
        }
        $this->applyMappedRoles($user, $directory, $entry, false);
        $now = Dates::now();
        $user->directoryGroupsSyncedAt = $now;
        $user->directoryGroupsSyncError = null;
        $user->updatedAt = $now;
        $this->users->save($user);
        $this->ensureCustomerContact($user, $directory, $entry);
        return $user;
    }

    /**
     * Admin-triggered refresh of directory group memberships for existing
     * LDAP/AD users so ACL changes apply without waiting for each user login.
     *
     * @return array<string, mixed>
     */
    public function syncTenantGroups(AuthContextDTO $ctx, string $tenantId): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_directory', 'sync_groups', CorePolicies::directoryObject($tenantId))
            : ($ctx->isMasterAdmin() || ($ctx->tenant->id === $tenantId && $ctx->canAny(['core:admin.users', 'core:admin.tenant', 'core:admin.auth'])));
        if (!$allowed) {
            throw HttpException::forbidden("Only master administrators or the tenant's own administrators can refresh directory groups.");
        }
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only. Directory groups cannot be refreshed.');
        }
        $directory = $this->directoryRepo->find($tenantId);
        if ($directory === null || !$directory->enabled) {
            throw HttpException::conflict('No enabled LDAP / Active Directory connection is configured for this tenant.', 'directory_not_configured');
        }
        $startedAt = Dates::now();
        $processed = 0;
        $synced = 0;
        $failed = 0;
        $errors = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->authSource !== 'ldap' || !$user->active || $user->apiOnly || $user->accountType === 'service') {
                continue;
            }
            if ($user->directoryId !== null && $user->directoryId !== $directory->id) {
                continue;
            }
            $processed++;
            try {
                $entry = $this->directories->findEntryStrict($directory, $user->email);
                if ($entry === null) {
                    throw new \RuntimeException('Directory user was not found in the configured scope.');
                }
                $this->syncExisting($user, $directory, $entry);
                $synced++;
            } catch (\Throwable $e) {
                $failed++;
                $message = trim($e->getMessage()) !== '' ? trim($e->getMessage()) : 'Directory group refresh failed.';
                $user->directoryGroupsSyncError = $message;
                $user->updatedAt = Dates::now();
                try {
                    $this->users->save($user);
                } catch (\Throwable) {
                }
                $errors[] = ['userId' => $user->id, 'email' => $user->email, 'message' => $message];
            }
        }
        $finishedAt = Dates::now();
        return [
            'tenantId' => $tenantId,
            'directoryId' => $directory->id,
            'startedAt' => $startedAt,
            'finishedAt' => $finishedAt,
            'processed' => $processed,
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
            'groupSync' => $this->groupSyncStatus($tenantId),
        ];
    }

    /** @return array{lastSyncedAt:?string,syncedUsers:int,failedUsers:int,errors:array<int,array<string,string>>} */
    public function groupSyncStatus(string $tenantId): array
    {
        $last = null;
        $synced = 0;
        $errors = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->authSource !== 'ldap' || !$user->active) {
                continue;
            }
            if ($user->directoryGroupsSyncedAt !== null && ($last === null || $user->directoryGroupsSyncedAt > $last)) {
                $last = $user->directoryGroupsSyncedAt;
            }
            if ($user->directoryGroupsSyncedAt !== null) {
                $synced++;
            }
            if ($user->directoryGroupsSyncError !== null && $user->directoryGroupsSyncError !== '') {
                $errors[] = ['userId' => $user->id, 'email' => $user->email, 'message' => $user->directoryGroupsSyncError];
            }
        }
        return [
            'lastSyncedAt' => $last,
            'syncedUsers' => $synced,
            'failedUsers' => count($errors),
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function provisionUser(TenantDirectoryDTO $directory, array $entry, string $email): ?UserDTO
    {
        $tenant = $this->tenants->find($directory->tenantId);
        if ($tenant === null) {
            return null;
        }
        $now = Dates::now();
        $user = new UserDTO(
            id: Ids::new('usr'),
            tenantId: $directory->tenantId,
            name: trim((string) ($entry['name'] ?? '')) ?: explode('@', $email)[0],
            email: $email,
            title: trim((string) ($entry['title'] ?? '')),
            passwordHash: '',
            roles: [],
            groupIds: [],
            active: true,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
            assignments: [],
            authSource: 'ldap',
            externalId: trim((string) ($entry['dn'] ?? '')) ?: null,
            directoryId: $directory->id,
            apiTokens: [],
            accountType: 'person',
            apiOnly: false,
            phone: trim((string) ($entry['phone'] ?? '')) ?: null,
            location: trim((string) ($entry['location'] ?? '')) ?: null,
            directoryRoleKeys: [],
        );
        $this->applyMappedRoles($user, $directory, $entry, true);
        $user->directoryGroupsSyncedAt = $now;
        $this->users->save($user);
        $this->ensureCustomerContact($user, $directory, $entry);
        return $user;
    }

    /**
     * Reconcile role assignments: manual assignments are preserved, old
     * directory-mapped assignments are removed and current group mappings are
     * applied. Falls back to the configured default role for new users with no
     * matching group mapping.
     *
     * @param array<string, mixed> $entry
     */
    private function applyMappedRoles(UserDTO $user, TenantDirectoryDTO $directory, array $entry, bool $isNew): void
    {
        $groups = is_array($entry['groups'] ?? null) ? $entry['groups'] : [];
        $user->directoryGroups = array_values(array_filter(array_map('strval', $groups)));
        $mapped = [];
        foreach ($directory->roleMappings as $mapping) {
            $role = Roles::canonical((string) ($mapping['role'] ?? ''));
            if ($role === '' || in_array($role, [Roles::MASTER, Roles::TENANT_ADMIN], true)) {
                continue;
            }
            if (!$this->groupMatches((string) ($mapping['group'] ?? ''), $groups)) {
                continue;
            }
            $assignment = new RoleAssignmentDTO($role, RoleAssignmentDTO::SCOPE_TENANT, null);
            $mapped[$assignment->key()] = $assignment;
        }
        $oldKeys = $isNew ? [] : array_values($user->directoryRoleKeys);
        $kept = [];
        foreach ($user->assignments as $assignment) {
            if (!in_array($assignment->key(), $oldKeys, true)) {
                $kept[$assignment->key()] = $assignment;
            }
        }
        $directoryKeys = [];
        foreach ($mapped as $key => $assignment) {
            $kept[$key] = $assignment;
            $directoryKeys[] = $key;
        }
        if ($isNew && $kept === []) {
            $defaultRole = Roles::canonical($directory->defaultRole !== '' ? $directory->defaultRole : Roles::SERVICE_REQUESTER);
            if (in_array($defaultRole, [Roles::MASTER, Roles::TENANT_ADMIN], true) || $defaultRole === '') {
                $defaultRole = Roles::SERVICE_REQUESTER;
            }
            $default = new RoleAssignmentDTO($defaultRole, RoleAssignmentDTO::SCOPE_TENANT, null);
            $kept[$default->key()] = $default;
            $directoryKeys[] = $default->key();
        }
        $user->assignments = array_values($kept);
        $user->roles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $user->assignments)));
        $user->directoryRoleKeys = array_values(array_unique($directoryKeys));
    }

    /** @param string[] $userGroups */
    private function groupMatches(string $mappingGroup, array $userGroups): bool
    {
        $wantedFull = mb_strtolower(trim($mappingGroup));
        $wantedCn = $this->groupCommonName($mappingGroup);
        foreach ($userGroups as $group) {
            $candidate = mb_strtolower(trim((string) $group));
            if ($candidate === '' || $wantedFull === '') {
                continue;
            }
            if ($candidate === $wantedFull) {
                return true;
            }
            $candidateCn = $this->groupCommonName((string) $group);
            if ($wantedCn !== '' && ($candidateCn === $wantedCn || $candidate === $wantedCn || $wantedFull === $candidateCn)) {
                return true;
            }
        }
        return false;
    }

    private function groupCommonName(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\s*cn\s*=\s*([^,]+)/i', $value, $m) === 1) {
            return mb_strtolower(trim(stripslashes(trim($m[1]))));
        }
        return mb_strtolower($value);
    }

    /** @param array<string, mixed> $entry */
    private function ensureCustomerContact(UserDTO $user, TenantDirectoryDTO $directory, array $entry): void
    {
        try {
            $tenant = $this->tenants->find($directory->tenantId);
            if ($tenant === null) {
                return;
            }
            if (trim((string) ($entry['email'] ?? '')) === '') {
                $entry['email'] = $user->email;
            }
            $this->customers->ensureDirectoryContact($tenant, $directory, $entry, $user);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] Could not link LDAP user to customer contact: ' . $e->getMessage());
        }
    }
}
