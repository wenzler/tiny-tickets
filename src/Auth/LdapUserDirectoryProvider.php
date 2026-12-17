<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserDirectoryProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\DirectoryService;

/**
 * LDAP / Active Directory identity source. All tenant accounts in a tenant
 * with a configured directory must be provisioned from this provider,
 * including tenant administrators and service accounts (which may only use
 * API tokens after provisioning). Master administrators are global above tenants.
 */
final class LdapUserDirectoryProvider implements UserDirectoryProviderInterface
{
    public function __construct(
        private readonly TenantDirectoryRepositoryInterface $directories,
        private readonly DirectoryService $directoryService,
    ) {
    }

    public function type(): string
    {
        return 'ldap';
    }

    public function supports(UserDTO $user): bool
    {
        return $user->authSource === 'ldap';
    }

    public function authenticate(UserDTO $user, string $password): bool
    {
        if (!$this->supports($user)) {
            return false;
        }
        return $this->directoryService->authenticate($user, $password);
    }

    public function lookup(AuthContextDTO $ctx, string $query): array
    {
        return $this->directoryService->lookup($ctx, $query);
    }

    public function resolveSource(AuthContextDTO $ctx, array $input, ?UserDTO $existing, array &$errors): array
    {
        $directory = $this->directories->find($ctx->tenant->id);
        if ($directory === null) {
            $errors['authSource'] = 'No LDAP / Active Directory connection is configured for this tenant.';
            return ['authSource' => 'ldap', 'externalId' => null, 'directoryId' => null];
        }
        $requested = isset($input['authSource']) && is_string($input['authSource']) ? strtolower(trim($input['authSource'])) : '';
        if ($requested !== '' && $requested !== 'ldap') {
            $errors['authSource'] = 'This tenant uses LDAP / Active Directory; all tenant accounts (people and service accounts) must come from the directory.';
        }
        $externalId = isset($input['externalId']) && is_string($input['externalId']) ? trim($input['externalId']) : null;
        if (($externalId === null || $externalId === '') && $existing !== null && $existing->authSource === 'ldap') {
            $externalId = $existing->externalId;
        }
        if ($externalId === null || $externalId === '') {
            $errors['externalId'] = 'Select a directory user / service account entry (LDAP DN) to provision.';
        } elseif (!isset($errors['externalId']) && !$this->directoryService->entryExists($directory, $externalId)) {
            $errors['externalId'] = 'The selected user / service account was not found in the configured LDAP / Active Directory.';
        }
        return ['authSource' => 'ldap', 'externalId' => $externalId, 'directoryId' => $directory->id];
    }
}
