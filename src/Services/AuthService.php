<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Session;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Session-based authentication and tenant context resolution.
 *
 * The PHP session stores only the user id, the active tenant id and the CSRF
 * token. The user record is reloaded from secrets.json on every request so
 * that deactivation and role changes take effect immediately.
 */
final class AuthService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly ItsmConfig $config,
        private readonly Session $session,
        private readonly LoginThrottle $throttle,
    ) {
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
        $user = $this->users->findByEmail($email);
        if ($user === null || !$user->active || !password_verify($password, $user->passwordHash)) {
            $this->throttle->recordFailure($ip, $email);
            throw HttpException::unauthorized('Invalid email or password.', 'invalid_credentials');
        }

        $this->throttle->recordSuccess($ip, $email);
        $now = Dates::now();
        if (password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $user->passwordHash = password_hash($password, PASSWORD_DEFAULT);
        }
        $user->lastLoginAt = $now;
        $user->updatedAt = $now;
        $this->users->save($user);

        return $this->establishSession($user, $user->tenantId);
    }

    /** Rotate the session and CSRF token, then sign the user in. */
    public function establishSession(UserDTO $user, string $tenantId): AuthContextDTO
    {
        $this->session->regenerate();
        $this->session->set('user_id', $user->id);
        $this->session->set('active_tenant_id', $tenantId);
        $this->session->set('csrf_token', Ids::token(32));
        return $this->contextForUser($user, $tenantId);
    }

    public function logout(): void
    {
        $this->session->destroy();
    }

    public function currentContext(): ?AuthContextDTO
    {
        $userId = $this->session->get('user_id');
        if (!is_string($userId) || $userId === '') {
            return null;
        }
        $user = $this->users->findById($userId);
        if ($user === null || !$user->active) {
            $this->clearAuth();
            return null;
        }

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

    private function clearAuth(): void
    {
        $this->session->forget('user_id');
        $this->session->forget('active_tenant_id');
    }
}
