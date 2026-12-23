<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserDirectoryProviderInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Roles;

/**
 * Selects the right identity provider for a tenant/user and enforces the
 * one-namespace-per-tenant rule:
 *  - a tenant with a configured directory uses LDAP for every tenant user
 *    (people, tenant administrators and service accounts alike);
 *  - a local tenant uses local accounts for everyone;
 *  - core:master_administrator records exist globally above tenants and are always
 *    local installation-level accounts (not members of any tenant namespace).
 */
final class UserDirectoryManager
{
    public function __construct(
        private readonly LocalUserDirectoryProvider $local,
        private readonly LdapUserDirectoryProvider $ldap,
        private readonly TenantDirectoryRepositoryInterface $directories,
    ) {
    }

    public function providerForUser(UserDTO $user): ?UserDirectoryProviderInterface
    {
        return match ($user->authSource) {
            'ldap' => $this->ldap,
            'local' => $this->local,
            default => null,
        };
    }

    public function tenantUsesLdap(string $tenantId): bool
    {
        $directory = $this->directories->find($tenantId);
        return $directory !== null && $directory->enabled;
    }

    public function authenticate(UserDTO $user, string $password): bool
    {
        // Hard API-only switch: service / API-key-only accounts never
        // authenticate interactively, regardless of provider/source.
        if ($user->apiOnly || $user->accountType === 'service' || !$user->active) {
            return false;
        }
        $provider = $this->providerForUser($user);
        if ($provider === null) {
            return false;
        }
        return $provider->authenticate($user, $password);
    }

    /** @return array<int, array{externalId:string, name:string, email:string}> */
    public function lookup(AuthContextDTO $ctx, string $query): array
    {
        if (!$this->tenantUsesLdap($ctx->tenant->id)) {
            throw HttpException::conflict('No LDAP / Active Directory connection is configured for this tenant.', 'directory_not_configured');
        }
        return $this->ldap->lookup($ctx, $query);
    }

    /**
     * @param RoleAssignmentDTO[] $assignments target assignments for the user
     * @return array{authSource:string, externalId:?string, directoryId:?string}
     */
    public function resolveSource(AuthContextDTO $ctx, array $input, ?UserDTO $existing, array $assignments, array &$errors): array
    {
        $isGlobal = false;
        foreach ($assignments as $assignment) {
            if ($assignment instanceof RoleAssignmentDTO
                && in_array($assignment->role, [Roles::MASTER, Roles::PLATFORM_ADMIN], true)) {
                $isGlobal = true;
                break;
            }
        }
        $provider = ($isGlobal || !$this->tenantUsesLdap($ctx->tenant->id)) ? $this->local : $this->ldap;
        return $provider->resolveSource($ctx, $input, $existing, $errors);
    }
}
