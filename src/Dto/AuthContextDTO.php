<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * The authenticated actor for a request: the user, the tenant they are acting
 * in and the flattened permissions derived from their roles.
 */
final class AuthContextDTO
{
    /** @param string[] $permissions */
    public function __construct(
        public UserDTO $user,
        public TenantDTO $tenant,
        public array $permissions,
    ) {
    }

    public function can(string $permission): bool
    {
        return in_array('*', $this->permissions, true) || in_array($permission, $this->permissions, true);
    }

    public function hasRole(string $role): bool
    {
        return $this->user->hasRole($role);
    }

    public function isMasterAdmin(): bool
    {
        return $this->hasRole('master_admin');
    }

    /** True for agents, managers and administrators (anyone who can work incidents). */
    public function isStaff(): bool
    {
        return $this->can('tickets.update') || $this->can('tickets.viewAll') || $this->can('tickets.viewGroup');
    }
}
