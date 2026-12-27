<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Session;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\Roles;

/**
 * Tenant authentication hardening: OIDC/SSO config, session registry and
 * revocation, MFA (TOTP + recovery codes), password reset/invite tokens and
 * the auth event audit trail. Secrets and token hashes never leave this
 * service; password reset/invite emails are only queued in the mail outbox.
 */
final class AuthSecurityService
{
    public const CONFIG_FILE = 'auth_config.json';
    public const TOKENS_FILE = 'auth_tokens.json';
    private const SESSIONS_FILE = 'auth_sessions.json';
    private const EVENTS_FILE = 'auth_events.json';
    private const MFA_FILE = 'auth_mfa.json';
    private const CHALLENGES_FILE = 'auth_mfa_challenges.json';
    private const OIDC_STATES_FILE = 'auth_oidc_states.json';
    private const MAX_EVENTS = 5000;
    private const TOKEN_TTL_MINUTES = 60;
    private const RECOVERY_CODE_COUNT = 8;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly TenantRepositoryInterface $tenants,
        private readonly UserRepositoryInterface $users,
        private readonly NotificationService $notifications,
        private readonly AuthorizationService $authorization,
        private readonly Session $session,
        private readonly string $baseUrl,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return [
            'version' => 1,
            'oidc' => [
                'enabled' => false,
                'displayName' => 'Single sign-on',
                'issuer' => '',
                'clientId' => '',
                'clientSecretEncrypted' => '',
                'scopes' => 'openid email profile',
                'redirectUri' => '',
                'authorizationEndpoint' => '',
                'tokenEndpoint' => '',
                'jwksUri' => '',
                'allowedDomains' => [],
                'autoProvision' => true,
                'defaultRole' => Roles::SERVICE_REQUESTER,
                'groupClaim' => 'groups',
                'roleMappings' => [],
            ],
            'session' => [
                'idleTimeoutMinutes' => 0,
                'absoluteTimeoutMinutes' => 720,
            ],
            'mfa' => [
                'required' => false,
                'requireForPrivileged' => false,
            ],
            'identityFederation' => [
                'enabled' => false,
                'providers' => [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function rawConfig(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::CONFIG_FILE, $this->defaults());
        return $this->normalizeStoredConfig($doc);
    }

    /** @return array<string, mixed> */
    public function oidcConfig(string $tenantId): array
    {
        $config = $this->rawConfig($tenantId);
        $oidc = $config['oidc'];
        $oidc['clientSecret'] = $oidc['clientSecretEncrypted'] !== ''
            ? Crypto::decrypt((string) $oidc['clientSecretEncrypted'], $this->users->appSecret())
            : '';
        return $oidc;
    }

    /** @return array{enabled:bool,providers:array<int,array<string,mixed>>} */
    public function identityFederationConfig(string $tenantId): array
    {
        $config = $this->rawConfig($tenantId)['identityFederation'];
        $providers = [];
        foreach (($config['providers'] ?? []) as $provider) {
            if (!is_array($provider)) {
                continue;
            }
            $encrypted = (string) ($provider['clientSecretEncrypted'] ?? '');
            $provider['clientSecret'] = $encrypted !== '' ? Crypto::decrypt($encrypted, $this->users->appSecret()) : '';
            unset($provider['clientSecretEncrypted']);
            $providers[] = $provider;
        }
        return ['enabled' => (bool) ($config['enabled'] ?? false), 'providers' => $providers];
    }

    /** @return array<string, mixed> */
    public function publicOidc(string $tenantId): array
    {
        $oidc = $this->rawConfig($tenantId)['oidc'];
        return [
            'enabled' => (bool) $oidc['enabled'] && trim((string) $oidc['issuer']) !== '' && trim((string) $oidc['clientId']) !== '' && trim((string) $oidc['clientSecretEncrypted']) !== '',
            'displayName' => (string) ($oidc['displayName'] !== '' ? $oidc['displayName'] : 'Single sign-on'),
        ];
    }

    /** @return array<string, mixed> */
    public function sanitizedConfig(string $tenantId): array
    {
        $config = $this->rawConfig($tenantId);
        $config['oidc']['hasClientSecret'] = $config['oidc']['clientSecretEncrypted'] !== '';
        unset($config['oidc']['clientSecretEncrypted']);
        $providers = [];
        foreach (($config['identityFederation']['providers'] ?? []) as $provider) {
            if (!is_array($provider)) {
                continue;
            }
            $provider['hasClientSecret'] = (string) ($provider['clientSecretEncrypted'] ?? '') !== '';
            unset($provider['clientSecretEncrypted']);
            $providers[] = $provider;
        }
        $config['identityFederation']['providers'] = $providers;
        return $config;
    }

    /** @return array<string, mixed> */
    public function getConfig(AuthContextDTO $ctx, string $tenantId): array
    {
        $this->requireDirectoryRead($ctx, $tenantId);
        return $this->sanitizedConfig($tenantId);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function saveConfig(AuthContextDTO $ctx, string $tenantId, array $input): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $this->requireDirectoryConfigure($ctx, $tenantId);
        $existing = $this->rawConfig($tenantId);
        $errors = [];
        $oidcIn = is_array($input['oidc'] ?? null) ? $input['oidc'] : [];
        $sessionIn = is_array($input['session'] ?? null) ? $input['session'] : [];
        $mfaIn = is_array($input['mfa'] ?? null) ? $input['mfa'] : [];
        $oidc = $existing['oidc'];
        $oidc['enabled'] = array_key_exists('enabled', $oidcIn) ? Input::bool($oidcIn['enabled'], false) : (bool) $oidc['enabled'];
        $displayName = trim(Input::str($oidcIn, 'displayName', (string) $oidc['displayName']) ?? '');
        if ($displayName === '' || mb_strlen($displayName) > 80) {
            $errors['displayName'] = 'Enter a single sign-on label between 1 and 80 characters.';
        }
        $oidc['displayName'] = $displayName !== '' ? $displayName : 'Single sign-on';
        $issuer = trim(Input::str($oidcIn, 'issuer', (string) $oidc['issuer']) ?? '');
        if ($issuer !== '' && !$this->validHttpUrl($issuer)) {
            $errors['issuer'] = 'Enter a valid HTTPS issuer URL (HTTP is allowed only for local mock endpoints).';
        }
        $oidc['issuer'] = $issuer;
        $clientId = trim(Input::str($oidcIn, 'clientId', (string) $oidc['clientId']) ?? '');
        if (mb_strlen($clientId) > 300) {
            $errors['clientId'] = 'Client ID must be 300 characters or fewer.';
        }
        $oidc['clientId'] = $clientId;
        if (array_key_exists('clientSecret', $oidcIn) && is_string($oidcIn['clientSecret']) && $oidcIn['clientSecret'] !== '') {
            $oidc['clientSecretEncrypted'] = Crypto::encrypt((string) $oidcIn['clientSecret'], $this->users->appSecret());
        }
        if (!empty($oidcIn['clearClientSecret'])) {
            $oidc['clientSecretEncrypted'] = '';
        }
        $scopes = trim(Input::str($oidcIn, 'scopes', (string) $oidc['scopes']) ?? 'openid email profile');
        if ($scopes === '' || strlen($scopes) > 300 || preg_match('~^[a-zA-Z0-9_:./ -]+$~', $scopes) !== 1) {
            $errors['scopes'] = 'Scopes must be a space-separated list.';
            $scopes = 'openid email profile';
        }
        $oidc['scopes'] = $scopes;
        foreach (['redirectUri' => 'redirectUri', 'authorizationEndpoint' => 'authorizationEndpoint', 'tokenEndpoint' => 'tokenEndpoint', 'jwksUri' => 'jwksUri'] as $key => $field) {
            $value = trim(Input::str($oidcIn, $field, (string) ($oidc[$key] ?? '')) ?? '');
            if ($value !== '' && !$this->validHttpUrl($value)) {
                $errors[$field] = 'Enter a valid URL.';
            }
            $oidc[$key] = $value;
        }
        $domainsRaw = $oidcIn['allowedDomains'] ?? $oidc['allowedDomains'];
        if (is_string($domainsRaw)) {
            $domainsRaw = preg_split('/[\s,;]+/', $domainsRaw) ?: [];
        }
        $domains = [];
        if (is_array($domainsRaw)) {
            foreach ($domainsRaw as $domain) {
                if (!is_string($domain)) {
                    continue;
                }
                $domain = strtolower(trim($domain, " \t\n\r\0\x0B@."));
                if ($domain === '') {
                    continue;
                }
                if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $domain) !== 1 || !str_contains($domain, '.')) {
                    $errors['allowedDomains'] = 'Enter comma-separated email domains such as example.com.';
                    continue;
                }
                if (!in_array($domain, $domains, true)) {
                    $domains[] = $domain;
                }
            }
        }
        $oidc['allowedDomains'] = $domains;
        $oidc['autoProvision'] = array_key_exists('autoProvision', $oidcIn) ? Input::bool($oidcIn['autoProvision'], true) : (bool) $oidc['autoProvision'];
        $defaultRole = Roles::canonical(trim(Input::str($oidcIn, 'defaultRole', (string) $oidc['defaultRole']) ?? Roles::SERVICE_REQUESTER));
        if (!in_array($defaultRole, $this->assignableRoles(), true)) {
            $errors['defaultRole'] = 'Select a valid non-administrative default role.';
            $defaultRole = Roles::SERVICE_REQUESTER;
        }
        $oidc['defaultRole'] = $defaultRole;
        $groupClaim = trim(Input::str($oidcIn, 'groupClaim', (string) $oidc['groupClaim']) ?? 'groups');
        if ($groupClaim === '' || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $groupClaim) !== 1) {
            $errors['groupClaim'] = 'Enter a valid claim name for group membership.';
            $groupClaim = 'groups';
        }
        $oidc['groupClaim'] = $groupClaim;
        $mappingsIn = $oidcIn['roleMappings'] ?? $oidc['roleMappings'];
        $mappings = [];
        if (is_array($mappingsIn)) {
            foreach ($mappingsIn as $group => $role) {
                if (!is_string($group) && !is_int($group)) {
                    continue;
                }
                $group = trim((string) $group);
                if (!is_string($role)) {
                    continue;
                }
                $role = Roles::canonical(trim($role));
                if ($group === '' || $role === '') {
                    continue;
                }
                if (!in_array($role, $this->assignableRoles(), true)) {
                    $errors['roleMappings'] = 'Role mappings may only grant non-administrative roles.';
                    continue;
                }
                $mappings[$group] = $role;
            }
        }
        $oidc['roleMappings'] = $mappings;
        if ($oidc['enabled']) {
            if ($oidc['issuer'] === '') {
                $errors['issuer'] = 'Enter the OIDC issuer URL before enabling single sign-on.';
            }
            if ($oidc['clientId'] === '') {
                $errors['clientId'] = 'Enter the OIDC client ID before enabling single sign-on.';
            }
            if (($oidc['clientSecretEncrypted'] ?? '') === '') {
                $errors['clientSecret'] = 'Enter the OIDC client secret before enabling single sign-on.';
            }
        }
        $session = $existing['session'];
        foreach (['idleTimeoutMinutes', 'absoluteTimeoutMinutes'] as $field) {
            $value = array_key_exists($field, $sessionIn) ? Input::int($sessionIn[$field], 0) : (int) $session[$field];
            if ($value === null || $value < 0 || $value > 10080) {
                $errors[$field] = 'Timeout must be between 0 (disabled) and 10080 minutes.';
                $value = (int) $session[$field];
            }
            $session[$field] = $value;
        }
        $mfa = $existing['mfa'];
        $mfa['required'] = array_key_exists('required', $mfaIn) ? Input::bool($mfaIn['required'], false) : (bool) $mfa['required'];
        $mfa['requireForPrivileged'] = array_key_exists('requireForPrivileged', $mfaIn) ? Input::bool($mfaIn['requireForPrivileged'], false) : (bool) $mfa['requireForPrivileged'];
        $identityFederation = $existing['identityFederation'];
        if (array_key_exists('identityFederation', $input)) {
            $idFedIn = is_array($input['identityFederation']) ? $input['identityFederation'] : [];
            $identityFederation = $this->normalizeIdentityFederationInput($idFedIn, $identityFederation, $errors);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $config = ['version' => 1, 'oidc' => $oidc, 'session' => $session, 'mfa' => $mfa, 'identityFederation' => $identityFederation];
        $this->store->mutateTenant($tenantId, self::CONFIG_FILE, static function (array &$doc) use ($config): void {
            $doc = $config;
        }, $this->defaults());
        $this->recordEvent($tenantId, $ctx->user->id, 'auth_config_updated', 'success', ['provider' => 'config'], $ctx->user->email);
        return $this->sanitizedConfig($tenantId);
    }

