<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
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
    ) {
    }

    /**
     * Authenticate a login (existing LDAP user or lazy JIT provisioning).
     * Returns the synced/provisioned user on success, null otherwise.
     */
    public function authenticate(string $email, string $password): ?UserDTO
    {
        $email = strtolower(trim($email));
        if ($email === '' || $password === '') {
            return null;
        }
        $existing = $this->users->findByEmail($email);
        if ($existing !== null) {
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
            $already = $this->users->findByEmail($resolvedEmail);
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
        $existing = $this->users->findByEmail($email);
        if ($existing !== null) {
            if ($existing->tenantId !== $ctx->tenant->id) {
                return null;
            }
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
        $existing = $this->users->findByEmail($resolvedEmail);
        if ($existing !== null) {
            return $existing->tenantId === $ctx->tenant->id ? $existing : null;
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
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        $this->ensureCustomerContact($user, $directory, $entry);
        return $user;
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
