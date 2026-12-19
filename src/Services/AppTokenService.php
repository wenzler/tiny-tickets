<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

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
    public function issue(AuthContextDTO $ctx, array $input): array
    {
        if ($ctx->isAppToken()) {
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
        $payloadB64 = self::base64UrlEncode(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $payloadB64, $this->signingKey(), true));
        return [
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
        foreach (['iss', 'aud', 'sub', 'tenantId', 'jti'] as $key) {
            if (!is_string($claims[$key] ?? null) || trim($claims[$key]) === '') {
                return null;
            }
        }
        if (!is_array($claims['scopes'] ?? null) || !is_int($claims['iat'] ?? null) || !is_int($claims['exp'] ?? null)) {
            return null;
        }
        $now = time();
        if ($claims['exp'] <= $now || $claims['iat'] > $now + 60) {
            return null;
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
