<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;

/**
 * Short-lived delegated app tokens for standalone apps consuming another
 * app's granted HTTP API on behalf of a signed-in user.
 *
 * Token format: ttapp_<base64url(payload)>.<base64url(HMAC-SHA256(payload))>
 * where the HMAC key is derived from the installation app secret. Tokens carry
 * caller app (iss), provider audience (aud), acting user (sub), tenant, a
 * granted scope subset, issue/expiry timestamps and jti. Provider APIs still
 * re-check the tenant's current grants and the acting user's permissions.
 */
final class AppTokenService
{
    public const PREFIX = 'ttapp_';

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PluginCatalog $catalog,
        private readonly AppGrantService $grants,
        private readonly WorkspacePluginService $plugins,
        private readonly int $ttlSeconds = 300,
        private readonly ?AppCredentialService $credentials = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?ProviderOperationRegistry $operations = null,
        private readonly ?FederationPeerService $peers = null,
    ) {
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    /**
     * Issue a delegated app token for the current authenticated actor.
     *
     * @param array<string, mixed> $input `{appId, providerApp, scopes?: string[]}`
     * @return array<string, mixed>
     */
    public function issue(AuthContextDTO $ctx, array $input, array $peerBinding = []): array
    {
        if ($ctx->isActorless() || $ctx->isAppToken() || ($this->authorization !== null && !$this->authorization->can($ctx, 'core_app_token', 'exchange', ['id' => 'exchange']))) {
            throw HttpException::forbidden('App tokens cannot be exchanged for another app token.', 'app_token_exchange_forbidden');
        }
        $appId = trim((string) ($input['appId'] ?? $input['app'] ?? ''));
        $providerAppId = trim((string) ($input['providerApp'] ?? $input['provider'] ?? ''));
        $errors = [];
        if ($appId === '' || $this->catalog->find($appId) === null) {
            $errors['appId'] = 'Select a valid app.';
        }
        if ($providerAppId === '' || $this->catalog->find($providerAppId) === null) {
            $errors['providerApp'] = 'Select a valid provider app.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $requestedByProvider = $this->grants->requestedGrantsByProvider($appId);
        if (!isset($requestedByProvider[$providerAppId])) {
            throw HttpException::validation(['providerApp' => 'This app does not request cross-app grants from the selected provider.']);
        }
        if (!$this->plugins->isEnabled($ctx->tenant->id, $appId)) {
            $label = (string) ($this->catalog->find($appId)['brand'] ?? $appId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if (!$this->plugins->isEnabled($ctx->tenant->id, $providerAppId)) {
            $label = (string) ($this->catalog->find($providerAppId)['brand'] ?? $providerAppId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        $effective = $this->grants->effectiveScopes($ctx->tenant->id, $appId, $providerAppId);
        $requestedGrantScopes = $this->grants->requestedScopes($appId, $providerAppId);
        if ($effective === [] && $requestedGrantScopes !== []) {
            $requestedForError = $input['scopes'] ?? null;
            $requestedForError = is_array($requestedForError) && $requestedForError !== []
                ? array_values(array_map('strval', $requestedForError))
                : $requestedGrantScopes;
            $label = (string) ($this->catalog->find($appId)['brand'] ?? $appId);
            throw new HttpException(403, 'app_grant_missing', sprintf(
                '%s is not granted any %s scopes for this tenant.',
                $label,
                $this->grants->providerLabel($providerAppId)
            ), ['app' => $appId, 'provider' => $providerAppId, 'missingScopes' => $requestedForError]);
        }
        $requestedScopes = $input['scopes'] ?? null;
        if ($requestedScopes !== null) {
            if (!is_array($requestedScopes)) {
                throw HttpException::validation(['scopes' => 'Scopes must be a list of granted scope identifiers.']);
            }
            $clean = [];
            foreach ($requestedScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '') {
                    throw HttpException::validation(['scopes' => 'Scopes must be non-empty strings.']);
                }
                $scope = trim($scope);
                if (!in_array($scope, $clean, true)) {
                    $clean[] = $scope;
                }
            }
            $missing = array_values(array_diff($clean, $effective));
            if ($missing !== []) {
                $label = (string) ($this->catalog->find($appId)['brand'] ?? $appId);
                throw new HttpException(403, 'app_grant_missing', sprintf(
                    '%s is not granted the %s scope%s %s for this tenant.',
                    $label,
                    $this->grants->providerLabel($providerAppId),
                    count($missing) === 1 ? '' : 's',
                    implode(', ', $missing)
                ), ['app' => $appId, 'provider' => $providerAppId, 'missingScopes' => $missing]);
            }
            $scopes = array_values(array_intersect($effective, $clean));
        } else {
            $scopes = $effective;
        }

        // Record the exchange as a scoped app call using the current grant check.
        $this->grants->authorize($ctx, $appId, $providerAppId, $scopes, 'app_token.exchange');

        $now = time();
        $expires = $now + $this->ttlSeconds;
        $jti = bin2hex(random_bytes(16));
        $claims = [
            'typ' => 'app',
            'iss' => $appId,
            'aud' => $providerAppId,
            'sub' => $ctx->user->id,
            'tenantId' => $ctx->tenant->id,
            'scopes' => array_values(array_map('strval', $scopes)),
            'iat' => $now,
            'exp' => $expires,
            'jti' => $jti,
        ];
        if ($ctx->tokenAbilities !== null) {
            $claims['userTokenAbilities'] = array_values(array_map('strval', $ctx->tokenAbilities));
            if ($ctx->tokenId !== null) {
                $claims['userTokenId'] = $ctx->tokenId;
            }
        }
        $peerId = trim((string) ($peerBinding['peerId'] ?? ''));
        $peerInstallId = trim((string) ($peerBinding['peerInstallId'] ?? ''));
        if ($peerId !== '' || $peerInstallId !== '') {
            if ($peerId === '' || $peerInstallId === '') {
                throw new HttpException(500, 'server_error', 'A peer binding requires both peer id and installation id.');
            }
            $claims['peerId'] = $peerId;
            $claims['peerInstallId'] = $peerInstallId;
        }
        $payloadB64 = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payloadB64, $this->signingKey(), true));
        $response = [
            'token' => self::PREFIX . $payloadB64 . '.' . $signature,
            'tokenType' => 'Bearer',
            'appId' => $appId,
            'providerApp' => $providerAppId,
            'scopes' => $claims['scopes'],
            'tenantId' => $ctx->tenant->id,
            'actor' => ['id' => $ctx->user->id, 'name' => $ctx->user->name],
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'expiresIn' => $this->ttlSeconds,
            'jti' => $jti,
        ];
        if ($peerId !== '' && $peerInstallId !== '') {
            $response['peerId'] = $peerId;
            $response['peerInstallId'] = $peerInstallId;
        }
        return $response;
    }

    /**
     * Issue a delegated app token from tenant client credentials plus a
     * dedicated API-only service account actor (client-credentials flow).
     *
     * @param array<string, mixed> $input `{clientId, clientSecret, scopes?}`
     * @return array<string, mixed>
     */
    public function issueClientCredentials(array $input): array
    {
        if ($this->credentials === null) {
            throw new HttpException(500, 'server_error', 'App client credentials are not configured.');
        }
        $clientId = trim((string) ($input['clientId'] ?? $input['client_id'] ?? ''));
        $clientSecret = trim((string) ($input['clientSecret'] ?? $input['client_secret'] ?? ''));
        $auth = $this->credentials->authenticate($clientId, $clientSecret);
        $tenantId = $auth['tenantId'];
        $credential = $auth['credential'];
        $user = $auth['user'];
        $actorless = AppCredentialService::isActorlessRow($credential);
        if (!$actorless && $user === null) {
            throw new HttpException(401, 'invalid_client', 'Invalid app client credentials.');
        }
        $appId = (string) ($credential['app'] ?? '');
        $providerAppId = (string) ($credential['provider'] ?? '');
        if (!$this->plugins->isEnabled($tenantId, $appId)) {
            $label = (string) ($this->catalog->find($appId)['brand'] ?? $appId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if (!$this->plugins->isEnabled($tenantId, $providerAppId)) {
            $label = (string) ($this->catalog->find($providerAppId)['brand'] ?? $providerAppId);
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        $effective = $this->grants->effectiveScopes($tenantId, $appId, $providerAppId);
        $credentialScopes = array_values(array_map('strval', is_array($credential['scopes'] ?? null) ? $credential['scopes'] : []));
        $allowed = array_values(array_intersect($effective, $credentialScopes));
        $requestedScopes = $input['scopes'] ?? null;
        $credentialId = (string) ($credential['id'] ?? '');
        $credentialVersion = (int) ($credential['tokenVersion'] ?? 1);
        $peer = $this->peers?->inboundPeerForCredential($tenantId, $credentialId);
        if ($peer !== null) {
            if (!$peer->active) {
                throw HttpException::forbidden('This connected installation peer is disabled.', 'peer_disabled');
            }
            if ($peer->callingApp !== $appId || $peer->providerApp !== $providerAppId) {
                throw HttpException::forbidden('The connected installation peer identity does not match this app credential.', 'peer_identity_mismatch');
            }
        }
        $allowedBeforePeer = $allowed;
        if ($peer !== null) {
            $allowed = array_values(array_intersect($allowed, $peer->allowedScopes));
            if ($allowed === []) {
                throw HttpException::forbidden('This connected installation peer has no allowed scopes for the app credential.', 'peer_scope_missing');
            }
        }
        $actorFields = $actorless
            ? ['actorType' => 'app', 'actorless' => true, 'actorName' => (string) ($credential['name'] ?? $appId)]
            : ['actorType' => 'service_principal', 'actorId' => $user->id, 'actorName' => $user->name];
        if ($peer !== null) {
            $actorFields['peerId'] = $peer->id;
            $actorFields['peerInstallId'] = $peer->installId;
        }
        if ($requestedScopes !== null) {
            if (!is_array($requestedScopes)) {
                throw HttpException::validation(['scopes' => 'Scopes must be a list of credential scope identifiers.']);
            }
            $clean = [];
            foreach ($requestedScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '') {
                    throw HttpException::validation(['scopes' => 'Scopes must be non-empty strings.']);
                }
                $scope = trim($scope);
                if (!in_array($scope, $clean, true)) {
                    $clean[] = $scope;
                }
            }
            $missing = array_values(array_diff($clean, $allowed));
            if ($missing !== []) {
                $missingPeer = $peer !== null ? array_values(array_intersect($missing, array_diff($allowedBeforePeer, $allowed))) : [];
                $code = $missingPeer !== [] ? 'peer_scope_missing' : 'app_grant_missing';
                $this->grants->recordAudit($tenantId, array_merge([
                    'type' => 'app_call',
                    'outcome' => 'denied',
                    'app' => $appId,
                    'provider' => $providerAppId,
                    'action' => 'app_token.client_credentials',
                    'scopes' => $clean,
                    'missingScopes' => $missingPeer !== [] ? $missingPeer : $missing,
                    'reason' => $code,
                    'credentialId' => $credentialId,
                    'at' => Dates::now(),
                ], $actorFields));
                if ($code === 'peer_scope_missing') {
                    throw new HttpException(403, 'peer_scope_missing', 'The requested scope(s) are not allowed by the connected installation peer relationship.', [
                        'app' => $appId,
                        'provider' => $providerAppId,
                        'peerId' => $peer?->id,
                        'missingScopes' => $missingPeer,
                    ]);
                }
                throw new HttpException(403, 'app_grant_missing', 'The requested scope(s) are not granted to this app credential.', [
                    'app' => $appId,
                    'provider' => $providerAppId,
                    'missingScopes' => $missing,
                ]);
            }
            $scopes = array_values(array_intersect($allowed, $clean));
        } else {
            $scopes = $allowed;
        }
        if ($actorless && !$this->catalog->allowsActorlessOperation($providerAppId, '*') && $this->catalog->actorlessOperations($providerAppId) === [] && !($this->operations?->hasActorlessOperations($providerAppId) ?? false)) {
            throw new HttpException(403, 'actorless_forbidden', 'Actorless provider credentials are not enabled for this provider app.');
        }
        $now = time();
        $expires = $now + $this->ttlSeconds;
        $jti = bin2hex(random_bytes(16));
        $claims = [
            'typ' => 'app',
            'iss' => $appId,
            'aud' => $providerAppId,
            'tenantId' => $tenantId,
            'scopes' => array_values(array_map('strval', $scopes)),
            'iat' => $now,
            'exp' => $expires,
            'jti' => $jti,
            'credId' => $credentialId,
            'credVersion' => $credentialVersion,
            'actorType' => $actorless ? 'app' : 'service_principal',
        ];
        if ($actorless) {
            $claims['actorless'] = true;
        } else {
            $claims['sub'] = $user->id;
        }
        if ($peer !== null) {
            $claims['peerId'] = $peer->id;
            $claims['peerInstallId'] = $peer->installId;
            if ($actorless) {
                $claims['actorName'] = (string) ($credential['name'] ?? $appId);
            }
        }
        $payloadB64 = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payloadB64, $this->signingKey(), true));
        $this->credentials->markUsed($tenantId, $credentialId);
        $this->grants->recordAudit($tenantId, array_merge([
            'type' => 'app_call',
            'outcome' => 'allowed',
            'app' => $appId,
            'provider' => $providerAppId,
            'action' => 'app_token.client_credentials',
            'scopes' => $claims['scopes'],
            'credentialId' => $credentialId,
            'clientId' => $credentialId,
            'at' => Dates::now(),
        ], $actorFields));
        $response = [
            'token' => self::PREFIX . $payloadB64 . '.' . $signature,
            'tokenType' => 'Bearer',
            'subjectType' => $actorless ? 'app' : 'service_principal',
            'actorType' => $actorless ? 'app' : 'service_principal',
            'appId' => $appId,
            'providerApp' => $providerAppId,
            'clientId' => $credentialId,
            'credentialId' => $credentialId,
            'scopes' => $claims['scopes'],
            'tenantId' => $tenantId,
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'expiresIn' => $this->ttlSeconds,
            'jti' => $jti,
        ];
        if ($peer !== null) {
            $response['peerId'] = $peer->id;
            $response['peerInstallId'] = $peer->installId;
        }
        if ($actorless) {
            $response['actorless'] = true;
            $response['actor'] = ['type' => 'app', 'app' => $appId, 'name' => (string) ($credential['name'] ?? $appId)];
        } else {
            $response['actor'] = ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
        }
        return $response;
    }

    /** @return array<string, mixed>|null verified claims or null when invalid/expired */
    public function verify(string $token): ?array
    {
        if (!str_starts_with($token, self::PREFIX)) {
            return null;
        }
        $rest = substr($token, strlen(self::PREFIX));
        if (substr_count($rest, '.') !== 1) {
            return null;
        }
        [$payloadB64, $signature] = explode('.', $rest, 2);
        if ($payloadB64 === '' || $signature === '') {
            return null;
        }
        $expected = self::base64UrlEncode(hash_hmac('sha256', $payloadB64, $this->signingKey(), true));
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $json = self::base64UrlDecode($payloadB64);
        if ($json === null) {
            return null;
        }
        try {
            $claims = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($claims) || ($claims['typ'] ?? null) !== 'app') {
            return null;
        }
        $actorless = ($claims['actorless'] ?? false) === true || ($claims['actorType'] ?? '') === 'app';
        $requiredKeys = $actorless ? ['iss', 'aud', 'tenantId', 'jti'] : ['iss', 'aud', 'sub', 'tenantId', 'jti'];
        foreach ($requiredKeys as $key) {
            if (!is_string($claims[$key] ?? null) || trim($claims[$key]) === '') {
                return null;
            }
        }
        if ($actorless && array_key_exists('sub', $claims) && $claims['sub'] !== null && $claims['sub'] !== '') {
            return null;
        }
        if (!is_array($claims['scopes'] ?? null) || !is_int($claims['iat'] ?? null) || !is_int($claims['exp'] ?? null)) {
            return null;
        }
        $now = time();
        if ($claims['exp'] <= $now || $claims['iat'] > $now + 60) {
            return null;
        }
        if ($actorless || array_key_exists('credId', $claims) || array_key_exists('credVersion', $claims)) {
            if (!is_string($claims['credId'] ?? null) || $claims['credId'] === '' || !is_int($claims['credVersion'] ?? null)) {
                return null;
            }
            if ($this->credentials === null) {
                return null;
            }
            $credential = $this->credentials->credentialForToken((string) $claims['tenantId'], $claims['credId'], $claims['credVersion']);
            if ($credential === null) {
                return null;
            }
            if (AppCredentialService::isActorlessRow($credential) !== $actorless) {
                return null;
            }
            if ((string) ($credential['app'] ?? '') !== (string) $claims['iss'] || (string) ($credential['provider'] ?? '') !== (string) $claims['aud']) {
                return null;
            }
        } elseif ($actorless) {
            return null;
        }
        if (array_key_exists('peerId', $claims) || array_key_exists('peerInstallId', $claims)) {
            if (!is_string($claims['peerId'] ?? null) || trim($claims['peerId']) === '' || !is_string($claims['peerInstallId'] ?? null) || trim($claims['peerInstallId']) === '') {
                return null;
            }
        }
        $scopes = [];
        foreach ($claims['scopes'] as $scope) {
            if (!is_string($scope) || trim($scope) === '') {
                return null;
            }
            $scopes[] = trim($scope);
        }
        $claims['scopes'] = array_values(array_unique($scopes));
        return $claims;
    }

    private function signingKey(): string
    {
        return hash('sha256', 'tiny-tickets-app-token|' . $this->users->appSecret(), true);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $padded = strtr($value, '-_', '+/');
        $padding = strlen($padded) % 4;
        if ($padding > 0) {
            $padded .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }
}
