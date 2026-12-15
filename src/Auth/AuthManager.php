<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Core\Request;
use TinyTickets\Dto\UserDTO;

/**
 * Ordered registry of request-based authentication providers.
 *
 * The first provider that reports credentials on the request is used. Adding
 * LDAP later is a matter of implementing AuthProviderInterface and calling
 * `$authManager->add(new LdapAuthProvider(...))` in App::makeAuthManager().
 */
final class AuthManager
{
    /** @var AuthProviderInterface[] */
    private array $providers = [];

    public function add(AuthProviderInterface $provider): void
    {
        $this->providers[] = $provider;
    }

    /** @return AuthProviderInterface[] */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * @return array{provider:AuthProviderInterface, fingerprint:string}|null
     */
    public function detect(Request $request): ?array
    {
        foreach ($this->providers as $provider) {
            $fingerprint = $provider->credentialsFingerprint($request);
            if ($fingerprint !== null) {
                return ['provider' => $provider, 'fingerprint' => $fingerprint];
            }
        }
        return null;
    }

    public function authenticate(Request $request): ?UserDTO
    {
        $detected = $this->detect($request);
        if ($detected === null) {
            return null;
        }
        return $detected['provider']->authenticate($request);
    }
}
