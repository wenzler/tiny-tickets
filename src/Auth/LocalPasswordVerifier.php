<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Verifies an email + password pair against the password hashes in
 * secrets.json. Shared by the interactive login form and the Basic/Apache
 * authentication provider so both always enforce the same password.
 */
final class LocalPasswordVerifier
{
    public function __construct(private readonly UserRepositoryInterface $users)
    {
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
        if (!password_verify($password, $user->passwordHash)) {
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
