<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;

/**
 * Identity source provider. Implementations own authentication and directory
 * lookup for one authentication source (local, LDAP/AD, future OIDC/SAML),
 * while Tiny Tickets keeps the canonical tenant-bound user record for roles,
 * scoped assignments, audit ids, ownership and API tokens.
 */
interface UserDirectoryProviderInterface
{
    /** Stable provider key stored in UserDTO::$authSource (for example local or ldap). */
    public function type(): string;

    /** Whether this provider can authenticate the given user record. */
    public function supports(UserDTO $user): bool;

    /** Verify an interactive password for a user of this provider. */
    public function authenticate(UserDTO $user, string $password): bool;

    /**
     * Search the provider's directory for provisioning.
     *
     * @return array<int, array{externalId:string, name:string, email:string}>
     */
    public function lookup(AuthContextDTO $ctx, string $query): array;

    /**
     * Resolve/validate source fields for creating or updating a user.
     *
     * @param array<string, mixed> $input
     * @return array{authSource:string, externalId:?string, directoryId:?string}
     */
    public function resolveSource(AuthContextDTO $ctx, array $input, ?UserDTO $existing, array &$errors): array;
}
