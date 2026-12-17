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

    public function verify(string $email, string $password): ?UserDTO
    {
        $email = Input::normalizeEmail($email);
        if ($email === '' || $password === '') {
            return null;
        }
        $user = $this->users->findByEmail($email);
        if ($user === null) {
            return $this->provisioning?->authenticate($email, $password);
        }
        if (!$user->active) {
            return null;
        }
        if ($user->apiOnly || $user->accountType === 'service') {
            return null;
        }
        if ($user->authSource === 'ldap' && $this->provisioning !== null) {
            return $this->provisioning->authenticate($email, $password);
        }
        return $this->directories->authenticate($user, $password) ? $user : null;
    }
}
