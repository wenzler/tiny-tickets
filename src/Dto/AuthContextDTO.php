<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use TinyTickets\Support\Roles;

/**
 * The authenticated actor for a request: the user, the tenant they are acting
 * in, flattened role permissions and scoped role assignments. API tokens may
 * further restrict the actor to a subset of permissions.
 */
final class AuthContextDTO
{
    /**
     * @param string[] $permissions effective capabilities (role permissions, filtered by token abilities)
     * @param string[]|null $tokenAbilities null for interactive/API full access; list of abilities for restricted API tokens
     * @param array<string, string[]> $rolePermissionsByRole role id => permission list
     */
    public function __construct(
        public ?UserDTO $user,
        public TenantDTO $tenant,
        public array $permissions,
        public ?array $tokenAbilities = null,
        public ?string $tokenId = null,
        public array $rolePermissionsByRole = [],
        /** Delegated app token identity (null for interactive sessions and user API tokens). */
        public ?string $callingApp = null,
        /** @var string[]|null scopes embedded in a delegated app token */
        public ?array $appScopes = null,
        /** Provider app audience embedded in a delegated app token. */
        public ?string $appProvider = null,
        public ?string $appTokenId = null,
        public ?int $appTokenExpiresAt = null,
        /** Actor kind: user, service_principal or app (actorless provider principal). */
        public string $actorType = 'user',
        /** App credential id/version for service-principal and actorless app tokens. */
        public ?string $credentialId = null,
        public ?int $credentialVersion = null,
        /** Display label for actorless/app principals without a user row. */
        public ?string $actorLabel = null,
        public bool $actorless = false,
        /** Connected-installation peer trust binding carried by federated app tokens. */
        public ?string $peerId = null,
        public ?string $peerInstallId = null,
    ) {
    }

    public function can(string $permission): bool
    {
        if (!$this->tokenAllows($permission)) {
            return false;
        }
        return in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
    }

