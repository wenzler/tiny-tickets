<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\DirectoryProvisioningService;
use TinyTickets\Support\Input;

/**
 * Verifies an interactive email + password pair through the selected user
 * directory provider (local password hash or tenant LDAP/AD bind). Shared by
 * the login form and Basic/Apache authentication. API-only / service accounts
 * are hard-rejected here because they may only use bearer API tokens.
 */
final class CredentialVerifier
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly UserDirectoryManager $directories,
        private readonly ?DirectoryProvisioningService $provisioning = null,
    ) {
    }

    public function verify(string $email, string $password, ?string $tenantId = null): ?UserDTO
    {
        $email = Input::normalizeEmail($email);
        if ($email === '' || $password === '') {
            return null;
        }
        $user = $this->findUser($email, $tenantId);
        if ($user === null) {
            return $this->provisioning?->authenticate($email, $password, $tenantId);
        }
        if (!$user->active) {
            return null;
        }
        if ($user->apiOnly || $user->accountType === 'service') {
            return null;
        }
        if ($user->authSource === 'ldap' && $this->provisioning !== null) {
            return $this->provisioning->authenticate($email, $password, $tenantId ?? $user->tenantId);
        }
        if ($user->authSource === 'oidc') {
            return null;
        }
        if (!$this->directories->authenticate($user, $password)) {
            return null;
        }
        return $user;
    }

    private function findUser(string $email, ?string $tenantId): ?UserDTO
    {
        if ($tenantId !== null) {
            $tenantUser = $this->users->findByTenantEmail($tenantId, $email);
            if ($tenantUser !== null) {
                return $tenantUser;
            }
            // Platform principals live above tenants (tenantId null) and may
            // enter a resolved tenant realm when their grant allows it. The
            // AuthService still checks userCanAccessTenant after verification.
            $globals = array_values(array_filter(
                $this->users->findAllByEmail($email),
                static fn (UserDTO $user): bool => $user->tenantId === null
            ));
            return count($globals) === 1 ? $globals[0] : null;
        }
        $matches = $this->users->findAllByEmail($email);
        return count($matches) === 1 ? $matches[0] : null;
    }
}
