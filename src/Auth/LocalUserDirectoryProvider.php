<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\UserDirectoryProviderInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Roles;

/**
 * Local password provider backed by password hashes in secrets.json. Master
 * administrators always resolve to this provider, even for LDAP tenants.
 */
final class LocalUserDirectoryProvider implements UserDirectoryProviderInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly bool $readOnly = false,
    ) {
    }

    public function type(): string
    {
        return 'local';
    }

    public function supports(UserDTO $user): bool
    {
        return $user->authSource === 'local';
    }

    public function authenticate(UserDTO $user, string $password): bool
    {
        if (!$this->supports($user) || $user->passwordHash === '') {
            return false;
        }
        if (!password_verify($password, $user->passwordHash)) {
            return false;
        }
        if (!$this->readOnly && password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $user->passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $user->updatedAt = Dates::now();
            $this->users->save($user);
        }
        return true;
    }

    public function lookup(AuthContextDTO $ctx, string $query): array
    {
        throw HttpException::conflict('No LDAP / Active Directory connection is configured for this tenant.', 'directory_not_configured');
    }

    public function resolveSource(AuthContextDTO $ctx, array $input, ?UserDTO $existing, array &$errors): array
    {
        $requested = isset($input['authSource']) && is_string($input['authSource']) ? strtolower(trim($input['authSource'])) : '';
        if ($requested === '' && $existing !== null && $existing->authSource === 'oidc') {
            return ['authSource' => 'oidc', 'externalId' => $existing->externalId, 'directoryId' => null];
        }
        if ($requested === 'oidc') {
            $externalId = isset($input['externalId']) && is_string($input['externalId']) ? trim($input['externalId']) : null;
            return ['authSource' => 'oidc', 'externalId' => $externalId !== '' ? $externalId : null, 'directoryId' => null];
        }
        if ($requested !== '' && $requested !== 'local') {
            $errors['authSource'] = 'This account uses local authentication; LDAP / Active Directory is not configured.';
        }
        return ['authSource' => 'local', 'externalId' => null, 'directoryId' => null];
    }
}