    /** @return array{idleTimeoutMinutes:int,absoluteTimeoutMinutes:int} */
    public function sessionPolicy(string $tenantId): array
    {
        $session = $this->rawConfig($tenantId)['session'];
        return [
            'idleTimeoutMinutes' => max(0, (int) ($session['idleTimeoutMinutes'] ?? 0)),
            'absoluteTimeoutMinutes' => max(0, (int) ($session['absoluteTimeoutMinutes'] ?? 720)),
        ];
    }

    public function requiresMfaForUser(UserDTO $user): bool
    {
        if ($user->tenantId === null) {
            return false;
        }
        $mfa = $this->rawConfig($user->tenantId)['mfa'];
        if (!empty($mfa['required'])) {
            return true;
        }
        if (!empty($mfa['requireForPrivileged'])) {
            foreach ([Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN] as $role) {
                if ($user->hasRole($role)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    public function recordSession(UserDTO $user, string $tenantId, ?string $provider, string $ip, string $userAgent): array
    {
        $sid = 'sid_' . bin2hex(random_bytes(32));
        $now = time();
        $nowIso = Dates::now();
        $record = [
            'id' => Ids::new('ses'),
            'tokenHash' => hash('sha256', $sid),
            'userId' => $user->id,
            'tenantId' => $tenantId,
            'provider' => $provider ?? 'password',
            'ip' => substr(trim($ip), 0, 80),
            'userAgent' => mb_substr(trim($userAgent), 0, 240),
            'createdAt' => $nowIso,
            'createdTs' => $now,
            'lastSeenAt' => $nowIso,
            'lastSeenTs' => $now,
            'revokedAt' => null,
        ];
        if (!$this->readOnly) {
            $this->store->mutate(self::SESSIONS_FILE, static function (array &$doc) use ($record): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $items[] = $record;
                if (count($items) > 5000) {
                    $items = array_slice($items, -5000);
                }
                $doc['items'] = array_values($items);
            }, ['version' => 1, 'items' => []]);
        }
        $this->session->set('auth_sid', $sid);
        return ['sid' => $sid, 'id' => $record['id']];
    }

    public function validateSession(string $sid, string $userId): bool
    {
        if ($sid === '') {
            return false;
        }
        $record = $this->findSessionBySid($sid);
        if ($this->readOnly && $record === null) {
            return true;
        }
        if ($record === null || ($record['userId'] ?? '') !== $userId || !empty($record['revokedAt'])) {
            return false;
        }
        $now = time();
        $tenantId = (string) ($record['tenantId'] ?? '');
        $policy = $tenantId !== '' ? $this->sessionPolicy($tenantId) : ['idleTimeoutMinutes' => 0, 'absoluteTimeoutMinutes' => 0];
        $idle = (int) $policy['idleTimeoutMinutes'];
        $absolute = (int) $policy['absoluteTimeoutMinutes'];
        if ($idle > 0 && $now - (int) ($record['lastSeenTs'] ?? $record['createdTs'] ?? 0) > $idle * 60) {
            $this->revokeSessionRecord((string) ($record['id'] ?? ''));
            return false;
        }
        if ($absolute > 0 && $now - (int) ($record['createdTs'] ?? 0) > $absolute * 60) {
            $this->revokeSessionRecord((string) ($record['id'] ?? ''));
            return false;
        }
        if (!$this->readOnly && $now - (int) ($record['lastSeenTs'] ?? 0) >= 30 && (string) ($record['id'] ?? '') !== '') {
            $id = (string) $record['id'];
            $iso = Dates::now();
            $this->store->mutate(self::SESSIONS_FILE, static function (array &$doc) use ($id, $now, $iso): void {
                foreach (($doc['items'] ?? []) as $index => $item) {
                    if (is_array($item) && ($item['id'] ?? '') === $id) {
                        $doc['items'][$index]['lastSeenAt'] = $iso;
                        $doc['items'][$index]['lastSeenTs'] = $now;
                        break;
                    }
                }
            }, ['version' => 1, 'items' => []]);
        }
        return true;
    }

    public function revokeCurrentSession(): void
    {
        $sid = $this->session->get('auth_sid');
        if (!is_string($sid) || $sid === '') {
            return;
        }
        $record = $this->findSessionBySid($sid);
        if ($record !== null) {
            $this->revokeSessionRecord((string) $record['id']);
            $this->recordEvent((string) ($record['tenantId'] ?? ''), (string) ($record['userId'] ?? ''), 'logout', 'success', ['sessionId' => (string) $record['id']]);
        }
        $this->session->forget('auth_sid');
    }

    public function revokeAllForUser(string $userId, ?string $exceptSid = null): int
    {
        if ($this->readOnly) {
            return 0;
        }
        $exceptHash = $exceptSid !== null && $exceptSid !== '' ? hash('sha256', $exceptSid) : '';
        $now = Dates::now();
        return (int) $this->store->mutate(self::SESSIONS_FILE, static function (array &$doc) use ($userId, $exceptHash, $now): int {
            $count = 0;
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (!is_array($item) || ($item['userId'] ?? '') !== $userId || !empty($item['revokedAt'])) {
                    continue;
                }
                if ($exceptHash !== '' && hash_equals($exceptHash, (string) ($item['tokenHash'] ?? ''))) {
                    continue;
                }
                $doc['items'][$index]['revokedAt'] = $now;
                $count++;
            }
            return $count;
        }, ['version' => 1, 'items' => []]);
    }

    /** @return array<int, array<string, mixed>> */
    public function listSessions(AuthContextDTO $ctx): array
    {
        $sid = $this->session->get('auth_sid');
        $currentHash = is_string($sid) && $sid !== '' ? hash('sha256', $sid) : '';
        $rows = [];
        foreach ($this->store->read(self::SESSIONS_FILE, ['version' => 1, 'items' => []])['items'] ?? [] as $item) {
            if (!is_array($item) || ($item['userId'] ?? '') !== $ctx->user->id || !empty($item['revokedAt'])) {
                continue;
            }
            $rows[] = [
                'id' => (string) ($item['id'] ?? ''),
                'provider' => (string) ($item['provider'] ?? 'password'),
                'ip' => (string) ($item['ip'] ?? ''),
                'userAgent' => (string) ($item['userAgent'] ?? ''),
                'createdAt' => (string) ($item['createdAt'] ?? ''),
                'lastSeenAt' => (string) ($item['lastSeenAt'] ?? ''),
                'current' => $currentHash !== '' && hash_equals($currentHash, (string) ($item['tokenHash'] ?? '')),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['lastSeenAt'], (string) $a['lastSeenAt']));
        return $rows;
    }

    /** @return array<string, mixed> */
    public function revokeSession(AuthContextDTO $ctx, string $id): array
    {
        $record = null;
        foreach ($this->store->read(self::SESSIONS_FILE, ['version' => 1, 'items' => []])['items'] ?? [] as $item) {
            if (is_array($item) && ($item['id'] ?? '') === $id && ($item['userId'] ?? '') === $ctx->user->id) {
                $record = $item;
                break;
            }
        }
        if ($record === null) {
            throw HttpException::notFound('Session not found.', 'session_not_found');
        }
        $this->revokeSessionRecord($id);
        $sid = $this->session->get('auth_sid');
        $current = is_string($sid) && $sid !== '' && hash_equals(hash('sha256', $sid), (string) ($record['tokenHash'] ?? ''));
        $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'session_revoked', 'success', ['sessionId' => $id], $ctx->user->email);
        return ['revoked' => true, 'id' => $id, 'current' => $current];
    }

    public function revokeOtherSessions(AuthContextDTO $ctx): int
    {
        $sid = $this->session->get('auth_sid');
        $count = $this->revokeAllForUser($ctx->user->id, is_string($sid) ? $sid : null);
        if ($count > 0) {
            $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'sessions_revoked', 'success', ['count' => $count], $ctx->user->email);
        }
        return $count;
    }

