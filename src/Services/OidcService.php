<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\Roles;

/**
 * OIDC authorization-code + PKCE provider. Tenant configuration lives in
 * AuthSecurityService; state/nonce/verifier are single-use server-side.
 * Endpoint discovery/JWKS/token calls go through HttpTransportInterface so
 * tests use a local mock IdP without network access.
 */
final class OidcService
{
    public function __construct(
        private readonly AuthSecurityService $security,
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly HttpTransportInterface $transport,
        private readonly string $baseUrl,
    ) {
    }

    /**
     * @param array<string, mixed> $options optional standalone app flow metadata
     * @return array{authorizeUrl:string,state:string}
     */
    public function start(TenantDTO $tenant, string $returnTo = '', string $ip = '', array $options = []): array
    {
        $config = $this->security->oidcConfig($tenant->id);
        if (empty($config['enabled']) || $config['clientSecret'] === '' || trim($config['clientId']) === '' || trim($config['issuer']) === '') {
            throw HttpException::conflict('Single sign-on is not enabled for this tenant.', 'oidc_not_configured');
        }
        $endpoints = $this->endpoints($config);
        $state = bin2hex(random_bytes(24));
        $nonce = bin2hex(random_bytes(20));
        $verifier = self::base64UrlEncode(random_bytes(48));
        $challenge = self::base64UrlEncode(hash('sha256', $verifier, true));
        $redirectUri = trim((string) $config['redirectUri']) !== ''
            ? trim((string) $config['redirectUri'])
            : rtrim($this->baseUrl, '/') . '/api/auth/oidc/callback';
        $returnTo = $this->safeReturnTo($returnTo);
        $expires = time() + 600;
        $stateRecord = [
            'tenantId' => $tenant->id,
            'nonce' => $nonce,
            'codeVerifier' => $verifier,
            'redirectUri' => $redirectUri,
            'returnTo' => $returnTo,
            'createdAt' => Dates::now(),
            'expiresTs' => $expires,
        ];
        foreach (['flow', 'appId', 'providerApp', 'appRedirectUri', 'appState', 'codeChallenge', 'appScopes'] as $optionKey) {
            if (array_key_exists($optionKey, $options)) {
                $stateRecord[$optionKey] = $options[$optionKey];
            }
        }
        $this->security->storeOidcState($state, $stateRecord);
        $this->security->recordEvent($tenant->id, null, 'oidc_start', 'success', ['returnTo' => $returnTo] + (
            in_array((string) ($options['flow'] ?? ''), ['standalone'], true)
                ? ['flow' => 'standalone', 'appId' => (string) ($options['appId'] ?? '')]
                : []
        ), null, $ip);
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => (string) $config['clientId'],
            'redirect_uri' => $redirectUri,
            'scope' => (string) $config['scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        $separator = str_contains((string) $endpoints['authorizationEndpoint'], '?') ? '&' : '?';
        return ['authorizeUrl' => $endpoints['authorizationEndpoint'] . $separator . $query, 'state' => $state];
    }

    /** @return array{user:UserDTO,tenantId:string,returnTo:string} */
    public function callback(string $code, string $state, string $ip = ''): array
    {
        $code = trim($code);
        if ($code === '' || trim($state) === '') {
            throw HttpException::unauthorized('The single sign-on response is incomplete.', 'oidc_invalid_request');
        }
        $stored = $this->security->consumeOidcState($state);
        if ($stored === null) {
            throw HttpException::unauthorized('The single sign-on state is invalid or has expired.', 'oidc_invalid_state');
        }
        $tenantId = (string) ($stored['tenantId'] ?? '');
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw HttpException::unauthorized('The single sign-on tenant no longer exists.', 'oidc_invalid_state');
        }
        $config = $this->security->oidcConfig($tenantId);
        if (empty($config['enabled']) || $config['clientSecret'] === '') {
            throw HttpException::conflict('Single sign-on is not enabled for this tenant.', 'oidc_not_configured');
        }
        $endpoints = $this->endpoints($config);
        $redirectUri = (string) ($stored['redirectUri'] ?? '');
        $form = http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => (string) $config['clientId'],
            'client_secret' => (string) $config['clientSecret'],
            'code_verifier' => (string) ($stored['codeVerifier'] ?? ''),
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->transport->request('POST', (string) $endpoints['tokenEndpoint'], [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ], $form);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $this->security->recordEvent($tenantId, null, 'oidc_callback', 'failed', ['reason' => 'token_exchange_failed', 'status' => $response['status']], null, $ip);
            throw HttpException::unauthorized('Single sign-on token exchange failed.', 'oidc_token_exchange_failed');
        }
        $tokenData = json_decode($response['body'], true);
        if (!is_array($tokenData) || !is_string($tokenData['id_token'] ?? null) || $tokenData['id_token'] === '') {
            $this->security->recordEvent($tenantId, null, 'oidc_callback', 'failed', ['reason' => 'missing_id_token'], null, $ip);
            throw HttpException::unauthorized('The identity provider did not return an ID token.', 'oidc_invalid_token');
        }
        $claims = $this->verifyIdToken((string) $tokenData['id_token'], $config, (string) ($stored['nonce'] ?? ''), $endpoints);
        $email = Input::normalizeEmail((string) ($claims['email'] ?? ''));
        if (!Input::isEmail($email)) {
            $this->security->recordEvent($tenantId, null, 'oidc_callback', 'failed', ['reason' => 'missing_email'], null, $ip);
            throw HttpException::unauthorized('The identity provider did not return a usable email address.', 'oidc_missing_email');
        }
        $allowedDomains = array_values(array_filter(array_map(static fn ($d): string => strtolower(ltrim(trim((string) $d), '@')), is_array($config['allowedDomains'] ?? null) ? $config['allowedDomains'] : [])));
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        if ($allowedDomains !== [] && !in_array($domain, $allowedDomains, true)) {
            $this->security->recordEvent($tenantId, null, 'oidc_login', 'failed', ['reason' => 'domain_not_allowed', 'domain' => $domain], $email, $ip);
            throw HttpException::forbidden('This email domain is not allowed for single sign-on.', 'oidc_domain_not_allowed');
        }
        $name = trim((string) ($claims['name'] ?? $claims['preferred_username'] ?? ''));
        if ($name === '') {
            $name = ucfirst(strstr($email, '@', true) ?: $email);
        }
        $groups = $this->claimGroups($claims, (string) ($config['groupClaim'] ?? 'groups'));
        $subject = trim((string) ($claims['sub'] ?? $email));
        $user = $this->users->findByTenantEmail($tenantId, $email);
        if ($user === null) {
            if (empty($config['autoProvision'])) {
                $this->security->recordEvent($tenantId, null, 'oidc_login', 'failed', ['reason' => 'provisioning_disabled'], $email, $ip);
                throw HttpException::forbidden('Your account is not provisioned for this workspace.', 'oidc_provisioning_denied');
            }
            $now = Dates::now();
            $assignments = $this->mappedAssignments($config, $groups, []);
            if ($assignments === []) {
                $assignments = [new RoleAssignmentDTO((string) ($config['defaultRole'] ?: Roles::SERVICE_REQUESTER), RoleAssignmentDTO::SCOPE_TENANT, null)];
            }
            $roles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $assignments)));
            $user = new UserDTO(
                id: Ids::new('usr'),
                tenantId: $tenantId,
                name: mb_substr($name, 0, 100),
                email: $email,
                title: '',
                passwordHash: '',
                roles: $roles,
                groupIds: [],
                active: true,
                createdAt: $now,
                updatedAt: $now,
                lastLoginAt: null,
                assignments: $assignments,
                authSource: 'oidc',
                externalId: $subject,
                directoryId: null,
                directoryRoleKeys: $roles,
                directoryGroups: $groups,
                directoryGroupsSyncedAt: $now,
            );
            $this->users->save($user);
        } else {
            if (!$user->active) {
                $this->security->recordEvent($tenantId, $user->id, 'oidc_login', 'failed', ['reason' => 'inactive'], $email, $ip);
                throw HttpException::forbidden('This account is inactive.', 'account_inactive');
            }
            if ($user->apiOnly || $user->accountType === 'service') {
                throw HttpException::forbidden('Service accounts cannot sign in with single sign-on.', 'oidc_account_not_interactive');
            }
            if (!empty($config['roleMappings']) && ($user->authSource === 'oidc' || $user->directoryRoleKeys !== [])) {
                $next = $this->mappedAssignments($config, $groups, $user->assignments, $user->directoryRoleKeys);
                $newRoles = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next)));
                $nextKeys = array_values(array_unique(array_map(static fn (RoleAssignmentDTO $a): string => $a->role, $next)));
                $user->assignments = $next;
                $user->roles = $newRoles;
                $user->directoryRoleKeys = array_values(array_intersect($nextKeys, $this->configuredMappingRoles($config)));
                $user->directoryGroups = $groups;
                $user->directoryGroupsSyncedAt = Dates::now();
                $user->updatedAt = Dates::now();
                $this->users->save($user);
            } elseif ($user->authSource === 'oidc') {
                $user->directoryGroups = $groups;
                $user->directoryGroupsSyncedAt = Dates::now();
                $user->updatedAt = Dates::now();
                $this->users->save($user);
            }
        }
        $this->security->recordEvent($tenantId, $user->id, 'oidc_login', 'success', ['provider' => 'oidc'], $email, $ip);
        $result = ['user' => $user, 'tenantId' => $tenantId, 'returnTo' => $this->safeReturnTo((string) ($stored['returnTo'] ?? ''))];
        foreach (['flow', 'appId', 'providerApp', 'appRedirectUri', 'appState', 'codeChallenge', 'appScopes'] as $optionKey) {
            if (array_key_exists($optionKey, $stored)) {
                $result[$optionKey] = $stored[$optionKey];
            }
        }
        return $result;
    }

    /**
     * Verify a user identity assertion (OIDC ID token / signed JWT) from a
     * configured trusted external identity provider/client. Used by
     * IdentityFederationService for sessionless cross-install token exchange.
     *
     * @param array<string, mixed> $config provider config with issuer/clientId/audience/clientSecret/jwksUri
     * @return array<string, mixed> verified claims
     */
    public function verifyFederatedAssertion(string $jwt, array $config): array
    {
        $jwt = trim($jwt);
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion is malformed.', ['reason' => 'malformed']);
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode(self::base64UrlDecode($encodedHeader), true);
        $claims = json_decode(self::base64UrlDecode($encodedPayload), true);
        if (!is_array($header) || !is_array($claims)) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion is malformed.', ['reason' => 'malformed']);
        }
        $alg = (string) ($header['alg'] ?? '');
        $signature = self::base64UrlDecode($encodedSignature);
        $signed = $encodedHeader . '.' . $encodedPayload;
        if ($alg === 'HS256') {
            $secret = (string) ($config['clientSecret'] ?? '');
            if ($secret === '') {
                throw new HttpException(401, 'identity_assertion_invalid', 'The trusted identity provider has no client secret for HS256 verification.', ['reason' => 'signature_invalid']);
            }
            $expected = hash_hmac('sha256', $signed, $secret, true);
            if (!hash_equals($expected, $signature)) {
                throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion signature is invalid.', ['reason' => 'signature_invalid']);
            }
        } elseif ($alg === 'RS256') {
            $jwksUri = trim((string) ($config['jwksUri'] ?? ''));
            if ($jwksUri === '') {
                throw new HttpException(401, 'identity_assertion_invalid', 'The trusted identity provider has no JWKS URL for RS256 verification.', ['reason' => 'jwks_missing']);
            }
            try {
                $keys = $this->jwks($jwksUri);
            } catch (HttpException $e) {
                throw new HttpException(401, 'identity_assertion_invalid', 'The identity provider signing keys could not be loaded.', ['reason' => 'jwks_unavailable']);
            }
            $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
            $valid = false;
            foreach ($keys as $key) {
                if (!is_array($key) || ($key['kty'] ?? '') !== 'RSA' || !is_string($key['n'] ?? null) || !is_string($key['e'] ?? null)) {
                    continue;
                }
                if ($kid !== null && isset($key['kid']) && (string) $key['kid'] !== $kid) {
                    continue;
                }
                $pem = self::jwkToPem((string) $key['n'], (string) $key['e']);
                if ($pem !== null && openssl_verify($signed, $signature, $pem, OPENSSL_ALGO_SHA256) === 1) {
                    $valid = true;
                    break;
                }
            }
            if (!$valid) {
                throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion signature is invalid.', ['reason' => 'signature_invalid']);
            }
        } else {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion signing algorithm is not supported.', ['reason' => 'unsupported_algorithm']);
        }
        $expectedIssuer = rtrim(trim((string) ($config['issuer'] ?? '')), '/');
        $actualIssuer = rtrim(trim((string) ($claims['iss'] ?? '')), '/');
        if ($expectedIssuer === '' || $actualIssuer === '' || !hash_equals(strtolower($expectedIssuer), strtolower($actualIssuer))) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion issuer is invalid.', ['reason' => 'issuer_mismatch']);
        }
        $clientId = trim((string) ($config['clientId'] ?? ''));
        $expectedAudiences = [];
        foreach (is_array($config['audience'] ?? null) ? $config['audience'] : [] as $aud) {
            if (is_string($aud) && trim($aud) !== '') {
                $expectedAudiences[] = trim($aud);
            }
        }
        if ($expectedAudiences === [] && $clientId !== '') {
            $expectedAudiences = [$clientId];
        }
        $aud = $claims['aud'] ?? null;
        $actualAudiences = is_array($aud) ? array_values(array_map('strval', $aud)) : (is_string($aud) ? [$aud] : []);
        if ($expectedAudiences === [] || array_intersect($actualAudiences, $expectedAudiences) === []) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion audience is invalid.', ['reason' => 'audience_mismatch']);
        }
        if (isset($claims['azp']) && is_string($claims['azp']) && $clientId !== '' && !hash_equals($clientId, $claims['azp'])) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion authorized party is invalid.', ['reason' => 'azp_mismatch']);
        }
        $now = time();
        if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int) $claims['exp'] < $now - 30) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion has expired.', ['reason' => 'expired']);
        }
        if (isset($claims['nbf']) && (!is_numeric($claims['nbf']) || (int) $claims['nbf'] > $now + 60)) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion is not valid yet.', ['reason' => 'not_yet_valid']);
        }
        if (isset($claims['iat']) && (!is_numeric($claims['iat']) || (int) $claims['iat'] > $now + 120)) {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion issue time is invalid.', ['reason' => 'iat_future']);
        }
        if (!is_string($claims['sub'] ?? null) || trim((string) $claims['sub']) === '') {
            throw new HttpException(401, 'identity_assertion_invalid', 'The federated identity assertion has no subject.', ['reason' => 'missing_subject']);
        }
        if (($claims['email_verified'] ?? true) === false) {
            throw new HttpException(403, 'identity_email_unverified', 'Your email address must be verified by the identity provider.');
        }
        return $claims;
    }

    /** @return array{authorizationEndpoint:string,tokenEndpoint:string,jwksUri:string} */
    private function endpoints(array $config): array
    {
        $authorization = trim((string) ($config['authorizationEndpoint'] ?? ''));
        $token = trim((string) ($config['tokenEndpoint'] ?? ''));
        $jwks = trim((string) ($config['jwksUri'] ?? ''));
        if ($authorization !== '' && $token !== '' && $jwks !== '') {
            return ['authorizationEndpoint' => $authorization, 'tokenEndpoint' => $token, 'jwksUri' => $jwks];
        }
        $issuer = rtrim((string) $config['issuer'], '/');
        $discovery = $this->transport->request('GET', $issuer . '/.well-known/openid-configuration', ['Accept: application/json']);
        $doc = json_decode($discovery['body'], true);
        if ($discovery['status'] < 200 || $discovery['status'] >= 300 || !is_array($doc)) {
            throw HttpException::conflict('The OIDC discovery document could not be loaded.', 'oidc_discovery_failed');
        }
        $authorization = $authorization !== '' ? $authorization : trim((string) ($doc['authorization_endpoint'] ?? ''));
        $token = $token !== '' ? $token : trim((string) ($doc['token_endpoint'] ?? ''));
        $jwks = $jwks !== '' ? $jwks : trim((string) ($doc['jwks_uri'] ?? ''));
        if ($authorization === '' || $token === '' || $jwks === '') {
            throw HttpException::conflict('The OIDC discovery document is missing required endpoints.', 'oidc_discovery_incomplete');
        }
        return ['authorizationEndpoint' => $authorization, 'tokenEndpoint' => $token, 'jwksUri' => $jwks];
    }

    /** @return array<string, mixed> */
    private function verifyIdToken(string $jwt, array $config, string $expectedNonce, array $endpoints): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw HttpException::unauthorized('The ID token is malformed.', 'oidc_invalid_token');
        }
        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode(self::base64UrlDecode($encodedHeader), true);
        $claims = json_decode(self::base64UrlDecode($encodedPayload), true);
        if (!is_array($header) || !is_array($claims)) {
            throw HttpException::unauthorized('The ID token is malformed.', 'oidc_invalid_token');
        }
        $alg = (string) ($header['alg'] ?? '');
        $signature = self::base64UrlDecode($encodedSignature);
        $signed = $encodedHeader . '.' . $encodedPayload;
        if ($alg === 'HS256') {
            $expected = hash_hmac('sha256', $signed, (string) $config['clientSecret'], true);
            if (!hash_equals($expected, $signature)) {
                throw HttpException::unauthorized('The ID token signature is invalid.', 'oidc_invalid_token');
            }
        } elseif ($alg === 'RS256') {
            $keys = $this->jwks((string) $endpoints['jwksUri']);
            $pem = null;
            $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
            foreach ($keys as $key) {
                if (!is_array($key) || ($key['kty'] ?? '') !== 'RSA' || !is_string($key['n'] ?? null) || !is_string($key['e'] ?? null)) {
                    continue;
                }
                if ($kid !== null && isset($key['kid']) && (string) $key['kid'] !== $kid) {
                    continue;
                }
                $pem = self::jwkToPem((string) $key['n'], (string) $key['e']);
                if ($pem !== null) {
                    break;
                }
            }
            if ($pem === null || openssl_verify($signed, $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
                throw HttpException::unauthorized('The ID token signature is invalid.', 'oidc_invalid_token');
            }
        } else {
            throw HttpException::unauthorized('The ID token signing algorithm is not supported.', 'oidc_invalid_token');
        }
        $expectedIssuer = rtrim((string) $config['issuer'], '/');
        $actualIssuer = rtrim((string) ($claims['iss'] ?? ''), '/');
        if ($expectedIssuer === '' || $actualIssuer !== $expectedIssuer) {
            throw HttpException::unauthorized('The ID token issuer is invalid.', 'oidc_invalid_token');
        }
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? array_map('strval', $aud) : (is_string($aud) ? [$aud] : []);
        if (!in_array((string) $config['clientId'], $audiences, true)) {
            throw HttpException::unauthorized('The ID token audience is invalid.', 'oidc_invalid_token');
        }
        $now = time();
        if (!isset($claims['exp']) || (int) $claims['exp'] < $now - 60) {
            throw HttpException::unauthorized('The ID token has expired.', 'oidc_invalid_token');
        }
        if (isset($claims['iat']) && (int) $claims['iat'] > $now + 120) {
            throw HttpException::unauthorized('The ID token issue time is invalid.', 'oidc_invalid_token');
        }
        if ($expectedNonce !== '' && !hash_equals($expectedNonce, (string) ($claims['nonce'] ?? ''))) {
            throw HttpException::unauthorized('The ID token nonce is invalid.', 'oidc_invalid_token');
        }
        if (($claims['email_verified'] ?? true) === false) {
            throw HttpException::forbidden('Your email address must be verified by the identity provider.', 'oidc_email_unverified');
        }
        return $claims;
    }

    /** @return array<int, array<string, mixed>> */
    private function jwks(string $url): array
    {
        $response = $this->transport->request('GET', $url, ['Accept: application/json']);
        $doc = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($doc) || !is_array($doc['keys'] ?? null)) {
            throw HttpException::unauthorized('The identity provider signing keys could not be loaded.', 'oidc_invalid_token');
        }
        return $doc['keys'];
    }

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
    private function mappedAssignments(array $config, array $groups, array $existing, array $previousMappedRoles = []): array
    {
        $mappings = is_array($config['roleMappings'] ?? null) ? $config['roleMappings'] : [];
        $mapped = [];
        foreach ($mappings as $group => $role) {
            foreach ($groups as $candidate) {
                if (strcasecmp((string) $group, $candidate) === 0 && is_string($role) && $role !== '') {
                    $mapped[$role] = true;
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
            $defaultRole = (string) ($config['defaultRole'] ?: Roles::SERVICE_REQUESTER);
            $assignment = new RoleAssignmentDTO(Roles::canonical($defaultRole), RoleAssignmentDTO::SCOPE_TENANT, null);
            $kept[$assignment->key()] = $assignment;
        }
        return array_values($kept);
    }

    private function configuredMappingRoles(array $config): array
    {
        $roles = [];
        foreach ((is_array($config['roleMappings'] ?? null) ? $config['roleMappings'] : []) as $role) {
            if (is_string($role) && $role !== '') {
                $roles[] = Roles::canonical($role);
            }
        }
        return array_values(array_unique($roles));
    }

    private function safeReturnTo(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, '#/') && !str_starts_with($value, '#/login')) {
            $value = substr($value, 1);
        }
        if ($value === '' || $value === '/') {
            return '/';
        }
        return str_starts_with($value, '/') && !str_starts_with($value, '//') && !str_starts_with($value, '/login') ? $value : '/';
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): string
    {
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    private static function jwkToPem(string $n, string $e): ?string
    {
        $modulus = self::base64UrlDecode($n);
        $exponent = self::base64UrlDecode($e);
        if ($modulus === '' || $exponent === '') {
            return null;
        }
        $intToDer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '') {
                $bytes = "\x00";
            }
            if ((ord($bytes[0]) & 0x80) === 0x80) {
                $bytes = "\x00" . $bytes;
            }
            return "\x02" . self::derLength(strlen($bytes)) . $bytes;
        };
        $rsaPublicKey = $intToDer($modulus) . $intToDer($exponent);
        $rsa = "\x30" . self::derLength(strlen($rsaPublicKey)) . $rsaPublicKey;
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . self::derLength(strlen($rsa) + 1) . "\x00" . $rsa;
        $spki = "\x30" . self::derLength(strlen($algId . $bitString)) . $algId . $bitString;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xff) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
