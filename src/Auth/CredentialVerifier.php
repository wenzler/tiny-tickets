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
    private const DEMO_EMAIL_DOMAIN = 'northwind.example';
    private const LEGACY_DEMO_LOGINS = [
        'demo',
        'demo-admin',
        'demo-tenant-admin',
        'demo-user',
        'demo-agent',
        'demo-service-owner',
        'demo-project-owner',
        'demo-drawer-owner',
        'demo-data-admin',
        'demo-data-manager',
    ];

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
        $user = $this->resolveDemoAlias($email);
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
        if (!$this->directories->authenticate($user, $password)) {
            return null;
        }
        return $this->repairLegacyDemoEmail($user, $password);
    }

    private function resolveDemoAlias(string $email): ?UserDTO
    {
        $user = $this->users->findByEmail($email);
        if ($user !== null) {
            return $user;
        }
        if (!str_contains($email, '@')) {
            return $this->users->findByEmail($email . '@' . self::DEMO_EMAIL_DOMAIN);
        }
        $suffix = '@' . self::DEMO_EMAIL_DOMAIN;
        if (str_ends_with($email, $suffix)) {
            $local = substr($email, 0, -strlen($suffix));
            if (in_array($local, self::LEGACY_DEMO_LOGINS, true)) {
                return $this->users->findByEmail($local);
            }
        }
        return null;
    }

    /** Upgrade old bare demo identifiers on successful demo login so request forms become valid. */
    private function repairLegacyDemoEmail(UserDTO $user, string $password): UserDTO
    {
        if ($password !== 'demo' || !in_array($user->email, self::LEGACY_DEMO_LOGINS, true)) {
            return $user;
        }
        $target = $user->email . '@' . self::DEMO_EMAIL_DOMAIN;
        $existing = $this->users->findByEmail($target);
        if ($existing === null || $existing->id === $user->id) {
            $user->email = $target;
        }
        return $user;
    }
}
