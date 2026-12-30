<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Auth\AuthManager;
use TinyTickets\Auth\CredentialVerifier;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Session;
use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Authentication and tenant context resolution.
 *
 * Paths:
 *  - interactive login (email + password) and request-based providers (HTTP
 *    Basic / Apache Basic) both use CredentialVerifier, which routes local
 *    accounts to secrets.json password hashes and LDAP/AD users to their
 *    tenant's directory connection;
 *  - user API tokens (Authorization: Bearer tt_...) give CLI/application
 *    access without a session or CSRF token, restricted by token abilities.
 */
final class AuthService
{
    private ?Request $request = null;
    private ?RolePackRegistry $rolePacks = null;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly ItsmConfig $config,
        private readonly Session $session,
        private readonly LoginThrottle $throttle,
        private readonly AuthManager $authManager,
        private readonly CredentialVerifier $credentials,
        private readonly bool $readOnly = false,
        private readonly ?AppTokenService $appTokens = null,
        private readonly ?TenantResolver $tenantResolver = null,
        private readonly ?AuthSecurityService $security = null,
    ) {
    }

    public function setRolePackRegistry(?RolePackRegistry $rolePacks): void
    {
        $this->rolePacks = $rolePacks;
    }

    /** @return string[] */
    public function permissionsForRole(string $roleId): array
    {
        $permissions = $this->config->permissionsForRole($roleId);
        if ($this->rolePacks !== null) {
            foreach ($this->rolePacks->roleDefinitions() as $id => $role) {
                if ($id !== $roleId) {
                    continue;
                }
                foreach (array_merge($role->capabilities, is_array($role->metadata['authContextPermissions'] ?? null) ? $role->metadata['authContextPermissions'] : []) as $permission) {
                    if (is_string($permission) && trim($permission) !== '' && !in_array(trim($permission), $permissions, true)) {
                        $permissions[] = trim($permission);
                    }
                }
            }
            foreach ($this->rolePacks->mappedCapabilitiesForRole($roleId) as $permission) {
                if (!in_array($permission, $permissions, true)) {
                    $permissions[] = $permission;
                }
            }
        }
        return $permissions;
    }

    /** @param string[] $roles @return string[] */
    public function permissionsForRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $role) {
            foreach ($this->permissionsForRole((string) $role) as $permission) {
                if (!in_array($permission, $out, true)) {
                    $out[] = $permission;
                }
            }
        }
        return $out;
    }

    /** Set by App::handle() so request-based auth providers can inspect headers / REMOTE_USER. */
    public function setRequest(?Request $request): void
    {
        $this->request = $request;
    }

    public function isBearerRequest(?Request $request = null): bool
    {
        $request ??= $this->request;
        if ($request === null) {
            return false;
        }
        $header = $request->header('authorization');
        return is_string($header) && preg_match('/^\s*Bearer\s+\S+/i', $header) === 1;
    }

    public function login(string $email, string $password, string $ip, ?string $tenantId = null): AuthContextDTO
    {
        $email = Input::normalizeEmail($email);
        if ($email === '' || $password === '') {
            throw HttpException::validation([
                'email' => $email === '' ? 'Enter your email address.' : '',
                'password' => $password === '' ? 'Enter your password.' : '',
            ], 'Enter your email address and password.');
        }

        try {
            $this->throttle->assertAllowed($ip, $email);
        } catch (HttpException $e) {
            $this->security?->recordEvent($tenantId, null, 'login', 'throttled', ['reason' => 'login_throttled'], $email, $ip);
            throw $e;
        }
        $user = $this->credentials->verify($email, $password, $tenantId);
        if ($user === null) {
            $this->throttle->recordFailure($ip, $email);
            $this->security?->recordEvent($tenantId, null, 'login', 'failed', ['reason' => 'invalid_credentials'], $email, $ip);
            throw HttpException::unauthorized('Invalid email or password.', 'invalid_credentials');
        }
        if ($tenantId !== null && !$this->userCanAccessTenant($user, $tenantId)) {
            $this->security?->recordEvent($tenantId, $user->id, 'login', 'failed', ['reason' => 'tenant_access_denied'], $email, $ip);
            throw HttpException::unauthorized('Invalid email or password.', 'invalid_credentials');
        }
        $effectiveTenantId = $tenantId ?? $this->activeTenantIdFor($user, null);
        if ($this->security !== null && $this->security->isMfaEnabled($user->id)) {
            $challenge = $this->security->createMfaChallenge($user, $effectiveTenantId);
            if ($challenge !== '') {
                $this->throttle->recordSuccess($ip, $email);
                $this->security->recordEvent($effectiveTenantId, $user->id, 'login', 'challenge', ['provider' => 'mfa'], $email, $ip);
                throw new HttpException(401, 'mfa_required', 'Enter your authenticator code to continue.', ['challengeId' => $challenge]);
            }
        }
        $this->throttle->recordSuccess($ip, $email);
        if (!$this->readOnly) {
            $now = Dates::now();
            $user->lastLoginAt = $now;
            $user->updatedAt = $now;
            $this->users->save($user);
        }
        $ctx = $this->establishSession($user, $effectiveTenantId, null, null, $ip);
        if ($this->security !== null) {
            $this->security->recordEvent($effectiveTenantId, $user->id, 'login', 'success', ['provider' => 'password'], $user->email, $ip);
            if ($this->security->requiresMfaForUser($user) && !$this->security->isMfaEnabled($user->id)) {
                $this->session->set('mfa_enrollment_required', true);
                $this->security->recordEvent($effectiveTenantId, $user->id, 'mfa_enrollment_required', 'warning', [], $user->email, $ip);
            }
        }
        return $ctx;
    }

    public function completeMfaLogin(string $challengeId, string $code, string $ip): AuthContextDTO
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'MFA service is not configured.');
        }
        $verified = $this->security->verifyMfaChallenge($challengeId, $code);
        if ($verified === null) {
            $this->security->recordEvent(null, null, 'mfa_verify', 'failed', ['reason' => 'invalid_challenge_or_code'], null, $ip);
            throw HttpException::unauthorized('Invalid or expired authenticator code.', 'mfa_invalid_code');
        }
        $user = $verified['user'];
        $tenantId = $verified['tenantId'];
        $this->throttle->recordSuccess($ip, $user->email);
        if (!$this->readOnly) {
            $now = Dates::now();
            $user->lastLoginAt = $now;
            $user->updatedAt = $now;
            $this->users->save($user);
        }
        $ctx = $this->establishSession($user, $tenantId, 'mfa', null, $ip);
        $this->security->recordEvent($tenantId, $user->id, 'mfa_verify', 'success', [], $user->email, $ip);
        $this->security->recordEvent($tenantId, $user->id, 'login', 'success', ['provider' => 'mfa'], $user->email, $ip);
        return $ctx;
    }

    public function mfaEnrollmentRequired(): bool
    {
        return $this->session->get('mfa_enrollment_required') === true;
    }

    /** Rotate the session and CSRF token, then sign the user in. */
    public function establishSession(
        UserDTO $user,
        string $tenantId,
        ?string $providerName = null,
        ?string $providerFingerprint = null,
        string $ip = '',
    ): AuthContextDTO {
        if ($user->apiOnly || $user->accountType === 'service') {
            throw HttpException::forbidden('Service / API-key-only accounts can only authenticate with API tokens.');
        }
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
        if ($this->security !== null) {
            $requestIp = $ip !== '' ? $ip : ($this->request?->ip ?? '');
            $userAgent = (string) ($this->request?->header('user-agent') ?? '');
            $this->security->recordSession($user, $tenantId, $providerName ?? 'password', $requestIp, $userAgent);
            if ($this->security->requiresMfaForUser($user) && !$this->security->isMfaEnabled($user->id)) {
                $this->session->set('mfa_enrollment_required', true);
            } else {
                $this->session->forget('mfa_enrollment_required');
            }
        }
        return $this->contextForUser($user, $tenantId);
    }

    public function logout(): void
    {
        if ($this->security !== null) {
            $this->security->revokeCurrentSession();
        }
        $this->session->destroy();
    }

    public function currentContext(): ?AuthContextDTO
    {
        // API tokens take precedence over session cookies; a bad bearer token
        // must never silently fall back to a browser session.
        if ($this->request !== null && $this->isBearerRequest($this->request)) {
            return $this->contextFromBearerToken($this->request);
        }

        // Before setup there are no users to authenticate. Never let an outer
        // Apache Basic Auth credential set turn the setup wizard into a 401 loop.
        if (!$this->users->isInitialized()) {
            return null;
        }

        $sessionUser = null;
        $userId = $this->session->get('user_id');
        if (is_string($userId) && $userId !== '') {
            $user = $this->users->findById($userId);
            if ($user === null || !$user->active || $user->apiOnly || $user->accountType === 'service') {
                $this->clearAuth();
            } else {
                $sessionUser = $user;
            }
        }

        // An established Tiny Tickets session is authoritative. Apache Basic
        // Auth (or a browser-cached Authorization header) may carry different
        // credentials than the Tiny Tickets account, especially when Apache is
        // only fencing the app. Do not let that invalidate a valid session or
        // make the login form unusable; Basic credentials are only used to
        // establish a new session when no session is present.
        if ($sessionUser === null && $this->request !== null) {
            $detected = $this->authManager->detect($this->request);
            if ($detected !== null) {
                $provider = $detected['provider'];
                $verified = $provider->authenticate($this->request);
                if ($verified === null) {
                    $this->clearAuth();
                    return null;
                }
                if ($this->security !== null && $this->security->isMfaEnabled($verified->id)) {
                    $this->security->recordEvent($verified->tenantId, $verified->id, 'login', 'failed', ['reason' => 'mfa_required_for_basic', 'provider' => $provider->name()], $verified->email, $this->request->ip);
                    throw HttpException::unauthorized('Multi-factor authentication is enabled for this account. Sign in interactively instead of using Basic authentication.', 'mfa_required');
                }
                return $this->establishProviderSession($verified, $provider->name(), $detected['fingerprint']);
            }
        }

        if ($sessionUser === null) {
            return null;
        }
        if ($this->security !== null) {
            $sid = $this->session->get('auth_sid');
            if (!is_string($sid) || !$this->security->validateSession($sid, $sessionUser->id)) {
                $this->clearAuth();
                return null;
            }
        }
        $user = $sessionUser;

        $resolvedTenant = $this->resolvedTenant();
        if ($resolvedTenant !== null && !$this->userCanAccessTenant($user, $resolvedTenant->id)) {
            $this->clearAuth();
            return null;
        }
        $storedTenantId = $this->session->get('active_tenant_id');
        $storedTenantId = is_string($storedTenantId) && $storedTenantId !== '' ? $storedTenantId : null;
        $activeTenantId = $this->activeTenantIdFor($user, $resolvedTenant?->id ?? $storedTenantId);
        if ($storedTenantId !== $activeTenantId) {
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
        if ($this->mfaEnrollmentRequired() && $this->request !== null) {
            $path = $this->request->path;
            $allowed = $path === '/api/auth/context'
                || $path === '/api/auth/access'
                || $path === '/api/auth/logout'
                || str_starts_with($path, '/api/auth/mfa/')
                || $path === '/api/auth/sessions'
                || str_starts_with($path, '/api/auth/sessions/');
            if (!$allowed) {
                throw new HttpException(403, 'mfa_enrollment_required', 'Multi-factor authentication enrollment is required before continuing.');
            }
        }
        return $ctx;
    }

    public function switchTenant(AuthContextDTO $ctx, string $tenantId): AuthContextDTO
    {
        if ($ctx->isTokenAuth()) {
            throw HttpException::forbidden('API tokens are bound to their user tenant and cannot switch tenants.');
        }
        if (!$ctx->isPlatformAdmin()) {
            throw HttpException::forbidden('Only platform administrators can switch tenants.');
        }
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        if (!$this->userCanAccessTenant($ctx->user, $tenantId)) {
            throw HttpException::forbidden('This platform principal has no tenant administrator grant for that tenant.');
        }
        $this->session->set('active_tenant_id', $tenantId);
        return $this->contextForUser($ctx->user, $tenantId);
    }

    /** Build a deny-by-default actorless provider context from verified app-token claims. */
    public function contextForActorless(array $claims, string $tenantId): ?AuthContextDTO
    {
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            return null;
        }
        $scopes = array_values(array_map('strval', is_array($claims['scopes'] ?? null) ? $claims['scopes'] : []));
        $callingApp = (string) ($claims['iss'] ?? '');
        return new AuthContextDTO(
            user: null,
            tenant: $tenant,
            permissions: [],
            tokenAbilities: $scopes,
            tokenId: null,
            rolePermissionsByRole: [],
            callingApp: $callingApp !== '' ? $callingApp : null,
            appScopes: $scopes,
            appProvider: (string) ($claims['aud'] ?? ''),
            appTokenId: (string) ($claims['jti'] ?? ''),
            appTokenExpiresAt: isset($claims['exp']) ? (int) $claims['exp'] : null,
            actorType: 'app',
            credentialId: isset($claims['credId']) && is_string($claims['credId']) ? $claims['credId'] : null,
            credentialVersion: isset($claims['credVersion']) && is_int($claims['credVersion']) ? $claims['credVersion'] : null,
            actorLabel: isset($claims['actorName']) && is_string($claims['actorName']) && $claims['actorName'] !== '' ? $claims['actorName'] : ($callingApp !== '' ? $callingApp : 'app'),
            actorless: true,
            peerId: isset($claims['peerId']) && is_string($claims['peerId']) ? $claims['peerId'] : null,
            peerInstallId: isset($claims['peerInstallId']) && is_string($claims['peerInstallId']) ? $claims['peerInstallId'] : null,
        );
    }

    public function contextForUser(
        UserDTO $user,
        ?string $activeTenantId = null,
        ?array $tokenAbilities = null,
        ?string $tokenId = null,
        ?string $callingApp = null,
        ?array $appScopes = null,
        ?string $appProvider = null,
        ?string $appTokenId = null,
        ?int $appTokenExpiresAt = null,
        string $actorType = 'user',
        ?string $credentialId = null,
        ?int $credentialVersion = null,
        ?string $actorLabel = null,
        bool $actorless = false,
        ?string $peerId = null,
        ?string $peerInstallId = null,
    ): AuthContextDTO {
        if ($user->hasRole(Roles::MASTER) || $user->hasRole(Roles::PLATFORM_ADMIN)) {
            $tenantId = $activeTenantId !== null && $this->tenants->find($activeTenantId) !== null
                ? $activeTenantId
                : $this->activeTenantIdFor($user, $activeTenantId);
        } else {
            $tenantId = (string) $user->tenantId;
        }
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new \RuntimeException('The user is not attached to an existing tenant.');
        }
        $rolePermissionsByRole = [];
        foreach ($this->config->roleIds() as $roleId) {
            $rolePermissionsByRole[$roleId] = $this->permissionsForRole($roleId);
        }
        if ($this->rolePacks !== null) {
            foreach (array_keys($this->rolePacks->roleDefinitions()) as $roleId) {
                $rolePermissionsByRole[$roleId] = $this->permissionsForRole($roleId);
            }
        }
        foreach ($user->roles as $role) {
            $rolePermissionsByRole[$role] = $this->permissionsForRole($role);
        }
        $rolePermissions = $this->permissionsForRoles($user->roles);
        if ($tokenAbilities !== null) {
            $permissions = [];
            foreach ($tokenAbilities as $ability) {
                if (in_array('*', $rolePermissions, true) || in_array($ability, $rolePermissions, true)) {
                    $permissions[] = $ability;
                }
            }
            $permissions = array_values(array_unique($permissions));
        } else {
            $permissions = $rolePermissions;
        }
        return new AuthContextDTO(
            user: $user,
            tenant: $tenant,
            permissions: $permissions,
            tokenAbilities: $tokenAbilities,
            tokenId: $tokenId,
            rolePermissionsByRole: $rolePermissionsByRole,
            callingApp: $callingApp,
            appScopes: $appScopes !== null ? array_values(array_map('strval', $appScopes)) : null,
            appProvider: $appProvider,
            appTokenId: $appTokenId,
            appTokenExpiresAt: $appTokenExpiresAt,
            actorType: $actorType,
            credentialId: $credentialId,
            credentialVersion: $credentialVersion,
            actorLabel: $actorLabel,
            actorless: $actorless,
            peerId: $peerId,
            peerInstallId: $peerInstallId,
        );
    }

    /**
     * Resolve the active tenant for an authenticated user. Tenant-bound users
     * always use their own tenant; global master administrators can switch
     * between tenants and default to the first tenant when none is stored.
     */
    private function activeTenantIdFor(UserDTO $user, ?string $requestedTenantId): string
    {
        if (!$user->hasRole(Roles::MASTER) && !$user->hasRole(Roles::PLATFORM_ADMIN)) {
            return (string) $user->tenantId;
        }
        if ($requestedTenantId !== null && $this->tenants->find($requestedTenantId) !== null
            && $this->userCanAccessTenant($user, $requestedTenantId)) {
            return $requestedTenantId;
        }
        $all = $this->tenants->all();
        if ($all === []) {
            throw new \RuntimeException('No tenant exists yet.');
        }
        if ($user->hasRole(Roles::MASTER)) {
            return $all[0]->id;
        }
        foreach ($all as $tenant) {
            if ($this->userCanAccessTenant($user, $tenant->id)) {
                return $tenant->id;
            }
        }
        return $all[0]->id;
    }

    private function userCanAccessTenant(UserDTO $user, string $tenantId): bool
    {
        if ($user->hasRole(Roles::MASTER)) {
            return true;
        }
        if ($user->hasRole(Roles::PLATFORM_ADMIN)) {
            foreach ($user->assignments as $assignment) {
                if ($assignment->role !== Roles::TENANT_ADMIN) {
                    continue;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS) {
                    return true;
                }
                if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT
                    && ($assignment->scopeId === null || $assignment->scopeId === '' || $assignment->scopeId === $tenantId)) {
                    return true;
                }
            }
            return false;
        }
        return (string) $user->tenantId === $tenantId;
    }

    private function contextFromBearerToken(Request $request): ?AuthContextDTO
    {
        $header = $request->header('authorization');
        if (!is_string($header) || preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches) !== 1) {
            return null;
        }
        $plain = $matches[1];
        if (strlen($plain) < 20) {
            return null;
        }
        if (str_starts_with($plain, AppTokenService::PREFIX)) {
            if ($this->appTokens === null) {
                return null;
            }
            $claims = $this->appTokens->verify($plain);
            if ($claims === null) {
                return null;
            }
            $tenantId = (string) $claims['tenantId'];
            if ($this->tenants->find($tenantId) === null) {
                return null;
            }
            $resolvedTenant = $this->resolvedTenant();
            if ($resolvedTenant !== null && $resolvedTenant->id !== $tenantId) {
                return null;
            }
            $isActorless = ($claims['actorless'] ?? false) === true || ($claims['actorType'] ?? '') === 'app';
            if ($isActorless) {
                return $this->contextForActorless($claims, $tenantId);
            }
            $user = $this->users->findById((string) $claims['sub']);
            if ($user === null || !$user->active) {
                return null;
            }
            if (!$this->userCanAccessTenant($user, $tenantId)) {
                return null;
            }
            $abilities = null;
            if (isset($claims['userTokenAbilities']) && is_array($claims['userTokenAbilities'])) {
                $abilities = array_values(array_map('strval', $claims['userTokenAbilities']));
            }
            $userTokenId = isset($claims['userTokenId']) && is_string($claims['userTokenId']) ? $claims['userTokenId'] : null;
            return $this->contextForUser(
                $user,
                $tenantId,
                $abilities,
                $userTokenId,
                (string) $claims['iss'],
                array_values(array_map('strval', $claims['scopes'])),
                (string) $claims['aud'],
                (string) $claims['jti'],
                (int) $claims['exp'],
                (string) ($claims['actorType'] ?? (isset($claims['credId']) ? 'service_principal' : 'user')),
                isset($claims['credId']) && is_string($claims['credId']) ? $claims['credId'] : null,
                isset($claims['credVersion']) && is_int($claims['credVersion']) ? $claims['credVersion'] : null,
                null,
                false,
                isset($claims['peerId']) && is_string($claims['peerId']) ? $claims['peerId'] : null,
                isset($claims['peerInstallId']) && is_string($claims['peerInstallId']) ? $claims['peerInstallId'] : null
            );
        }
        $hash = hash('sha256', $plain);
        foreach ($this->users->all() as $user) {
            $token = $user->findApiTokenByHash($hash);
            if ($token === null) {
                continue;
            }
            if (!$user->active) {
                return null;
            }
            $resolvedTenant = $this->resolvedTenant();
            if ($resolvedTenant !== null) {
                if (!$this->userCanAccessTenant($user, $resolvedTenant->id)) {
                    continue;
                }
                $tokenTenantId = $resolvedTenant->id;
            } elseif ($user->tenantId !== null) {
                $tokenTenantId = $user->tenantId;
            } else {
                $tokenTenantId = $this->activeTenantIdFor($user, null);
            }
            if (!$this->readOnly && ($token->lastUsedAt === null || strtotime($token->lastUsedAt) < time() - 60)) {
                $token->lastUsedAt = Dates::now();
                $this->users->save($user);
            }
            return $this->contextForUser($user, $tokenTenantId, $token->abilities, $token->id);
        }
        return null;
    }

    private function establishProviderSession(UserDTO $user, string $providerName, string $fingerprint): AuthContextDTO
    {
        if (!$this->readOnly) {
            $now = Dates::now();
            $user->lastLoginAt = $now;
            $user->updatedAt = $now;
            $this->users->save($user);
        }
        $ctx = $this->establishSession($user, $this->activeTenantIdFor($user, null), $providerName, $fingerprint);
        $this->security?->recordEvent($ctx->tenant->id, $user->id, 'login', 'success', ['provider' => $providerName], $user->email, $this->request?->ip);
        return $ctx;
    }

    private function resolvedTenant(): ?\TinyTickets\Dto\TenantDTO
    {
        if ($this->tenantResolver === null || $this->request === null) {
            return null;
        }
        return $this->tenantResolver->resolve($this->request);
    }

    private function clearAuth(): void
    {
        $this->session->forget('user_id');
        $this->session->forget('active_tenant_id');
        $this->session->forget('auth_provider');
        $this->session->forget('auth_fingerprint');
        $this->session->forget('auth_sid');
        $this->session->forget('mfa_enrollment_required');
    }
}