    /** @param array<string, mixed> $details */
    public function recordEvent(?string $tenantId, ?string $userId, string $event, string $outcome = 'success', array $details = [], ?string $email = null, ?string $ip = null): void
    {
        if ($this->readOnly) {
            return;
        }
        $safeDetails = $this->scrubDetails($details);
        $entry = [
            'id' => Ids::new('authev'),
            'at' => Dates::now(),
            'tenantId' => $tenantId,
            'userId' => $userId,
            'email' => $email !== null ? Input::normalizeEmail($email) : null,
            'event' => $event,
            'outcome' => $outcome,
            'ip' => $ip !== null ? substr(trim($ip), 0, 80) : null,
            'details' => $safeDetails,
        ];
        try {
            $this->store->mutate(self::EVENTS_FILE, static function (array &$doc) use ($entry): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $items[] = $entry;
                if (count($items) > self::MAX_EVENTS) {
                    $items = array_slice($items, -self::MAX_EVENTS);
                }
                $doc['items'] = array_values($items);
            }, ['version' => 1, 'items' => []]);
        } catch (\Throwable) {
            // Auth audit must never break sign-in on a read-only/failing store.
        }
    }

    /** @param array<string, mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listEvents(AuthContextDTO $ctx, array $filters = []): array
    {
        $allowed = $this->authorization->can($ctx, 'core_security_audit', 'read', CorePolicies::auditObject($ctx->tenant->id));
        if ($allowed && $ctx->can('core:delegated.audit') && !$ctx->isMasterAdmin()
            && !$ctx->tenantCan('core:admin.users') && !$ctx->tenantCan('core:admin.tenant')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'audit', 'core:delegated.audit');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view authentication audit events.');
        }
        $event = trim((string) ($filters['event'] ?? ''));
        $outcome = trim((string) ($filters['outcome'] ?? ''));
        $userId = trim((string) ($filters['userId'] ?? ''));
        $rows = [];
        foreach ($this->store->read(self::EVENTS_FILE, ['version' => 1, 'items' => []])['items'] ?? [] as $item) {
            if (!is_array($item) || (string) ($item['tenantId'] ?? '') !== $ctx->tenant->id) {
                continue;
            }
            if ($event !== '' && (string) ($item['event'] ?? '') !== $event) {
                continue;
            }
            if ($outcome !== '' && (string) ($item['outcome'] ?? '') !== $outcome) {
                continue;
            }
            if ($userId !== '' && (string) ($item['userId'] ?? '') !== $userId) {
                continue;
            }
            $rows[] = $item;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        $total = count($rows);
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        return ['items' => array_slice($rows, 0, $limit), 'total' => $total];
    }

    public function requestPasswordReset(?string $tenantId, string $email, string $ip): void
    {
        if ($this->readOnly) {
            return;
        }
        $email = Input::normalizeEmail($email);
        if (!Input::isEmail($email)) {
            return;
        }
        $candidates = $tenantId !== null && $tenantId !== ''
            ? array_values(array_filter([$this->users->findByTenantEmail($tenantId, $email)]))
            : array_values(array_filter(
                $this->users->findAllByEmail($email),
                static fn (UserDTO $u): bool => $u->tenantId !== null
            ));
        if (count($candidates) !== 1) {
            return; // Generic response prevents account enumeration.
        }
        $user = $candidates[0];
        $tenant = $user->tenantId !== null ? $this->tenants->find($user->tenantId) : null;
        if ($tenant === null || !$user->active || $user->apiOnly || $user->accountType === 'service' || $user->authSource !== 'local') {
            return;
        }
        try {
            $this->queueAuthEmail($tenant, $user, 'reset', $ip);
        } catch (\Throwable) {
            // Never expose mail/queue failures through the public forgot flow.
        }
    }

    /** @return array{userId:string,email:string,newPassword:string} */
    public function issueAuthToken(TenantDTO $tenant, UserDTO $user, string $kind, string $ip = ''): array
    {
        if ($user->tenantId !== $tenant->id || !$user->active || $user->apiOnly || $user->accountType === 'service' || $user->authSource !== 'local') {
            throw HttpException::validation(['user' => 'Choose an active local person account in this tenant.']);
        }
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $rawToken = 'tt_auth_' . bin2hex(random_bytes(32));
        $now = time();
        $expiresTs = $now + self::TOKEN_TTL_MINUTES * 60;
        $record = [
            'id' => Ids::new('authtok'),
            'kind' => $kind,
            'tenantId' => $tenant->id,
            'userId' => $user->id,
            'tokenHash' => hash('sha256', $rawToken),
            'createdAt' => Dates::now(),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expiresTs),
            'expiresTs' => $expiresTs,
            'usedAt' => null,
        ];
        $this->store->mutateTenant($tenant->id, self::TOKENS_FILE, static function (array &$doc) use ($record, $user, $kind): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['userId'] ?? '') === $user->id && ($item['kind'] ?? '') === $kind && empty($item['usedAt'])) {
                    $items[$index]['usedAt'] = Dates::now();
                }
            }
            $items[] = $record;
            if (count($items) > 300) {
                $items = array_slice($items, -300);
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
        $this->recordEvent($tenant->id, $user->id, $kind === 'invite' ? 'invite_issued' : 'password_reset_requested', 'success', ['targetUserId' => $user->id], $user->email, $ip);
        return ['rawToken' => $rawToken, 'record' => $record];
    }

    private function queueAuthEmail(TenantDTO $tenant, UserDTO $user, string $kind, string $ip): void
    {
        $issued = $this->issueAuthToken($tenant, $user, $kind, $ip);
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            $base = 'http://localhost';
        }
        $link = $base . '/#/reset-password?token=' . rawurlencode($issued['rawToken']) . '&tenant=' . rawurlencode($tenant->slug) . '&kind=' . rawurlencode($kind);
        $label = $kind === 'invite' ? 'Accept your Tiny Tickets invitation' : 'Reset your Tiny Tickets password';
        $headline = sprintf('%s - %s', $tenant->name, $label);
        $intro = $kind === 'invite'
            ? 'An administrator invited you to set your password. Use this single-use link to choose a password.'
            : 'A password reset was requested for your account. Use this single-use link to choose a new password.';
        $text = $headline . "\n\n" . $intro . "\n\n" . $link . "\n\nThis link expires in " . self::TOKEN_TTL_MINUTES . " minutes. If you did not request this, you can ignore this email.\n";
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p><strong>' . $esc($headline) . '</strong></p><p>' . $esc($intro) . '</p><p><a href="' . $esc($link) . '">' . $esc($label) . '</a></p><p><small>This link expires in ' . self::TOKEN_TTL_MINUTES . ' minutes.</small></p>';
        $message = $this->notifications->queueTransactionalEmail(
            $tenant,
            $user->email,
            $user->name,
            $kind === 'invite' ? 'auth_invite' : 'auth_password_reset',
            $headline,
            $text,
            $html,
            null,
            $tenant->name
        );
        if ($message === null) {
            // Invalidate the token when no outbox email can be queued.
            $this->markTokenUsed($tenant->id, (string) ($issued['record']['id'] ?? ''), $user->id);
            $this->recordEvent($tenant->id, $user->id, $kind === 'invite' ? 'invite_sent' : 'password_reset_requested', 'failed', ['reason' => 'email_unavailable'], $user->email, $ip);
            throw HttpException::conflict('No outbound mail account or recipient is available to send the email.', 'auth_email_unavailable');
        }
        $this->recordEvent($tenant->id, $user->id, $kind === 'invite' ? 'invite_sent' : 'password_reset_sent', 'success', ['messageId' => $message->id], $user->email, $ip);
    }

    /** @return array<string, mixed> */
    public function inviteUser(AuthContextDTO $ctx, string $userId, string $ip = ''): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $allowed = $this->authorization->can($ctx, 'core_user', 'manage', CorePolicies::userObject(['id' => $userId, 'tenantId' => $ctx->tenant->id]));
        if ($allowed && $ctx->can('core:delegated.users') && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.users')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'users', 'core:delegated.users');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to invite users.');
        }
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        if ($user->tenantId !== $ctx->tenant->id && !$ctx->isMasterAdmin()) {
            throw HttpException::notFound('User not found.', 'user_not_found');
        }
        $tenant = $this->tenants->find((string) $ctx->tenant->id);
        if ($tenant === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        if ($user->tenantId !== $tenant->id) {
            throw HttpException::validation(['user' => 'Invitations apply to local tenant accounts only.']);
        }
        try {
            $this->queueAuthEmail($tenant, $user, 'invite', $ip);
        } catch (HttpException $e) {
            throw $e;
        }
        return ['sent' => true, 'userId' => $user->id, 'email' => $user->email];
    }

    /** @return array{reset:bool,userId:string} */
    public function consumePasswordToken(string $token, string $password, ?string $passwordConfirm = null, ?string $tenantSlug = null): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $token = trim($token);
        if ($token === '' || strlen($token) > 200) {
            throw HttpException::validation(['token' => 'This reset link is invalid or has expired.']);
        }
        $problem = Input::passwordProblem($password);
        if ($problem !== null) {
            throw HttpException::validation(['password' => $problem]);
        }
        if ($passwordConfirm !== null && $passwordConfirm !== $password) {
            throw HttpException::validation(['passwordConfirm' => 'Passwords do not match.']);
        }
        $hash = hash('sha256', $token);
        $tenants = [];
        if ($tenantSlug !== null && trim($tenantSlug) !== '') {
            $tenant = $this->tenants->findBySlug(strtolower(trim($tenantSlug))) ?? $this->tenants->find(trim($tenantSlug));
            if ($tenant !== null) {
                $tenants[] = $tenant;
            }
        } else {
            $tenants = $this->tenants->all();
        }
        foreach ($tenants as $tenant) {
            $doc = $this->store->readTenant($tenant->id, self::TOKENS_FILE, ['version' => 1, 'items' => []]);
            $match = null;
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item) && hash_equals((string) ($item['tokenHash'] ?? ''), $hash)) {
                    $match = $item;
                    break;
                }
            }
            if ($match === null) {
                continue;
            }
            if (!empty($match['usedAt']) || (int) ($match['expiresTs'] ?? 0) < time()) {
                $this->recordEvent($tenant->id, (string) ($match['userId'] ?? ''), 'password_reset_failed', 'failed', ['reason' => 'expired_or_used'], null);
                throw HttpException::validation(['token' => 'This reset link is invalid or has expired.']);
            }
            $user = $this->users->findById((string) ($match['userId'] ?? ''));
            if ($user === null || !$user->active || $user->tenantId !== $tenant->id || $user->apiOnly || $user->accountType === 'service' || $user->authSource !== 'local') {
                throw HttpException::validation(['token' => 'This reset link is invalid or has expired.']);
            }
            $kind = (string) ($match['kind'] ?? 'reset');
            $user->passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $user->updatedAt = Dates::now();
            $this->users->save($user);
            $this->markTokenUsed($tenant->id, (string) $match['id'], $user->id);
            $this->revokeAllForUser($user->id);
            $this->recordEvent($tenant->id, $user->id, $kind === 'invite' ? 'invite_accepted' : 'password_reset_completed', 'success', ['targetUserId' => $user->id], $user->email);
            return ['reset' => true, 'userId' => $user->id];
        }
        throw HttpException::validation(['token' => 'This reset link is invalid or has expired.']);
    }

    private function markTokenUsed(string $tenantId, string $tokenId, string $userId): void
    {
        if ($tokenId === '') {
            return;
        }
        $this->store->mutateTenant($tenantId, self::TOKENS_FILE, static function (array &$doc) use ($tokenId): void {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && ($item['id'] ?? '') === $tokenId) {
                    $doc['items'][$index]['usedAt'] = Dates::now();
                }
            }
        }, ['version' => 1, 'items' => []]);
    }

    public function isMfaEnabled(string $userId): bool
    {
        $entry = $this->mfaEntry($userId);
        return $entry !== null && !empty($entry['enabled']);
    }

    /** @return array{enabled:bool,required:bool,recoveryCodesRemaining:int,enabledAt:?string} */
    public function mfaStatus(AuthContextDTO $ctx): array
    {
        $entry = $this->mfaEntry($ctx->user->id);
        return [
            'enabled' => $entry !== null && !empty($entry['enabled']),
            'required' => $this->requiresMfaForUser($ctx->user),
            'recoveryCodesRemaining' => is_array($entry['recoveryCodeHashes'] ?? null) ? count($entry['recoveryCodeHashes']) : 0,
            'enabledAt' => $entry['enabledAt'] ?? null,
        ];
    }

    /** @return array{secret:string,otpauthUrl:string} */
    public function beginMfa(AuthContextDTO $ctx): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $secret = self::base32Encode(random_bytes(20));
        $issuer = 'Tiny Tickets';
        $label = rawurlencode($issuer . ':' . $ctx->user->email);
        $otpauth = 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
        $entry = $this->mfaEntry($ctx->user->id) ?? ['enabled' => false, 'recoveryCodeHashes' => []];
        $entry['pendingSecretEncrypted'] = Crypto::encrypt($secret, $this->users->appSecret());
        $entry['pendingCreatedAt'] = Dates::now();
        $entry['updatedAt'] = Dates::now();
        $this->saveMfaEntry($ctx->user->id, $entry);
        $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'mfa_setup_started', 'success', [], $ctx->user->email);
        return ['secret' => $secret, 'otpauthUrl' => $otpauth];
    }

    /** @return array{enabled:bool,recoveryCodes:string[]} */
    public function confirmMfa(AuthContextDTO $ctx, string $code): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $entry = $this->mfaEntry($ctx->user->id);
        if ($entry === null || empty($entry['pendingSecretEncrypted'])) {
            throw HttpException::conflict('Start MFA setup before confirming a code.', 'mfa_setup_not_started');
        }
        $secret = Crypto::decrypt((string) $entry['pendingSecretEncrypted'], $this->users->appSecret());
        if ($secret === '' || !self::verifyTotp($secret, $code)) {
            $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'mfa_setup_failed', 'failed', ['reason' => 'invalid_code'], $ctx->user->email);
            throw HttpException::validation(['code' => 'Enter a valid 6-digit authenticator code.']);
        }
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(4)));
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4);
            $hashes[] = hash('sha256', $raw);
        }
        $entry['enabled'] = true;
        $entry['secretEncrypted'] = $entry['pendingSecretEncrypted'];
        $entry['pendingSecretEncrypted'] = '';
        $entry['recoveryCodeHashes'] = $hashes;
        $entry['enabledAt'] = Dates::now();
        $entry['updatedAt'] = Dates::now();
        $this->saveMfaEntry($ctx->user->id, $entry);
        $this->session->forget('mfa_enrollment_required');
        $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'mfa_enabled', 'success', [], $ctx->user->email);
        return ['enabled' => true, 'recoveryCodes' => $codes];
    }

    public function disableMfa(AuthContextDTO $ctx, string $code, ?string $password = null): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $verified = $this->verifyMfaCode($ctx->user->id, $code);
        if (!$verified && $password !== null && $password !== '' && $ctx->user->authSource === 'local' && $ctx->user->passwordHash !== '' && password_verify($password, $ctx->user->passwordHash)) {
            $verified = true;
        }
        if (!$verified) {
            throw HttpException::validation(['code' => 'Enter a valid authenticator or recovery code.']);
        }
        $entry = $this->mfaEntry($ctx->user->id) ?? ['enabled' => false, 'recoveryCodeHashes' => []];
        $entry['enabled'] = false;
        $entry['secretEncrypted'] = '';
        $entry['pendingSecretEncrypted'] = '';
        $entry['recoveryCodeHashes'] = [];
        $entry['updatedAt'] = Dates::now();
        $this->saveMfaEntry($ctx->user->id, $entry);
        $this->recordEvent($ctx->tenant->id, $ctx->user->id, 'mfa_disabled', 'success', [], $ctx->user->email);
        return ['enabled' => false];
    }

    public function createMfaChallenge(UserDTO $user, string $tenantId): string
    {
        if ($this->readOnly) {
            return '';
        }
        $token = 'mfc_' . bin2hex(random_bytes(24));
        $record = [
            'id' => Ids::new('mfc'),
            'tokenHash' => hash('sha256', $token),
            'userId' => $user->id,
            'tenantId' => $tenantId,
            'attempts' => 0,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 300),
            'expiresTs' => time() + 300,
            'createdAt' => Dates::now(),
        ];
        $this->store->mutate(self::CHALLENGES_FILE, static function (array &$doc) use ($record): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items = array_values(array_filter($items, static fn ($item): bool => is_array($item) && (int) ($item['expiresTs'] ?? 0) >= time()));
            $items[] = $record;
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
        return $token;
    }

    /** @return array{user:UserDTO,tenantId:string}|null */
    public function verifyMfaChallenge(string $token, string $code): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $hash = hash('sha256', $token);
        $match = null;
        foreach ($this->store->read(self::CHALLENGES_FILE, ['version' => 1, 'items' => []])['items'] ?? [] as $item) {
            if (is_array($item) && hash_equals((string) ($item['tokenHash'] ?? ''), $hash)) {
                $match = $item;
                break;
            }
        }
        if ($match === null || (int) ($match['expiresTs'] ?? 0) < time() || (int) ($match['attempts'] ?? 0) >= 5) {
            return null;
        }
        $user = $this->users->findById((string) ($match['userId'] ?? ''));
        $tenantId = (string) ($match['tenantId'] ?? '');
        if ($user === null || !$user->active || $this->tenants->find($tenantId) === null) {
            return null;
        }
        if (!$this->verifyMfaCode($user->id, $code)) {
            $id = (string) ($match['id'] ?? '');
            $this->store->mutate(self::CHALLENGES_FILE, static function (array &$doc) use ($id): void {
                foreach (($doc['items'] ?? []) as $index => $item) {
                    if (is_array($item) && ($item['id'] ?? '') === $id) {
                        $doc['items'][$index]['attempts'] = (int) ($item['attempts'] ?? 0) + 1;
                        break;
                    }
                }
            }, ['version' => 1, 'items' => []]);
            return null;
        }
        $this->store->mutate(self::CHALLENGES_FILE, static function (array &$doc) use ($hash): void {
            $doc['items'] = array_values(array_filter($doc['items'] ?? [], static fn ($item): bool => !is_array($item) || !hash_equals((string) ($item['tokenHash'] ?? ''), $hash)));
        }, ['version' => 1, 'items' => []]);
        return ['user' => $user, 'tenantId' => $tenantId];
    }

    public function verifyMfaCode(string $userId, string $code): bool
    {
        $entry = $this->mfaEntry($userId);
        if ($entry === null || empty($entry['enabled'])) {
            return false;
        }
        $code = trim($code);
        $normalized = strtoupper(str_replace([' ', '-'], '', $code));
        if ($normalized !== '' && is_array($entry['recoveryCodeHashes'] ?? null)) {
            $hash = hash('sha256', $normalized);
            $hashes = $entry['recoveryCodeHashes'];
            foreach ($hashes as $index => $candidate) {
                if (is_string($candidate) && hash_equals($candidate, $hash)) {
                    array_splice($hashes, $index, 1);
                    $entry['recoveryCodeHashes'] = array_values($hashes);
                    $entry['updatedAt'] = Dates::now();
                    $this->saveMfaEntry($userId, $entry);
                    return true;
                }
            }
        }
        $secret = Crypto::decrypt((string) ($entry['secretEncrypted'] ?? ''), $this->users->appSecret());
        if ($secret === '') {
            return false;
        }
        return self::verifyTotp($secret, $code);
    }

    /** @return array<int, array<string, mixed>> */
    public function exportForTransfer(string $tenantId): array
    {
        $config = $this->sanitizedConfig($tenantId);
        $config['oidc']['enabled'] = false;
        unset($config['oidc']['hasClientSecret'], $config['oidc']['clientSecretEncrypted']);
        $config['identityFederation'] = is_array($config['identityFederation'] ?? null) ? $config['identityFederation'] : ['enabled' => false, 'providers' => []];
        $config['identityFederation']['enabled'] = false;
        $providers = [];
        foreach (($config['identityFederation']['providers'] ?? []) as $provider) {
            if (!is_array($provider)) {
                continue;
            }
            unset($provider['clientSecretEncrypted'], $provider['hasClientSecret']);
            $provider['enabled'] = false;
            $providers[] = $provider;
        }
        $config['identityFederation']['providers'] = $providers;
        return $config;
    }

    /** @param array<string, mixed> $config @return array{imported:bool,warnings:array<int,string>} */
    public function importForTransfer(string $tenantId, array $config, bool $dryRun = false): array
    {
        $warnings = [];
        if ($dryRun) {
            return ['imported' => true, 'warnings' => $warnings];
        }
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            return ['imported' => false, 'warnings' => ['Target tenant not found.']];
        }
        $raw = $this->defaults();
        if (is_array($config['session'] ?? null)) {
            foreach (['idleTimeoutMinutes', 'absoluteTimeoutMinutes'] as $field) {
                $value = Input::int($config['session'][$field] ?? null, (int) $raw['session'][$field]);
                if ($value !== null && $value >= 0 && $value <= 10080) {
                    $raw['session'][$field] = $value;
                }
            }
        }
        if (is_array($config['mfa'] ?? null)) {
            $raw['mfa']['required'] = Input::bool($config['mfa']['required'] ?? false, false);
            $raw['mfa']['requireForPrivileged'] = Input::bool($config['mfa']['requireForPrivileged'] ?? false, false);
        }
        $oidc = is_array($config['oidc'] ?? null) ? $config['oidc'] : [];
        $raw['oidc']['displayName'] = mb_substr(trim((string) ($oidc['displayName'] ?? 'Single sign-on')) ?: 'Single sign-on', 0, 80);
        $raw['oidc']['issuer'] = trim((string) ($oidc['issuer'] ?? ''));
        $raw['oidc']['clientId'] = trim((string) ($oidc['clientId'] ?? ''));
        $raw['oidc']['scopes'] = trim((string) ($oidc['scopes'] ?? 'openid email profile')) ?: 'openid email profile';
        $raw['oidc']['redirectUri'] = trim((string) ($oidc['redirectUri'] ?? ''));
        $raw['oidc']['authorizationEndpoint'] = trim((string) ($oidc['authorizationEndpoint'] ?? ''));
        $raw['oidc']['tokenEndpoint'] = trim((string) ($oidc['tokenEndpoint'] ?? ''));
        $raw['oidc']['jwksUri'] = trim((string) ($oidc['jwksUri'] ?? ''));
        $raw['oidc']['allowedDomains'] = is_array($oidc['allowedDomains'] ?? null) ? array_values(array_filter(array_map('strval', $oidc['allowedDomains']))) : [];
        $raw['oidc']['autoProvision'] = Input::bool($oidc['autoProvision'] ?? true, true);
        $role = Roles::canonical(trim((string) ($oidc['defaultRole'] ?? Roles::SERVICE_REQUESTER)));
        $raw['oidc']['defaultRole'] = in_array($role, $this->assignableRoles(), true) ? $role : Roles::SERVICE_REQUESTER;
        $raw['oidc']['groupClaim'] = trim((string) ($oidc['groupClaim'] ?? 'groups')) ?: 'groups';
        $mappings = [];
        if (is_array($oidc['roleMappings'] ?? null)) {
            foreach ($oidc['roleMappings'] as $group => $role) {
                if (!is_string($group) || !is_string($role)) {
                    continue;
                }
                $role = Roles::canonical(trim($role));
                if ($group !== '' && in_array($role, $this->assignableRoles(), true)) {
                    $mappings[$group] = $role;
                }
            }
        }
        $raw['oidc']['roleMappings'] = $mappings;
        $raw['oidc']['enabled'] = false;
        $raw['oidc']['clientSecretEncrypted'] = '';
        if (trim((string) ($oidc['clientId'] ?? '')) !== '' || trim((string) ($oidc['issuer'] ?? '')) !== '') {
            $warnings[] = 'OIDC client secrets are not exported; re-enter the client secret and enable single sign-on after import/clone.';
        }
        $idFed = is_array($config['identityFederation'] ?? null) ? $config['identityFederation'] : [];
        $raw['identityFederation'] = ['enabled' => false, 'providers' => []];
        if (is_array($idFed['providers'] ?? null)) {
            $providers = [];
            foreach ($idFed['providers'] as $provider) {
                if (!is_array($provider)) {
                    continue;
                }
                $id = trim((string) ($provider['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $providers[] = [
                    'id' => $id,
                    'label' => trim((string) ($provider['label'] ?? $id)),
                    'enabled' => false,
                    'issuer' => trim((string) ($provider['issuer'] ?? '')),
                    'clientId' => trim((string) ($provider['clientId'] ?? '')),
                    'audience' => is_array($provider['audience'] ?? null) ? array_values(array_map('strval', $provider['audience'])) : [],
                    'clientSecretEncrypted' => '',
                    'jwksUri' => trim((string) ($provider['jwksUri'] ?? '')),
                    'allowedDomains' => is_array($provider['allowedDomains'] ?? null) ? array_values(array_map('strval', $provider['allowedDomains'])) : [],
                    'autoProvision' => Input::bool($provider['autoProvision'] ?? true, true),
                    'defaultRole' => in_array(Roles::canonical(trim((string) ($provider['defaultRole'] ?? Roles::SERVICE_REQUESTER))), $this->assignableRoles(), true) ? Roles::canonical(trim((string) ($provider['defaultRole'] ?? Roles::SERVICE_REQUESTER))) : Roles::SERVICE_REQUESTER,
                    'groupClaim' => trim((string) ($provider['groupClaim'] ?? 'groups')) ?: 'groups',
                    'roleMappings' => is_array($provider['roleMappings'] ?? null) ? $provider['roleMappings'] : [],
                    'claimMapping' => is_array($provider['claimMapping'] ?? null) ? $provider['claimMapping'] : ['subject' => 'sub', 'email' => 'email', 'name' => 'name', 'groups' => 'groups'],
                    'peerInstallId' => trim((string) ($provider['peerInstallId'] ?? '')),
                    'allowedScopes' => is_array($provider['allowedScopes'] ?? null) ? array_values(array_map('strval', $provider['allowedScopes'])) : [],
                    'maxAssertionAgeSeconds' => max(30, min(3600, (int) ($provider['maxAssertionAgeSeconds'] ?? 300))),
                ];
            }
            $raw['identityFederation']['providers'] = $providers;
            if ($providers !== []) {
                $warnings[] = 'Trusted identity provider client secrets are not exported; re-enter secrets and enable identity federation after import/clone.';
            }
        }
        $this->store->mutateTenant($tenantId, self::CONFIG_FILE, static function (array &$doc) use ($raw): void {
            $doc = $raw;
        }, $this->defaults());
        return ['imported' => true, 'warnings' => $warnings];
    }

    /** OIDC state helpers used by OidcService. */
    public function storeOidcState(string $state, array $record): void
    {
        $this->store->mutate(self::OIDC_STATES_FILE, static function (array &$doc) use ($state, $record): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items = array_values(array_filter($items, static fn ($item): bool => is_array($item) && (int) ($item['expiresTs'] ?? 0) >= time()));
            $items[] = ['stateHash' => hash('sha256', $state)] + $record;
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
    }

    /** @return array<string, mixed>|null */
    public function consumeOidcState(string $state): ?array
    {
        if ($state === '') {
            return null;
        }
        $hash = hash('sha256', $state);
        $match = null;
        $this->store->mutate(self::OIDC_STATES_FILE, static function (array &$doc) use ($hash, &$match): void {
            $kept = [];
            foreach (($doc['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (hash_equals((string) ($item['stateHash'] ?? ''), $hash) && $match === null) {
                    $match = $item;
                    continue;
                }
                if ((int) ($item['expiresTs'] ?? 0) >= time()) {
                    $kept[] = $item;
                }
            }
            $doc['items'] = $kept;
        }, ['version' => 1, 'items' => []]);
        if ($match === null || (int) ($match['expiresTs'] ?? 0) < time()) {
            return null;
        }
        return $match;
    }

    private function requireDirectoryRead(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization->can($ctx, 'core_directory', 'read', CorePolicies::directoryObject($tenantId));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view authentication settings.');
        }
    }

    private function requireDirectoryConfigure(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization->can($ctx, 'core_directory', 'configure', CorePolicies::directoryObject($tenantId));
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators or tenant administrators with authentication permission can configure authentication.');
        }
    }

    /** @return array<string, mixed> */
    private function normalizeStoredConfig(array $doc): array
    {
        $defaults = $this->defaults();
        $idFedRaw = is_array($doc['identityFederation'] ?? null) ? $doc['identityFederation'] : [];
        $idFedProviders = [];
        foreach (is_array($idFedRaw['providers'] ?? null) ? $idFedRaw['providers'] : [] as $provider) {
            if (!is_array($provider)) {
                continue;
            }
            $provider = array_merge([
                'id' => '', 'label' => '', 'enabled' => true, 'issuer' => '', 'clientId' => '',
                'audience' => [], 'clientSecretEncrypted' => '', 'jwksUri' => '', 'allowedDomains' => [],
                'autoProvision' => true, 'defaultRole' => Roles::SERVICE_REQUESTER, 'groupClaim' => 'groups',
                'roleMappings' => [], 'claimMapping' => ['subject' => 'sub', 'email' => 'email', 'name' => 'name', 'groups' => 'groups'],
                'peerInstallId' => '', 'allowedScopes' => [], 'maxAssertionAgeSeconds' => 300,
            ], $provider);
            foreach (['audience', 'allowedDomains', 'allowedScopes'] as $listKey) {
                $provider[$listKey] = is_array($provider[$listKey] ?? null) ? array_values($provider[$listKey]) : [];
            }
            $provider['roleMappings'] = is_array($provider['roleMappings'] ?? null) ? $provider['roleMappings'] : [];
            $provider['claimMapping'] = is_array($provider['claimMapping'] ?? null)
                ? array_merge(['subject' => 'sub', 'email' => 'email', 'name' => 'name', 'groups' => 'groups'], $provider['claimMapping'])
                : ['subject' => 'sub', 'email' => 'email', 'name' => 'name', 'groups' => 'groups'];
            $idFedProviders[] = $provider;
        }
        $config = [
            'version' => 1,
            'oidc' => array_merge($defaults['oidc'], is_array($doc['oidc'] ?? null) ? $doc['oidc'] : []),
            'session' => array_merge($defaults['session'], is_array($doc['session'] ?? null) ? $doc['session'] : []),
            'mfa' => array_merge($defaults['mfa'], is_array($doc['mfa'] ?? null) ? $doc['mfa'] : []),
            'identityFederation' => [
                'enabled' => (bool) ($idFedRaw['enabled'] ?? false),
                'providers' => $idFedProviders,
            ],
        ];
        $config['oidc']['roleMappings'] = is_array($config['oidc']['roleMappings'] ?? null) ? $config['oidc']['roleMappings'] : [];
        $config['oidc']['allowedDomains'] = is_array($config['oidc']['allowedDomains'] ?? null) ? array_values($config['oidc']['allowedDomains']) : [];
        return $config;
    }

    /**
     * Validate and normalize identityFederation config input.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $existing
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private function normalizeIdentityFederationInput(array $input, array $existing, array &$errors): array
    {
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], false) : (bool) ($existing['enabled'] ?? false);
        $rawProviders = array_key_exists('providers', $input) ? $input['providers'] : ($existing['providers'] ?? []);
        if (!is_array($rawProviders)) {
            $errors['identityFederation.providers'] = 'Trusted identity providers must be a list.';
            $rawProviders = [];
        }
        $existingById = [];
        foreach (($existing['providers'] ?? []) as $existingProvider) {
            if (is_array($existingProvider) && is_string($existingProvider['id'] ?? null)) {
                $existingById[(string) $existingProvider['id']] = $existingProvider;
            }
        }
        $providers = [];
        $seen = [];
        if (count($rawProviders) > 20) {
            $errors['identityFederation.providers'] = 'Configure at most 20 trusted identity providers.';
            $rawProviders = array_slice($rawProviders, 0, 20);
        }
        foreach (array_values($rawProviders) as $index => $raw) {
            if (!is_array($raw)) {
                $errors['identityFederation.providers'] = 'Each trusted identity provider must be an object.';
                continue;
            }
            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '' || preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/', $id) !== 1) {
                $errors['identityFederation.providers.' . $index . '.id'] = 'Use a provider id of 2-64 lowercase letters, numbers, hyphens or underscores.';
            } elseif (isset($seen[$id])) {
                $errors['identityFederation.providers.' . $index . '.id'] = 'Provider ids must be unique.';
            }
            $seen[$id] = true;
            $prev = $existingById[$id] ?? [];
            $providerEnabled = array_key_exists('enabled', $raw) ? Input::bool($raw['enabled'], true) : (bool) ($prev['enabled'] ?? true);
            $label = trim((string) ($raw['label'] ?? $prev['label'] ?? $id));
            if (mb_strlen($label) > 80) {
                $errors['identityFederation.providers.' . $index . '.label'] = 'Label must be 80 characters or fewer.';
                $label = mb_substr($label, 0, 80);
            }
            $issuer = trim((string) ($raw['issuer'] ?? $prev['issuer'] ?? ''));
            if ($issuer !== '' && !$this->validHttpUrl($issuer)) {
                $errors['identityFederation.providers.' . $index . '.issuer'] = 'Enter a valid issuer URL (HTTP is allowed only for local mock endpoints).';
            }
            $clientId = trim((string) ($raw['clientId'] ?? $prev['clientId'] ?? ''));
            if (mb_strlen($clientId) > 300) {
                $errors['identityFederation.providers.' . $index . '.clientId'] = 'Client ID must be 300 characters or fewer.';
            }
            $audienceRaw = $raw['audience'] ?? $prev['audience'] ?? [];
            if (is_string($audienceRaw)) {
                $audienceRaw = preg_split('/[\s,;]+/', $audienceRaw) ?: [];
            }
            $audience = [];
            if (is_array($audienceRaw)) {
                foreach ($audienceRaw as $aud) {
                    if (!is_string($aud)) {
                        continue;
                    }
                    $aud = trim($aud);
                    if ($aud !== '' && strlen($aud) <= 300 && !in_array($aud, $audience, true)) {
                        $audience[] = $aud;
                    }
                }
            }
            if ($audience === [] && $clientId !== '') {
                $audience = [$clientId];
            }
            $jwksUri = trim((string) ($raw['jwksUri'] ?? $prev['jwksUri'] ?? ''));
            if ($jwksUri !== '' && !$this->validHttpUrl($jwksUri)) {
                $errors['identityFederation.providers.' . $index . '.jwksUri'] = 'Enter a valid JWKS URL.';
            }
            $secretEncrypted = (string) ($prev['clientSecretEncrypted'] ?? '');
            if (array_key_exists('clientSecret', $raw) && is_string($raw['clientSecret']) && $raw['clientSecret'] !== '') {
                $secretEncrypted = Crypto::encrypt($raw['clientSecret'], $this->users->appSecret());
            }
            if (!empty($raw['clearClientSecret'])) {
                $secretEncrypted = '';
            }
            if ($providerEnabled && $secretEncrypted === '' && $jwksUri === '') {
                $errors['identityFederation.providers.' . $index . '.clientSecret'] = 'Enter a client secret (HS256) or a JWKS URL (RS256) for an enabled identity provider.';
            }
            $domainsRaw = $raw['allowedDomains'] ?? $prev['allowedDomains'] ?? [];
            if (is_string($domainsRaw)) {
                $domainsRaw = preg_split('/[\s,;]+/', $domainsRaw) ?: [];
            }
            $domains = [];
            if (is_array($domainsRaw)) {
                foreach ($domainsRaw as $domain) {
                    if (!is_string($domain)) {
                        continue;
                    }
                    $domain = strtolower(trim($domain, " \t\n\r\0\x0B@."));
                    if ($domain === '') {
                        continue;
                    }
                    if (preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $domain) !== 1 || !str_contains($domain, '.')) {
                        $errors['identityFederation.providers.' . $index . '.allowedDomains'] = 'Enter comma-separated email domains such as example.com.';
                        continue;
                    }
                    if (!in_array($domain, $domains, true)) {
                        $domains[] = $domain;
                    }
                }
            }
            $defaultRole = Roles::canonical(trim((string) ($raw['defaultRole'] ?? $prev['defaultRole'] ?? Roles::SERVICE_REQUESTER)));
            if (!in_array($defaultRole, $this->assignableRoles(), true)) {
                $errors['identityFederation.providers.' . $index . '.defaultRole'] = 'Select a valid non-administrative default role.';
                $defaultRole = Roles::SERVICE_REQUESTER;
            }
            $groupClaim = trim((string) ($raw['groupClaim'] ?? $prev['groupClaim'] ?? 'groups'));
            if ($groupClaim === '' || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $groupClaim) !== 1) {
                $groupClaim = 'groups';
                $errors['identityFederation.providers.' . $index . '.groupClaim'] = 'Enter a valid claim name for group membership.';
            }
            $mappingSource = $raw['roleMappings'] ?? $prev['roleMappings'] ?? [];
            $mappings = [];
            if (is_array($mappingSource)) {
                foreach ($mappingSource as $group => $role) {
                    if ((!is_string($group) && !is_int($group)) || !is_string($role)) {
                        continue;
                    }
                    $group = trim((string) $group);
                    $role = Roles::canonical(trim($role));
                    if ($group === '' || $role === '') {
                        continue;
                    }
                    if (!in_array($role, $this->assignableRoles(), true)) {
                        $errors['identityFederation.providers.' . $index . '.roleMappings'] = 'Role mappings may only grant non-administrative roles.';
                        continue;
                    }
                    $mappings[$group] = $role;
                }
            }
            $claimSource = $raw['claimMapping'] ?? $prev['claimMapping'] ?? [];
            $claimMapping = [];
            foreach (['subject' => 'sub', 'email' => 'email', 'name' => 'name', 'groups' => $groupClaim] as $key => $default) {
                $value = is_array($claimSource) ? trim((string) ($claimSource[$key] ?? $default)) : $default;
                if ($value === '' || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $value) !== 1) {
                    $errors['identityFederation.providers.' . $index . '.claimMapping.' . $key] = 'Enter a valid claim name.';
                    $value = $default;
                }
                $claimMapping[$key] = $value;
            }
            $peerInstallId = trim((string) ($raw['peerInstallId'] ?? $prev['peerInstallId'] ?? ''));
            if ($peerInstallId !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,120}$/', $peerInstallId) !== 1) {
                $errors['identityFederation.providers.' . $index . '.peerInstallId'] = 'Enter a valid installation id or leave blank.';
                $peerInstallId = '';
            }
            $allowedScopesSource = $raw['allowedScopes'] ?? $prev['allowedScopes'] ?? [];
            if (is_string($allowedScopesSource)) {
                $allowedScopesSource = array_values(array_filter(array_map('trim', explode(',', $allowedScopesSource)), static fn (string $s): bool => $s !== ''));
            }
            $allowedScopes = [];
            if (is_array($allowedScopesSource)) {
                foreach ($allowedScopesSource as $scope) {
                    if (!is_string($scope) || trim($scope) === '' || strlen(trim($scope)) > 120) {
                        continue;
                    }
                    $scope = trim($scope);
                    if (!in_array($scope, $allowedScopes, true)) {
                        $allowedScopes[] = $scope;
                    }
                }
            }
            $maxAge = array_key_exists('maxAssertionAgeSeconds', $raw) ? (int) $raw['maxAssertionAgeSeconds'] : (int) ($prev['maxAssertionAgeSeconds'] ?? 300);
            if ($maxAge < 30 || $maxAge > 3600) {
                $errors['identityFederation.providers.' . $index . '.maxAssertionAgeSeconds'] = 'Assertion max age must be between 30 and 3600 seconds.';
                $maxAge = 300;
            }
            if ($providerEnabled && ($issuer === '' || $clientId === '')) {
                $errors['identityFederation.providers.' . $index . '.issuer'] = 'Enter both issuer and client ID for an enabled identity provider.';
            }
            $providers[] = [
                'id' => $id,
                'label' => $label !== '' ? $label : $id,
                'enabled' => $providerEnabled,
                'issuer' => $issuer,
                'clientId' => $clientId,
                'audience' => $audience,
                'clientSecretEncrypted' => $secretEncrypted,
                'jwksUri' => $jwksUri,
                'allowedDomains' => $domains,
                'autoProvision' => array_key_exists('autoProvision', $raw) ? Input::bool($raw['autoProvision'], true) : (bool) ($prev['autoProvision'] ?? true),
                'defaultRole' => $defaultRole,
                'groupClaim' => $groupClaim,
                'roleMappings' => $mappings,
                'claimMapping' => $claimMapping,
                'peerInstallId' => $peerInstallId,
                'allowedScopes' => $allowedScopes,
                'maxAssertionAgeSeconds' => $maxAge,
            ];
        }
        return ['enabled' => $enabled, 'providers' => $providers];
    }

    /** @return string[] */
    private function assignableRoles(): array
    {
        $privileged = [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN];
        $roles = [];
        $configPath = dirname(__DIR__, 2) . '/config/itsm/roles.json';
        $raw = is_file($configPath) ? json_decode((string) file_get_contents($configPath), true) : null;
        if (is_array($raw['roles'] ?? null)) {
            foreach ($raw['roles'] as $role) {
                if (is_array($role) && is_string($role['id'] ?? null) && !in_array($role['id'], $privileged, true)) {
                    $roles[] = Roles::canonical($role['id']);
                }
            }
        }
        if ($roles === []) {
            $roles = [Roles::SERVICE_REQUESTER, 'app:tiny_tickets:support_agent'];
        }
        return array_values(array_unique(array_filter($roles)));
    }

    private function validHttpUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme !== 'http') {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || str_ends_with($host, '.test') || str_ends_with($host, '.example');
    }

    /** @return array<string, mixed>|null */
    private function mfaEntry(string $userId): ?array
    {
        $doc = $this->store->read(self::MFA_FILE, ['version' => 1, 'users' => []]);
        $entry = $doc['users'][$userId] ?? null;
        return is_array($entry) ? $entry : null;
    }

    /** @param array<string, mixed> $entry */
    private function saveMfaEntry(string $userId, array $entry): void
    {
        $this->store->mutate(self::MFA_FILE, static function (array &$doc) use ($userId, $entry): void {
            $doc['version'] = 1;
            $doc['users'] = is_array($doc['users'] ?? null) ? $doc['users'] : [];
            $doc['users'][$userId] = $entry;
        }, ['version' => 1, 'users' => []]);
    }

    /** @return array<string, mixed>|null */
    private function findSessionBySid(string $sid): ?array
    {
        $hash = hash('sha256', $sid);
        foreach ($this->store->read(self::SESSIONS_FILE, ['version' => 1, 'items' => []])['items'] ?? [] as $item) {
            if (is_array($item) && hash_equals((string) ($item['tokenHash'] ?? ''), $hash)) {
                return $item;
            }
        }
        return null;
    }

    private function revokeSessionRecord(string $id): void
    {
        if ($this->readOnly || $id === '') {
            return;
        }
        $now = Dates::now();
        $this->store->mutate(self::SESSIONS_FILE, static function (array &$doc) use ($id, $now): void {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && ($item['id'] ?? '') === $id && empty($item['revokedAt'])) {
                    $doc['items'][$index]['revokedAt'] = $now;
                    break;
                }
            }
        }, ['version' => 1, 'items' => []]);
    }

    /** @param array<string, mixed> $details @return array<string, mixed> */
    private function scrubDetails(array $details): array
    {
        $out = [];
        foreach ($details as $key => $value) {
            $lower = strtolower((string) $key);
            if (preg_match('/token|secret|password|code|authorization|cookie|credential/', $lower) === 1) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[(string) $key] = is_string($value) ? mb_substr($value, 0, 200) : $value;
            }
        }
        return $out;
    }

    public static function base32Encode(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;
    }

    public static function base32Decode(string $value): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $value = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $value) ?? '');
        $bits = '';
        foreach (str_split($value) as $char) {
            $pos = strpos($alphabet, $char);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }
        return $out;
    }

    public static function totpCode(string $secret, ?int $counter = null): string
    {
        $key = self::base32Decode($secret);
        $counter ??= (int) floor(time() / 30);
        $binary = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24)
            | ((ord($hash[$offset + 1]) & 0xff) << 16)
            | ((ord($hash[$offset + 2]) & 0xff) << 8)
            | (ord($hash[$offset + 3]) & 0xff);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function verifyTotp(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', trim($code)) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }
        $counter = (int) floor(time() / 30);
        for ($offset = -$window; $offset <= $window; $offset++) {
            if (hash_equals(self::totpCode($secret, $counter + $offset), $code)) {
                return true;
            }
        }
        return false;
    }
}
