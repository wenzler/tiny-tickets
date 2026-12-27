<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Sessionless standalone-app authentication: OIDC authorization-code + PKCE
 * mediated by Tiny Tickets' tenant IdP configuration, exchanged for one-time
 * app authorization codes and short-lived delegated app tokens with rotating
 * refresh tokens. Raw codes/refresh tokens are stored only as SHA-256 hashes;
 * access tokens keep the AppTokenService HMAC format and provider-dispatch
 * grant/scope checks.
 */
final class StandaloneAuthService
{
    public const CODE_PREFIX = 'ttsac_';
    public const REFRESH_PREFIX = 'ttsrt_';
    private const CODES_FILE = 'standalone_auth_codes.json';
    private const REFRESH_FILE = 'standalone_auth_refresh.json';
    private const MAX_REFRESH_PER_TENANT = 1000;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly AppTokenService $appTokens,
        private readonly WorkspacePluginService $plugins,
        private readonly PluginCatalog $catalog,
        private readonly AppGrantService $grants,
        private readonly StandaloneDeploymentService $deployments,
        private readonly OidcService $oidc,
        private readonly AuthService $auth,
        private readonly AuthSecurityService $security,
        private readonly int $refreshTtlSeconds = 28800,
        private readonly int $codeTtlSeconds = 120,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function start(TenantDTO $tenant, array $input, string $ip = ''): array
    {
        $this->assertWritable();
        $errors = [];
        $appId = trim((string) ($input['appId'] ?? $input['app'] ?? $input['client_id'] ?? ''));
        if ($appId === '' || $this->catalog->find($appId) === null) {
            $errors['appId'] = 'Select a valid standalone app.';
        }
        $redirectUri = trim((string) ($input['redirectUri'] ?? $input['redirect_uri'] ?? ''));
        $providerApp = trim((string) ($input['providerApp'] ?? $input['provider'] ?? 'tiny_tickets'));
        if ($providerApp === '') {
            $providerApp = 'tiny_tickets';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::validation(['appId' => 'Select a valid standalone app.']);
        }
        $contract = $this->deployments->deploymentContract($appId, $tenant);
        if (empty($contract['frontend']['standalone']['enabled'])) {
            throw new HttpException(409, 'standalone_not_enabled', 'Standalone deployment is not enabled for this app.', ['appId' => $appId]);
        }
        if (!$this->plugins->isEnabled($tenant->id, $appId)) {
            $label = (string) ($app['label'] ?? $app['brand'] ?? $appId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if ($providerApp !== $appId && !$this->plugins->isEnabled($tenant->id, $providerApp)) {
            $label = (string) ($this->catalog->find($providerApp)['label'] ?? $providerApp);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        $redirectUri = $this->deployments->assertRedirectUri($appId, $redirectUri);
        $challengeMethod = strtoupper(trim((string) ($input['codeChallengeMethod'] ?? $input['code_challenge_method'] ?? 'S256')));
        if ($challengeMethod !== 'S256') {
            $errors['codeChallengeMethod'] = 'Standalone login requires PKCE S256.';
        }
        $codeChallenge = trim((string) ($input['codeChallenge'] ?? $input['code_challenge'] ?? ''));
        if ($codeChallenge === '' || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $codeChallenge) !== 1) {
            $errors['codeChallenge'] = 'Provide a valid PKCE S256 code challenge.';
        }
        $appState = trim((string) ($input['state'] ?? ''));
        if (strlen($appState) > 500 || preg_match('/[\x00-\x1f\x7f]/', $appState) === 1) {
            $errors['state'] = 'State must be a safe string up to 500 characters.';
        }
        $requestedByProvider = $this->grants->requestedGrantsByProvider($appId);
        if (!isset($requestedByProvider[$providerApp])) {
            $errors['providerApp'] = 'This app does not request cross-app grants from the selected provider.';
        }
        $requestedScopes = $requestedByProvider[$providerApp] ?? [];
        $scopes = null;
        if (array_key_exists('scopes', $input) && $input['scopes'] !== null && $input['scopes'] !== '') {
            $rawScopes = $input['scopes'];
            if (is_string($rawScopes)) {
                $rawScopes = array_values(array_filter(array_map('trim', explode(',', $rawScopes)), static fn (string $scope): bool => $scope !== ''));
            }
            if (!is_array($rawScopes)) {
                $errors['scopes'] = 'Scopes must be a list of requested scope identifiers.';
            } else {
                $clean = [];
                foreach ($rawScopes as $scope) {
                    if (!is_string($scope) || trim($scope) === '' || strlen(trim($scope)) > 120) {
                        $errors['scopes'] = 'Scopes must be non-empty scope identifiers.';
                        break;
                    }
                    $scope = trim($scope);
                    if (!in_array($scope, $requestedScopes, true)) {
                        $errors['scopes'] = 'This app does not request scope ' . $scope . ' from ' . $providerApp . '.';
                        break;
                    }
                    if (!in_array($scope, $clean, true)) {
                        $clean[] = $scope;
                    }
                }
                $scopes = $clean;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!$this->security->publicOidc($tenant->id)['enabled']) {
            throw HttpException::conflict('Single sign-on is not enabled for this tenant.', 'oidc_not_configured');
        }
        $started = $this->oidc->start($tenant, '/', $ip, [
            'flow' => 'standalone',
            'appId' => $appId,
            'providerApp' => $providerApp,
            'appRedirectUri' => $redirectUri,
            'appState' => $appState,
            'codeChallenge' => $codeChallenge,
            'appScopes' => $scopes,
        ]);
        $this->security->recordEvent($tenant->id, null, 'standalone_auth_start', 'success', [
            'appId' => $appId,
            'providerApp' => $providerApp,
            'redirectUri' => $redirectUri,
        ], null, $ip);
        return [
            'authorizeUrl' => $started['authorizeUrl'],
            'state' => $started['state'],
            'appId' => $appId,
            'providerApp' => $providerApp,
            'redirectUri' => $redirectUri,
            'codeChallengeMethod' => 'S256',
            'scopes' => $scopes ?? $requestedScopes,
            'expiresIn' => 600,
        ];
    }

    /** Convert a completed OIDC callback into a one-time standalone app authorization code redirect. */
    public function completeOidcLogin(array $oidcResult, string $ip = ''): array
    {
        $this->assertWritable();
        $tenantId = (string) ($oidcResult['tenantId'] ?? '');
        $appId = (string) ($oidcResult['appId'] ?? '');
        $redirectUri = (string) ($oidcResult['appRedirectUri'] ?? '');
        $codeChallenge = (string) ($oidcResult['codeChallenge'] ?? '');
        $user = $oidcResult['user'] ?? null;
        if ($tenantId === '' || $appId === '' || $redirectUri === '' || $codeChallenge === '' || !is_object($user) || !isset($user->id)) {
            throw HttpException::unauthorized('The standalone authorization response is incomplete.', 'invalid_grant');
        }
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw HttpException::unauthorized('The single sign-on tenant no longer exists.', 'oidc_invalid_state');
        }
        $contract = $this->deployments->deploymentContract($appId, $tenant);
        if (empty($contract['frontend']['standalone']['enabled'])) {
            throw new HttpException(409, 'standalone_not_enabled', 'Standalone deployment is not enabled for this app.', ['appId' => $appId]);
        }
        if (!$this->plugins->isEnabled($tenantId, $appId)) {
            $label = (string) ($this->catalog->find($appId)['label'] ?? $appId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        $redirectUri = $this->deployments->assertRedirectUri($appId, $redirectUri);
        $providerApp = (string) ($oidcResult['providerApp'] ?? 'tiny_tickets');
        $requestedScopes = $oidcResult['appScopes'] ?? null;
        if ($requestedScopes !== null && !is_array($requestedScopes)) {
            $requestedScopes = null;
        }
        $rawCode = self::CODE_PREFIX . bin2hex(random_bytes(24));
        $now = Dates::now();
        $nowTs = time();
        $record = [
            'id' => Ids::new('srac'),
            'codeHash' => hash('sha256', $rawCode),
            'tenantId' => $tenantId,
            'userId' => (string) $user->id,
            'appId' => $appId,
            'providerApp' => $providerApp,
            'redirectUri' => $redirectUri,
            'codeChallenge' => $codeChallenge,
            'scopes' => $requestedScopes,
            'createdAt' => $now,
            'createdTs' => $nowTs,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $nowTs + $this->codeTtlSeconds),
            'expiresTs' => $nowTs + $this->codeTtlSeconds,
            'usedAt' => null,
        ];
        $this->store->mutateTenant($tenantId, self::CODES_FILE, static function (array &$doc) use ($record, $nowTs): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items = array_values(array_filter($items, static function ($item) use ($nowTs): bool {
                return is_array($item) && (
                    empty($item['usedAt']) && (int) ($item['expiresTs'] ?? 0) >= $nowTs
                );
            }));
            $items[] = $record;
            if (count($items) > 500) {
                $items = array_slice($items, -500);
            }
            $doc['items'] = $items;
        }, ['version' => 1, 'items' => []]);
        $this->security->recordEvent($tenantId, (string) $user->id, 'standalone_code_issued', 'success', [
            'appId' => $appId,
            'providerApp' => $providerApp,
        ], (string) ($user->email ?? ''), $ip);
        $appState = (string) ($oidcResult['appState'] ?? '');
        $query = ['code' => $rawCode];
        if ($appState !== '') {
            $query['state'] = $appState;
        }
        $separator = str_contains($redirectUri, '?') ? '&' : '?';
        $redirectUrl = $redirectUri . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return [
            'redirectUrl' => $redirectUrl,
            'appId' => $appId,
            'providerApp' => $providerApp,
            'codeTtlSeconds' => $this->codeTtlSeconds,
        ];
    }

    /** Exchange a one-time standalone authorization code + PKCE verifier for delegated tokens. */
    public function exchange(array $input, string $ip = ''): array
    {
        $this->assertWritable();
        $code = trim((string) ($input['code'] ?? ''));
        $verifier = trim((string) ($input['codeVerifier'] ?? $input['code_verifier'] ?? ''));
        $appId = trim((string) ($input['appId'] ?? $input['client_id'] ?? ''));
        $redirectUri = trim((string) ($input['redirectUri'] ?? $input['redirect_uri'] ?? ''));
        $errors = [];
        if ($code === '' || strlen($code) > 300) {
            $errors['code'] = 'Provide the standalone authorization code.';
        }
        if ($verifier === '' || strlen($verifier) > 300) {
            $errors['codeVerifier'] = 'Provide the PKCE code verifier.';
        }
        if ($appId === '') {
            $errors['appId'] = 'Provide the standalone app id.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $hash = hash('sha256', $code);
        $found = $this->findRefreshable($hash, self::CODES_FILE);
        if ($found === null) {
            $this->security->recordEvent(null, null, 'standalone_token_exchange', 'failed', ['reason' => 'code_invalid', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'standalone_code_invalid', 'The standalone authorization code is invalid or has already been used.', ['reason' => 'code_invalid']);
        }
        [$tenantId, $record] = $found;
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new HttpException(401, 'standalone_code_invalid', 'The standalone authorization code is invalid or has already been used.', ['reason' => 'tenant_missing']);
        }
        if ((int) ($record['expiresTs'] ?? 0) < time()) {
            $this->security->recordEvent($tenantId, (string) ($record['userId'] ?? ''), 'standalone_token_exchange', 'failed', ['reason' => 'code_expired', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'standalone_code_expired', 'The standalone authorization code has expired.', ['reason' => 'code_expired']);
        }
        if (!hash_equals((string) ($record['appId'] ?? ''), $appId)) {
            $this->security->recordEvent($tenantId, (string) ($record['userId'] ?? ''), 'standalone_token_exchange', 'failed', ['reason' => 'app_mismatch', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'standalone_code_invalid', 'The standalone authorization code does not belong to this app.', ['reason' => 'app_mismatch']);
        }
        $registeredRedirect = (string) ($record['redirectUri'] ?? '');
        if ($redirectUri !== '' && !hash_equals($registeredRedirect, $redirectUri)) {
            throw new HttpException(401, 'standalone_code_invalid', 'The redirect URI does not match the authorization request.', ['reason' => 'redirect_uri_mismatch']);
        }
        $expectedChallenge = (string) ($record['codeChallenge'] ?? '');
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if ($expectedChallenge === '' || !hash_equals($expectedChallenge, $computed)) {
            $this->security->recordEvent($tenantId, (string) ($record['userId'] ?? ''), 'standalone_token_exchange', 'failed', ['reason' => 'pkce_failed', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'pkce_verification_failed', 'The PKCE code verifier does not match the authorization request.', ['reason' => 'pkce_failed']);
        }
        // Atomically mark the code used before issuing tokens so replay is impossible.
        $consumed = false;
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::CODES_FILE, static function (array &$doc) use ($hash, $now, &$consumed): void {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && hash_equals((string) ($item['codeHash'] ?? ''), $hash)) {
                    if (!empty($item['usedAt']) || (int) ($item['expiresTs'] ?? 0) < time()) {
                        return;
                    }
                    $doc['items'][$index]['usedAt'] = $now;
                    $consumed = true;
                    return;
                }
            }
        }, ['version' => 1, 'items' => []]);
        if (!$consumed) {
            throw new HttpException(401, 'standalone_code_invalid', 'The standalone authorization code is invalid or has already been used.', ['reason' => 'code_used']);
        }
        $user = $this->users->findById((string) ($record['userId'] ?? ''));
        if ($user === null || !$user->active || $user->apiOnly || $user->accountType === 'service') {
            $this->security->recordEvent($tenantId, (string) ($record['userId'] ?? ''), 'standalone_token_exchange', 'failed', ['reason' => 'user_inactive', 'appId' => $appId], null, $ip);
            throw new HttpException(401, 'standalone_code_invalid', 'The acting account is no longer active.', ['reason' => 'user_inactive']);
        }
        $ctx = $this->auth->contextForUser($user, $tenantId);
        if ($ctx->tenant->id !== $tenantId) {
            throw new HttpException(401, 'standalone_code_invalid', 'The acting account does not belong to the authorization tenant.', ['reason' => 'tenant_mismatch']);
        }
        $issueInput = [
            'appId' => $appId,
            'providerApp' => (string) ($record['providerApp'] ?? 'tiny_tickets'),
        ];
        if (is_array($record['scopes'] ?? null)) {
            $issueInput['scopes'] = array_values(array_map('strval', $record['scopes']));
        }
        $issued = $this->appTokens->issue($ctx, $issueInput);
        $refresh = $this->issueRefreshToken($tenantId, $user->id, $appId, (string) $issueInput['providerApp'], $issued['scopes'] ?? [], $ip);
        $result = $issued + $refresh + [
            'standalone' => [
                'appId' => $appId,
                'providerApp' => (string) $issueInput['providerApp'],
                'tenantId' => $tenantId,
                'tenantSlug' => $tenant->slug,
                'authMethod' => 'oidc_pkce',
                'sessionless' => true,
            ],
        ];
        $this->security->recordEvent($tenantId, $user->id, 'standalone_token_exchange', 'success', [
            'appId' => $appId,
            'providerApp' => (string) $issueInput['providerApp'],
            'scopes' => array_values(array_map('strval', $issued['scopes'] ?? [])),
        ], $user->email, $ip);
        return $result;
    }

    /** Rotate a refresh token into a fresh delegated access token + refresh token. */
    public function refresh(array $input, string $ip = ''): array
    {
        $this->assertWritable();
        $raw = trim((string) ($input['refreshToken'] ?? $input['refresh_token'] ?? ''));
        if ($raw === '' || strlen($raw) > 300) {
            throw HttpException::validation(['refreshToken' => 'Provide the standalone refresh token.']);
        }
        $hash = hash('sha256', $raw);
        $found = $this->findRefreshable($hash, self::REFRESH_FILE);
        if ($found === null) {
            throw new HttpException(401, 'refresh_token_invalid', 'The refresh token is invalid.', ['reason' => 'invalid']);
        }
        [$tenantId, $record] = $found;
        if (!empty($record['revokedAt'])) {
            $reason = (string) ($record['revokedReason'] ?? 'revoked');
            $code = $reason === 'rotated' ? 'refresh_token_invalid' : 'refresh_token_revoked';
            throw new HttpException(401, $code, 'The refresh token has been revoked.', ['reason' => $reason]);
        }
        if ((int) ($record['expiresTs'] ?? 0) < time()) {
            throw new HttpException(401, 'refresh_token_expired', 'The refresh token has expired.', ['reason' => 'expired']);
        }
        $appId = (string) ($record['appId'] ?? '');
        $providerApp = (string) ($record['providerApp'] ?? 'tiny_tickets');
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new HttpException(401, 'refresh_token_invalid', 'The refresh token is invalid.', ['reason' => 'tenant_missing']);
        }
        $user = $this->users->findById((string) ($record['userId'] ?? ''));
        if ($user === null || !$user->active || $user->apiOnly || $user->accountType === 'service') {
            throw new HttpException(401, 'refresh_token_invalid', 'The acting account is no longer active.', ['reason' => 'user_inactive']);
        }
        $ctx = $this->auth->contextForUser($user, $tenantId);
        if ($ctx->tenant->id !== $tenantId) {
            throw new HttpException(401, 'refresh_token_invalid', 'The acting account does not belong to the authorization tenant.', ['reason' => 'tenant_mismatch']);
        }
        // Single-use rotation: atomically revoke the presented token first.
        $rotated = false;
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::REFRESH_FILE, static function (array &$doc) use ($hash, $now, &$rotated): void {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && hash_equals((string) ($item['tokenHash'] ?? ''), $hash)) {
                    if (!empty($item['revokedAt'])) {
                        return;
                    }
                    $doc['items'][$index]['revokedAt'] = $now;
                    $doc['items'][$index]['revokedReason'] = 'rotated';
                    $rotated = true;
                    return;
                }
            }
        }, ['version' => 1, 'items' => []]);
        if (!$rotated) {
            throw new HttpException(401, 'refresh_token_invalid', 'The refresh token is invalid.', ['reason' => 'already_rotated']);
        }
        $issueInput = ['appId' => $appId, 'providerApp' => $providerApp];
        if (is_array($record['scopes'] ?? null)) {
            $issueInput['scopes'] = array_values(array_map('strval', $record['scopes']));
        }
        $issued = $this->appTokens->issue($ctx, $issueInput);
        $refresh = $this->issueRefreshToken($tenantId, $user->id, $appId, $providerApp, $issued['scopes'] ?? [], $ip);
        $result = $issued + $refresh + [
            'standalone' => [
                'appId' => $appId,
                'providerApp' => $providerApp,
                'tenantId' => $tenantId,
                'tenantSlug' => $tenant->slug,
                'authMethod' => 'oidc_pkce',
                'sessionless' => true,
            ],
        ];
        $this->security->recordEvent($tenantId, $user->id, 'standalone_token_refresh', 'success', [
            'appId' => $appId,
            'providerApp' => $providerApp,
            'scopes' => array_values(array_map('strval', $issued['scopes'] ?? [])),
        ], $user->email, $ip);
        return $result;
    }

    /** Revoke a refresh token (idempotent; access tokens are short-lived and expire naturally). */
    public function revoke(array $input, string $ip = ''): array
    {
        $this->assertWritable();
        $raw = trim((string) ($input['refreshToken'] ?? $input['refresh_token'] ?? ''));
        if ($raw === '' || strlen($raw) > 300) {
            throw HttpException::validation(['refreshToken' => 'Provide the standalone refresh token.']);
        }
        $hash = hash('sha256', $raw);
        $found = $this->findRefreshable($hash, self::REFRESH_FILE);
        if ($found === null) {
            return ['revoked' => false];
        }
        [$tenantId, $record] = $found;
        $now = Dates::now();
        $revoked = false;
        $this->store->mutateTenant($tenantId, self::REFRESH_FILE, static function (array &$doc) use ($hash, $now, &$revoked): void {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && hash_equals((string) ($item['tokenHash'] ?? ''), $hash)) {
                    if (empty($item['revokedAt'])) {
                        $doc['items'][$index]['revokedAt'] = $now;
                        $doc['items'][$index]['revokedReason'] = 'logout';
                        $revoked = true;
                    }
                    return;
                }
            }
        }, ['version' => 1, 'items' => []]);
        if ($revoked) {
            $this->security->recordEvent($tenantId, (string) ($record['userId'] ?? ''), 'standalone_token_revoked', 'success', [
                'appId' => (string) ($record['appId'] ?? ''),
                'providerApp' => (string) ($record['providerApp'] ?? ''),
            ], null, $ip);
        }
        return ['revoked' => $revoked];
    }

    /** @return array<string, mixed> */
    private function issueRefreshToken(string $tenantId, string $userId, string $appId, string $providerApp, array $scopes, string $ip): array
    {
        $raw = self::REFRESH_PREFIX . bin2hex(random_bytes(32));
        $nowTs = time();
        $expiresTs = $nowTs + $this->refreshTtlSeconds;
        $now = Dates::now();
        $record = [
            'id' => Ids::new('srrt'),
            'tokenHash' => hash('sha256', $raw),
            'tenantId' => $tenantId,
            'userId' => $userId,
            'appId' => $appId,
            'providerApp' => $providerApp,
            'scopes' => array_values(array_map('strval', $scopes)),
            'createdAt' => $now,
            'createdTs' => $nowTs,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expiresTs),
            'expiresTs' => $expiresTs,
            'revokedAt' => null,
            'revokedReason' => null,
        ];
        $this->store->mutateTenant($tenantId, self::REFRESH_FILE, static function (array &$doc) use ($record, $nowTs): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items[] = $record;
            $items = array_values(array_filter($items, static function ($item) use ($nowTs): bool {
                return is_array($item) && (
                    (int) ($item['expiresTs'] ?? 0) >= $nowTs
                    || (empty($item['revokedAt']) === false && strtotime((string) ($item['revokedAt'] ?? '')) > $nowTs - 86400 * 30)
                );
            }));
            if (count($items) > self::MAX_REFRESH_PER_TENANT) {
                $items = array_slice($items, -self::MAX_REFRESH_PER_TENANT);
            }
            $doc['items'] = $items;
        }, ['version' => 1, 'items' => []]);
        return [
            'refreshToken' => $raw,
            'refreshTokenType' => 'standalone_refresh',
            'refreshTokenId' => (string) $record['id'],
            'refreshExpiresAt' => $record['expiresAt'],
            'refreshExpiresIn' => $this->refreshTtlSeconds,
        ];
    }

    /** @return array{0:string,1:array<string,mixed>}|null */
    private function findRefreshable(string $hash, string $file): ?array
    {
        foreach ($this->tenants->all() as $tenant) {
            $doc = $this->store->readTenant($tenant->id, $file, ['version' => 1, 'items' => []]);
            foreach (($doc['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $candidate = $file === self::CODES_FILE ? ($item['codeHash'] ?? '') : ($item['tokenHash'] ?? '');
                if (is_string($candidate) && $candidate !== '' && hash_equals($candidate, $hash)) {
                    return [$tenant->id, $item];
                }
            }
        }
        return null;
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only. Standalone token issuance and revocation are disabled.');
        }
    }
}