    /** @param string[] $permissions */
    public function canAny(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->can($permission)) {
                return true;
            }
        }
        return false;
    }

    /** True when the actor has this permission on the whole active tenant. */
    public function tenantCan(string $permission): bool
    {
        if (!$this->tokenAllows($permission)) {
            return false;
        }
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT) {
                if ($assignment->scopeId !== null && $assignment->scopeId !== '' && $assignment->scopeId !== $this->tenant->id) {
                    continue;
                }
                if ($this->roleAllows($assignment->role, $permission)) {
                    return true;
                }
            } elseif ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS) {
                if ($this->roleAllows($assignment->role, $permission)) {
                    return true;
                }
            }
        }
        // A master administrator is global; grant tenant-wide access on the active tenant.
        if ($this->isMasterAdmin() && $this->tokenAllows($permission)) {
            return true;
        }
        return false;
    }

    public function roleAllows(string $role, string $permission): bool
    {
        $perms = $this->rolePermissionsByRole[$role] ?? [];
        return in_array('*', $perms, true) || in_array($permission, $perms, true);
    }

    public function tokenAllows(string $permission): bool
    {
        if ($this->tokenAbilities === null) {
            return true;
        }
        return in_array('*', $this->tokenAbilities, true) || in_array($permission, $this->tokenAbilities, true);
    }

    /**
     * Does any scoped assignment grant the permission on one of the supplie
     * scope ids (or the specific scope id)?
     *
     * @param string[] $scopeIds
     */
    public function allowsScoped(string $permission, string $scopeType, array $scopeIds): bool
    {
        if (!$this->tokenAllows($permission)) {
            return false;
        }
        if ($this->tenantCan($permission)) {
            return true;
        }
        $scopeIds = array_values(array_filter(array_map('strval', $scopeIds), static fn (string $id): bool => $id !== ''));
        if ($scopeIds === []) {
            return false;
        }
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== $scopeType || $assignment->scopeId === null) {
                continue;
            }
            if (in_array($assignment->scopeId, $scopeIds, true) && $this->roleAllows($assignment->role, $permission)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Queue (support group) ids explicitly scoped for any of the permissions.
     *
     * @param string[] $permissions
     * @return string[]
     */
    public function scopedQueueIds(array $permissions): array
    {
        $out = [];
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_QUEUE || $assignment->scopeId === null) {
                continue;
            }
            foreach ($permissions as $permission) {
                if ($this->tokenAllows($permission) && $this->roleAllows($assignment->role, $permission)) {
                    if (!in_array($assignment->scopeId, $out, true)) {
                        $out[] = $assignment->scopeId;
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * CI (asset) ids explicitly scoped for any of the permissions.
     *
     * @param string[] $permissions
     * @return string[]
     */
    public function scopedCiIds(array $permissions): array
    {
        $out = [];
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_CI || $assignment->scopeId === null) {
                continue;
            }
            foreach ($permissions as $permission) {
                if ($this->tokenAllows($permission) && $this->roleAllows($assignment->role, $permission)) {
                    if (!in_array($assignment->scopeId, $out, true)) {
                        $out[] = $assignment->scopeId;
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /** @return string[] shared kernel Teams & groups ids the actor belongs to */
    public function teamIds(): array
    {
        if ($this->user === null) {
            return [];
        }
        $out = [];
        foreach ($this->user->groupIds as $groupId) {
            if (is_string($groupId) && $groupId !== '' && !in_array($groupId, $out, true)) {
                $out[] = $groupId;
            }
        }
        return $out;
    }

    public function isTeamMember(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->teamIds(), true);
    }

    /**
     * Shared group ids explicitly carrying this permission through a team-scoped
     * role assignment (tenant-wide capability holders are not listed).
     *
     * @param string[] $permissions
     * @return string[]
     */
    public function scopedTeamIds(array $permissions): array
    {
        $out = [];
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_TEAM || $assignment->scopeId === null) {
                continue;
            }
            foreach ($permissions as $permission) {
                if ($this->tokenAllows($permission) && $this->roleAllows($assignment->role, $permission)) {
                    if (!in_array($assignment->scopeId, $out, true)) {
                        $out[] = $assignment->scopeId;
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /** True when the actor has the permission tenant-wide or via team-scoped role assignment. */
    public function managesTeam(string $teamId, array $permissions): bool
    {
        if ($teamId === '') {
            return false;
        }
        foreach ($permissions as $permission) {
            if ($this->allowsScoped((string) $permission, RoleAssignmentDTO::SCOPE_TEAM, [$teamId])) {
                return true;
            }
        }
        return false;
    }

    public function hasRole(string $role): bool
    {
        return $this->user !== null && $this->user->hasRole(Roles::canonical($role));
    }

    public function isPlatformAdmin(): bool
    {
        return $this->hasRole(Roles::MASTER) || $this->hasRole(Roles::PLATFORM_ADMIN);
    }

    /** True when the principal has an explicit tenant-administrator grant for the active tenant. */
    public function hasTenantAdminGrant(?string $tenantId = null): bool
    {
        if ($this->hasRole(Roles::MASTER)) {
            return true;
        }
        $target = $tenantId ?? $this->tenant->id;
        foreach (($this->user?->assignments ?? []) as $assignment) {
            if ($assignment->role !== Roles::TENANT_ADMIN) {
                continue;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS) {
                return true;
            }
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                && ($assignment->scopeId === null || $assignment->scopeId === '' || $assignment->scopeId === $target)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compatibility helper for tenant-data bypass: master role (temporary
     * all-tenants composition) or a platform principal with a tenant-admin grant.
     */
    public function isMasterAdmin(): bool
    {
        return $this->user !== null && ($this->hasRole(Roles::MASTER) || ($this->isPlatformAdmin() && $this->hasTenantAdminGrant($this->tenant->id)));
    }

    public function isTokenAuth(): bool
    {
        return $this->tokenId !== null || $this->isAppToken();
    }

    /** True when the request was authenticated by a delegated cross-app token. */
    public function isAppToken(): bool
    {
        return $this->callingApp !== null && $this->appScopes !== null && $this->appProvider !== null;
    }

    /** True for non-human provider app tokens that have no user actor row. */
    public function isActorless(): bool
    {
        return $this->actorless || $this->user === null;
    }

    public function actorId(): ?string
    {
        return $this->user?->id;
    }

    public function actorName(): string
    {
        if ($this->user !== null) {
            return $this->user->name;
        }
        if ($this->actorLabel !== null && $this->actorLabel !== '') {
            return $this->actorLabel;
        }
        return $this->callingApp ?? 'app';
    }

    public function actorEmail(): ?string
    {
        return $this->user?->email;
    }

    public function actorKind(): string
    {
        if ($this->isActorless()) {
            return 'app';
        }
        return $this->actorType !== '' ? $this->actorType : 'user';
    }
}
