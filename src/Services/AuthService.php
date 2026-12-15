<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Auth\AuthManager;
use TinyTickets\Auth\LocalPasswordVerifier;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Session;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Authentication and tenant context resolution.
 *
 * Two authentication paths share the same password verification and user DB:
 *  - interactive login (email + password form, verified against secrets.json);
 *  - request-based providers registered in AuthManager (HTTP Basic, Apache
 *    Basic Auth via REMOTE_USER, or a future LDAP provider).
 *
 * A successful provider authentication establishes the same hardened PHP
 * session as form login, so the SPA keeps working with cookies + CSRF. The
 * fingerprint of the provider credentials is cached in the session (together
 * with the current password hash) so the password is not re-hashed on every
 * request; if the password or the presented credentials change, they are
 * verified again against secrets.json.
 */
final class AuthService
{
    private ?Request $request = null;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly ItsmConfig $config,
        private readonly Session $session,
        private readonly LoginThrottle $throttle,
        private readonly AuthManager $authManager,
        private readonly LocalPasswordVerifier $passwords,
    ) {
    }

    /** Set by App::handle() so request-based auth providers can inspect headers / REMOTE_USER. */
    public function setRequest(?Request $request): void
    {
        $this->request = $request;
    }

    public function login(string $email, string $password, string $ip): AuthContextDTO
    {
        $email = Input::normalizeEmail($email);
        if ($email === '' || $password === '') {
            throw HttpException::validation([
                'email' => $email === '' ? 'Enter your email address.' : '',
                'password' => $password === '' ? 'Enter your password.' : '',
            ], 'Enter your email address and password.');
        }

        $this->throttle->assertAllowed($ip, $email);
        $user = $this->passwords->verify($email, $password);
        if ($user === null) {
            $this->throttle->recordFailure($ip, $email);
            throw HttpException::unauthorized('Invalid email or password.', 'invalid_credentials');
        }

        $this->throttle->recordSuccess($ip, $email);
        $now = Dates::now();
        $user->lastLoginAt = $now;
        $user->updatedAt = $now;
        $this->users->save($user);

        return $this->establishSession($user, $user->tenantId);
    }

    /** Rotate the session and CSRF token, then sign the user in. */
    public function establishSession(
        UserDTO $user,
        string $tenantId,
        ?string $providerName = null,
        ?string $providerFingerprint = null,
    ): AuthContextDTO {
        $this->session->regenerate();
        $this->session->set('user_id', $user->id);
        $this->session->set('active_tenant_id', $tenantId);
        $this->session->set('csrf_token', Ids::token(32));
        if ($providerName !== null && $providerFingerprint !== null) {
            $this->session->set('auth_provider', $providerName);
            $this->session->set('auth_fingerprint', hash('sha256', $providerFingerprint . '|' . $user->passwordHash));
        } else {
            $this->session->forget('auth_provider');
            $this->session->forget('auth_fingerprint');
        }
        return $this->contextForUser($user, $tenantId);
    }

    public function logout(): void
    {
        $this->session->destroy();
    }

    public function currentContext(): ?AuthContextDTO
    {
        $sessionUser = null;
        $userId = $this->session->get('user_id');
        if (is_string($userId) && $userId !== '') {
            $user = $this->users->findById($userId);
            if ($user === null || !$user->active) {
                $this->clearAuth();
            } else {
                $sessionUser = $user;
            }
        }

        // Request-based providers (HTTP Basic / Apache REMOTE_USER / future LDAP)
        if ($this->request !== null) {
            $detected = $this->authManager->detect($this->request);
            if ($detected !== null) {
                $provider = $detected['provider'];
                $expectedFingerprint = hash('sha256', $detected['fingerprint'] . '|' . ($sessionUser?->passwordHash ?? ''));
                $storedProvider = $this->session->get('auth_provider');
                $storedFingerprint = $this->session->get('auth_fingerprint');
                $sessionMatchesCredentials = $sessionUser !== null
                    && $storedProvider === $provider->name()
                    && is_string($storedFingerprint)
                    && hash_equals($storedFingerprint, $expectedFingerprint);

                if (!$sessionMatchesCredentials) {
                    $verified = $provider->authenticate($this->request);
                    if ($verified === null) {
                        $this->clearAuth();
                        return null;
                    }
                    return $this->establishProviderSession($verified, $provider->name(), $detected['fingerprint']);
                }
            }
        }

        if ($sessionUser === null) {
            return null;
        }
        $user = $sessionUser;

        $activeTenantId = $this->session->get('active_tenant_id');
        $activeTenantId = is_string($activeTenantId) && $activeTenantId !== '' ? $activeTenantId : $user->tenantId;
        if (!$user->hasRole('master_admin') || $this->tenants->find($activeTenantId) === null) {
            $activeTenantId = $user->tenantId;
            $this->session->set('active_tenant_id', $activeTenantId);
        }

        return $this->contextForUser($user, $activeTenantId);
    }

    public function requireContext(): AuthContextDTO
    {
        $ctx = $this->currentContext();
        if ($ctx === null) {
            throw HttpException::unauthorized();
        }
        return $ctx;
    }

    public function switchTenant(AuthContextDTO $ctx, string $tenantId): AuthContextDTO
    {
        if (!$ctx->isMasterAdmin()) {
            throw HttpException::forbidden('Only master administrators can switch tenants.');
        }
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $this->session->set('active_tenant_id', $tenantId);
        return $this->contextForUser($ctx->user, $tenantId);
    }

    public function contextForUser(UserDTO $user, ?string $activeTenantId = null): AuthContextDTO
    {
        $tenantId = $user->hasRole('master_admin') && $activeTenantId !== null ? $activeTenantId : $user->tenantId;
        $tenant = $this->tenants->find($tenantId) ?? $this->tenants->find($user->tenantId);
        if ($tenant === null) {
            throw new \RuntimeException('The user is not attached to an existing tenant.');
        }
        return new AuthContextDTO(
            user: $user,
            tenant: $tenant,
            permissions: $this->config->permissionsForRoles($user->roles),
        );
    }

    private function establishProviderSession(UserDTO $user, string $providerName, string $fingerprint): AuthContextDTO
    {
        $now = Dates::now();
        $user->lastLoginAt = $now;
        $user->updatedAt = $now;
        $this->users->save($user);
        return $this->establishSession($user, $user->tenantId, $providerName, $fingerprint);
    }

    private function clearAuth(): void
    {
        $this->session->forget('user_id');
        $this->session->forget('active_tenant_id');
        $this->session->forget('auth_provider');
        $this->session->forget('auth_fingerprint');
    }
}
