<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\DirectoryService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Verifies an email + password pair against the configured backend for that
 * user: local accounts use the password hash in secrets.json; LDAP/Active
 * Directory users bind against the tenant's directory connection. Shared by
 * the interactive login form and the Basic/Apache authentication provider.
 */
final class CredentialVerifier
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DirectoryService $directories,
    ) {
    }

    public function verify(string $email, string $password): ?UserDTO
    {
        $email = Input::normalizeEmail($email);
        if ($email === '' || $password === '') {
            return null;
        }
        $user = $this->users->findByEmail($email);
        if ($user === null || !$user->active) {
            return null;
        }
        if ($user->authSource === 'ldap') {
            return $this->directories->authenticate($user, $password) ? $user : null;
        }
        if ($user->passwordHash === '' || !password_verify($password, $user->passwordHash)) {
            return null;
        }
        if (password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $user->passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $user->updatedAt = Dates::now();
            $this->users->save($user);
        }
        return $user;
    }
}
