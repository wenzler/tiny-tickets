<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\Roles;

/**
 * Trusted OIDC/IdP user-identity federation (#89).
 *
 * A user authenticated by a configured shared/remote IdP presents a signed
 * ID-token/assertion for this tenant. Tiny Tickets verifies issuer, audience,
 * signature, freshness and replay, maps/provisions the federated tenant user
 * with non-administrative role mappings, then issues a short-lived delegated
 * app access token through AppTokenService. The token is still governed by
 * tenant app grants, token scope subset, provider enablement, acting-user
 * role/ownership policies and optional connected-installation peer ceilings.
 * No PHP session is created, no token chaining/escalation is possible, and
 * service/actorless principals are never mapped to a user.
 */
final class IdentityFederationService
{
    public const REPLAY_FILE = 'identity_federation_replay.json';
    private const REPLAY_MAX = 2000;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly AuthSecurityService $security,
        private readonly OidcService $oidc,
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly AppTokenService $appTokens,
        private readonly AuthService $auth,
        private readonly AppGrantService $grants,
        private readonly PluginCatalog $catalog,
        private readonly WorkspacePluginService $plugins,
        private readonly ?FederationPeerService $peers = null,
        private readonly bool $readOnly = false,
    ) {
    }

    /** Public discovery metadata for a tenant's trusted external identity providers (no secrets). */
    public function publicProviders(TenantDTO $tenant): array
    {
        $config = $this->security->identityFederationConfig($tenant->id);
        if (empty($config['enabled'])) {
            return ['enabled' => false, 'providers' => []];
        }
        $out = [];
        foreach ($config['providers'] as $provider) {
            if (empty($provider['enabled'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $provider['id'],
                'label' => (string) ($provider['label'] ?? $provider['id']),
                'issuer' => (string) $provider['issuer'],
                'clientId' => (string) $provider['clientId'],
                'audience' => array_values($provider['audience'] ?? [(string) $provider['clientId']]),
                'authMethod' => 'oidc_assertion',
                'allowedScopes' => array_values($provider['allowedScopes'] ?? []),
                'peerInstallId' => (string) ($provider['peerInstallId'] ?? '') ?: null,
            ];
        }
        return ['enabled' => true, 'providers' => $out];
    }

    /**
     * Exchange a signed OIDC assertion from a trusted client for a short-lived
     * delegated app token acting as the mapped federated tenant user.
     *
     * @param array<string, mixed> $input `{assertion|idToken, appId, providerApp?, scopes?, providerId?}`
     * @return array<string, mixed>
     */
    public function exchange(TenantDTO $tenant, array $input, string $ip = ''): array
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only. Identity token exchange is disabled.');
        }
        $assertion = trim((string) ($input['assertion'] ?? $input['idToken'] ?? $input['id_token'] ?? ''));
        $appId = trim((string) ($input['appId'] ?? $input['app'] ?? $input['client_id'] ?? ''));
        $providerApp = trim((string) ($input['providerApp'] ?? $input['provider'] ?? 'tiny_tickets'));
        if ($providerApp === '') {
            $providerApp = 'tiny_tickets';
        }
        $providerIdInput = trim((string) ($input['providerId'] ?? $input['provider_id'] ?? ''));
        $errors = [];
        if ($assertion === '' || strlen($assertion) > 20000) {
            $errors['assertion'] = 'Provide a signed ID token or federation assertion.';
        }
        if ($appId === '' || $this->catalog->find($appId) === null) {
            $errors['appId'] = 'Select a valid calling app.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $config = $this->security->identityFederationConfig($tenant->id);
        if (empty($config['enabled'])) {
            throw new HttpException(409, 'identity_federation_not_enabled', 'Trusted external identity federation is not enabled for this tenant.');
        }
        $providers = [];
        foreach ($config['providers'] as $provider) {
            if (!empty($provider['enabled'])) {
                $providers[] = $provider;
            }
        }
        if ($providerIdInput !== '') {
            $providers = array_values(array_filter($providers, static fn (array $p): bool => (string) ($p['id'] ?? '') === $providerIdInput));
        } else {
            $unverifiedIssuer = $this->unverifiedIssuer($assertion);
            if ($unverifiedIssuer !== '') {
                $matching = array_values(array_filter($providers, static fn (array $p): bool => rtrim((string) ($p['issuer'] ?? ''), '/') === $unverifiedIssuer));
                $providers = $matching;
            }
        }
        if ($providers === []) {
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'provider_not_trusted', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'identity_provider_not_trusted', 'The assertion issuer/client is not configured as a trusted identity provider for this tenant.');
        }
        $provider = null;
        $claims = null;
        $verificationError = null;
        foreach ($providers as $candidate) {
            try {
                $claims = $this->oidc->verifyFederatedAssertion($assertion, $candidate);
                $provider = $candidate;
                break;
            } catch (HttpException $e) {
                $verificationError = $e;
            }
        }
        if ($verificationError !== null && $verificationError->errorCode === 'identity_email_unverified') {
            throw $verificationError;
        }
        if ($provider === null || !is_array($claims)) {
            $detail = $verificationError?->details ?? [];
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', [
                'reason' => 'assertion_invalid', 'appId' => $appId, 'detailReason' => (string) ($detail['reason'] ?? ''),
            ], null, $ip);
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion is invalid or expired.', [
                'reason' => (string) ($detail['reason'] ?? 'invalid'),
            ]);
        }
        $providerId = (string) ($provider['id'] ?? '');
        $now = time();
        $iat = isset($claims['iat']) && is_numeric($claims['iat']) ? (int) $claims['iat'] : null;
        $maxAge = max(30, min(3600, (int) ($provider['maxAssertionAgeSeconds'] ?? 300)));
        if ($iat === null || $now - $iat > $maxAge) {
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'assertion_stale', 'providerId' => $providerId, 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'identity_assertion_stale', 'The federated identity assertion is too old. Obtain a fresh token from the identity provider.', [
                'maxAgeSeconds' => $maxAge,
            ]);
        }

        // Single-use replay protection keyed by jti + assertion hash.
        $jti = trim((string) ($claims['jti'] ?? ''));
        $keyHash = hash('sha256', ($jti !== '' ? $jti . '|' : '') . hash('sha256', $assertion));
        $expiresTs = max((int) ($claims['exp'] ?? $now) + 120, $now + 120);
        $replayed = false;
        $this->store->mutateTenant($tenant->id, self::REPLAY_FILE, static function (array &$doc) use ($keyHash, $providerId, $now, $expiresTs, &$replayed): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (hash_equals((string) ($item['keyHash'] ?? ''), $keyHash)) {
                    $replayed = true;
                    return;
                }
                if ((int) ($item['expiresTs'] ?? 0) >= $now) {
                    $kept[] = $item;
                }
            }
            $kept[] = [
                'keyHash' => $keyHash,
                'providerId' => $providerId,
                'usedAt' => Dates::now(),
                'usedTs' => $now,
                'expiresTs' => $expiresTs,
            ];
            if (count($kept) > self::REPLAY_MAX) {
                $kept = array_slice($kept, -self::REPLAY_MAX);
            }
            $doc['items'] = $kept;
        }, ['version' => 1, 'items' => []]);
        if ($replayed) {
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'assertion_replayed', 'providerId' => $providerId, 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'identity_assertion_replayed', 'This federated identity assertion has already been used.');
        }

        // Optional connected-installation peer binding and scope ceilings.
        $peer = null;
        $peerInstallId = trim((string) ($provider['peerInstallId'] ?? ''));
        if ($peerInstallId !== '') {
            if ($this->peers === null) {
                throw new HttpException(403, 'peer_trust_required', 'Connected-installation peer trust is required for this identity provider.');
            }
            $claimInstall = trim((string) ($claims['installId'] ?? $claims['peerInstallId'] ?? ''));
            if ($claimInstall !== '' && $claimInstall !== $peerInstallId) {
                throw new HttpException(403, 'peer_identity_mismatch', 'The assertion installation identity does not match the configured identity provider peer.', [
                    'expectedInstallId' => $peerInstallId,
                    'actualInstallId' => $claimInstall,
                ]);
            }
            $peer = $this->peers->inboundPeerByInstallId($tenant->id, $peerInstallId);
            if ($peer === null) {
                throw new HttpException(403, 'peer_trust_revoked', 'The connected installation identity provider peer is not trusted.');
            }
            if (!$peer->active) {
                throw new HttpException(403, 'peer_disabled', 'The connected installation identity provider peer is disabled.');
            }
            if ($peer->callingApp !== $appId || $peer->providerApp !== $providerApp) {
                throw new HttpException(403, 'peer_identity_mismatch', 'The connected installation peer identity does not match this identity exchange.', [
                    'appId' => $appId,
                    'providerApp' => $providerApp,
                ]);
            }
        }

        $mapping = is_array($provider['claimMapping'] ?? null) ? $provider['claimMapping'] : [];
        $claim = static function (string $key, string $default) use ($claims, $mapping): mixed {
            $name = trim((string) ($mapping[$key] ?? '')) ?: $default;
            return $claims[$name] ?? null;
        };
        $email = Input::normalizeEmail((string) ($claim('email', 'email') ?? ''));
        if (!Input::isEmail($email)) {
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'missing_email', 'providerId' => $providerId, 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated assertion does not contain a usable email address.', ['reason' => 'missing_email']);
        }
        $allowedDomains = array_values(array_filter(array_map(static fn ($d): string => strtolower(ltrim(trim((string) $d), '@')), is_array($provider['allowedDomains'] ?? null) ? $provider['allowedDomains'] : [])));
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        if ($allowedDomains !== [] && !in_array($domain, $allowedDomains, true)) {
            $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'domain_not_allowed', 'providerId' => $providerId, 'appId' => $appId, 'domain' => $domain], $email, $ip);
            throw new HttpException(403, 'identity_domain_not_allowed', 'This email domain is not allowed for the trusted identity provider.', ['domain' => $domain]);
        }
        $subject = trim((string) ($claim('subject', 'sub') ?? $email));
        if ($subject === '') {
            $subject = $email;
        }
        $name = trim((string) ($claim('name', 'name') ?? ''));
        if ($name === '') {
            $name = ucfirst(strstr($email, '@', true) ?: $email);
        }
        $groups = $this->claimGroups($claims, (string) (($provider['claimMapping']['groups'] ?? '') ?: ($provider['groupClaim'] ?? 'groups')));
        $user = $this->users->findByTenantEmail($tenant->id, $email);
        if ($user === null) {
            if (empty($provider['autoProvision'])) {
                $this->recordEvent($tenant->id, null, 'identity_assertion_exchange', 'failed', ['reason' => 'provisioning_disabled', 'providerId' => $providerId, 'appId' => $appId], $email, $ip);
                throw new HttpException(403, 'identity_provisioning_denied', 'Your account is not provisioned for this workspace.');
            }
            $nowIso = Dates::now();
            $assignments = $this->mappedAssignments($provider, $groups, []);
            if ($assignments === []) {
                $assignments = [new RoleAssignmentDTO((string) ($provider['defaultRole'] ?: Roles::SERVICE_REQUESTER), RoleAssignmentDTO::SCOPE_TENANT, null)];
            }
            $roles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $assignments)));
            $user = new UserDTO(
                id: Ids::new('usr'),
                tenantId: $tenant->id,
                name: mb_substr($name, 0, 100),
                email: $email,
                title: '',
                passwordHash: '',
                roles: $roles,
                groupIds: [],
                active: true,
                createdAt: $nowIso,
                updatedAt: $nowIso,
                lastLoginAt: null,
                assignments: $assignments,
                authSource: 'oidc',
                externalId: $subject,
                directoryId: null,
                directoryRoleKeys: $roles,
                directoryGroups: $groups,
                directoryGroupsSyncedAt: $nowIso,
            );
            $this->users->save($user);
        } else {
            if (!$user->active) {
                $this->recordEvent($tenant->id, $user->id, 'identity_assertion_exchange', 'failed', ['reason' => 'inactive', 'providerId' => $providerId, 'appId' => $appId], $email, $ip);
                throw new HttpException(403, 'account_inactive', 'This account is inactive.');
            }
            if ($user->apiOnly || $user->accountType === 'service') {
                throw new HttpException(403, 'identity_account_not_interactive', 'Service accounts cannot use federated user identity exchange.');
            }
            if (!empty($provider['roleMappings']) && ($user->authSource === 'oidc' || $user->directoryRoleKeys !== [])) {
                $next = $this->mappedAssignments($provider, $groups, $user->assignments, $user->directoryRoleKeys);
                $newRoles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next)));
                $user->assignments = $next;
                $user->roles = $newRoles;
                $user->directoryRoleKeys = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next)));
                $user->directoryGroups = $groups;
                $user->directoryGroupsSyncedAt = Dates::now();
                $user->updatedAt = Dates::now();
                $this->users->save($user);
            }
        }

        if (!$this->plugins->isEnabled($tenant->id, $appId)) {
            $label = (string) ($this->catalog->find($appId)['label'] ?? $appId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if ($providerApp !== $appId && !$this->plugins->isEnabled($tenant->id, $providerApp)) {
            $label = (string) ($this->catalog->find($providerApp)['label'] ?? $providerApp);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }

        $ctx = $this->auth->contextForUser($user, $tenant->id);
        if ($ctx->tenant->id !== $tenant->id) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The mapped user does not belong to the authorization tenant.', ['reason' => 'tenant_mismatch']);
        }
        $requestedScopes = $this->parseScopes($input['scopes'] ?? null);
        $providerAllowed = array_values(array_filter(array_map('strval', is_array($provider['allowedScopes'] ?? null) ? $provider['allowedScopes'] : [])));
        $effective = $this->grants->effectiveScopes($tenant->id, $appId, $providerApp);
        if ($requestedScopes !== null) {
            if ($providerAllowed !== []) {
                $missingProvider = array_values(array_diff($requestedScopes, $providerAllowed));
                if ($missingProvider !== []) {
                    throw new HttpException(403, 'identity_scope_missing', 'The requested scope(s) are not allowed by this trusted identity provider.', [
                        'providerId' => $providerId,
                        'missingScopes' => $missingProvider,
                    ]);
                }
            }
            if ($peer !== null) {
                $missingPeer = array_values(array_diff($requestedScopes, $peer->allowedScopes));
                if ($missingPeer !== []) {
                    throw new HttpException(403, 'peer_scope_missing', 'The requested scope(s) are not allowed by the connected installation peer relationship.', [
                        'peerId' => $peer->id,
                        'missingScopes' => $missingPeer,
                    ]);
                }
            }
            $issueScopes = $requestedScopes;
        } else {
            $issueScopes = $effective;
            if ($providerAllowed !== []) {
                $issueScopes = array_values(array_intersect($issueScopes, $providerAllowed));
            }
            if ($peer !== null) {
                $issueScopes = array_values(array_intersect($issueScopes, $peer->allowedScopes));
                if ($issueScopes === []) {
                    throw new HttpException(403, 'peer_scope_missing', 'No requested scopes are allowed by the connected installation peer relationship.', [
                        'peerId' => $peer->id,
                    ]);
                }
            }
            $issueScopes = array_values($issueScopes);
        }
        $issueInput = ['appId' => $appId, 'providerApp' => $providerApp];
        if ($requestedScopes !== null || $providerAllowed !== [] || $peer !== null) {
            $issueInput['scopes'] = $issueScopes;
        }
        $binding = $peer !== null ? ['peerId' => $peer->id, 'peerInstallId' => $peer->installId] : [];
        try {
            $issued = $this->appTokens->issue($ctx, $issueInput, $binding);
        } catch (HttpException $e) {
            $this->recordEvent($tenant->id, $user->id, 'identity_assertion_exchange', 'failed', [
                'reason' => $e->errorCode, 'providerId' => $providerId, 'appId' => $appId,
                'providerApp' => $providerApp, 'scopes' => $issueScopes,
            ], $email, $ip);
            throw $e;
        }
        $this->recordEvent($tenant->id, $user->id, 'identity_assertion_exchange', 'success', [
            'providerId' => $providerId,
            'issuer' => (string) $provider['issuer'],
            'subject' => $subject,
            'appId' => $appId,
            'providerApp' => $providerApp,
            'scopes' => array_values(array_map('strval', $issued['scopes'] ?? [])),
        ] + ($peer !== null ? ['peerId' => $peer->id, 'peerInstallId' => $peer->installId] : []), $email, $ip);
        return $issued + [
            'identityFederation' => [
                'providerId' => $providerId,
                'issuer' => (string) $provider['issuer'],
                'subject' => $subject,
                'email' => $email,
                'authMethod' => 'oidc_assertion',
                'userId' => $user->id,
                'appId' => $appId,
                'providerApp' => $providerApp,
                'peerId' => $peer?->id,
                'peerInstallId' => $peer?->installId,
            ],
        ];
    }

    /** @return string[]|null */
    private function parseScopes(mixed $raw): ?array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if (is_string($raw)) {
            $raw = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => $s !== ''));
        }
        if (!is_array($raw)) {
            throw HttpException::validation(['scopes' => 'Scopes must be a list of scope identifiers.']);
        }
        $out = [];
        foreach ($raw as $scope) {
            if (!is_string($scope) || trim($scope) === '' || strlen(trim($scope)) > 120) {
                throw HttpException::validation(['scopes' => 'Scopes must be non-empty scope identifiers.']);
            }
            $scope = trim($scope);
            if (!in_array($scope, $out, true)) {
                $out[] = $scope;
            }
        }
        return $out;
    }

    private function unverifiedIssuer(string $jwt): string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return '';
        }
        $json = OidcService::base64UrlDecode($parts[1]);
        if ($json === '') {
            return '';
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || !is_string($payload['iss'] ?? null)) {
            return '';
        }
        return rtrim(trim($payload['iss']), '/');
    }

    /** @return string[] */
    private function claimGroups(array $claims, string $claim): array
    {
        $value = $claims[$claim] ?? [];
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $groups = [];
        foreach ($value as $group) {
            if (is_string($group) || is_int($group)) {
                $group = trim((string) $group);
                if ($group !== '' && !in_array($group, $groups, true)) {
                    $groups[] = $group;
                }
            }
        }
        return $groups;
    }

    /** @param RoleAssignmentDTO[] $existing @param string[] $previousMappedRoles @return RoleAssignmentDTO[] */
    private function mappedAssignments(array $provider, array $groups, array $existing, array $previousMappedRoles = []): array
    {
        $mappings = is_array($provider['roleMappings'] ?? null) ? $provider['roleMappings'] : [];
        $mapped = [];
        foreach ($mappings as $group => $role) {
            foreach ($groups as $candidate) {
                if (strcasecmp((string) $group, $candidate) === 0 && is_string($role) && $role !== '') {
                    $canonical = Roles::canonical($role);
                    if (!$this->isPrivilegedRole($canonical)) {
                        $mapped[$canonical] = true;
                    }
                }
            }
        }
        $mappedRoles = array_keys($mapped);
        $kept = [];
        foreach ($existing as $assignment) {
            if ($assignment instanceof RoleAssignmentDTO && in_array($assignment->role, $previousMappedRoles, true)) {
                continue;
            }
            if ($assignment instanceof RoleAssignmentDTO) {
                $kept[$assignment->key()] = $assignment;
            }
        }
        foreach ($mappedRoles as $role) {
            $assignment = new RoleAssignmentDTO(Roles::canonical($role), RoleAssignmentDTO::SCOPE_TENANT, null);
            $kept[$assignment->key()] = $assignment;
        }
        if ($kept === []) {
            $defaultRole = Roles::canonical((string) ($provider['defaultRole'] ?: Roles::SERVICE_REQUESTER));
            if ($this->isPrivilegedRole($defaultRole)) {
                $defaultRole = Roles::SERVICE_REQUESTER;
            }
            $assignment = new RoleAssignmentDTO($defaultRole, RoleAssignmentDTO::SCOPE_TENANT, null);
            $kept[$assignment->key()] = $assignment;
        }
        return array_values($kept);
    }

    private function isPrivilegedRole(string $role): bool
    {
        return in_array(Roles::canonical($role), [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN], true);
    }

    /** @param array<string, mixed> $details */
    private function recordEvent(string $tenantId, ?string $userId, string $event, string $outcome, array $details, ?string $email, string $ip): void
    {
        $this->security->recordEvent($tenantId, $userId, $event, $outcome, $details, $email, $ip);
    }
}
