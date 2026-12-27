<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\ProviderApiContract;

/**
 * Standalone/remote app deployment metadata and origin policy.
 *
 * Standalone app deployments use their own origin (or a same-origin reverse
 * proxy path) and authenticate with OIDC authorization-code + PKCE, exchanging
 * a one-time code for short-lived delegated provider tokens. No local PHP
 * session cookie is used across origins and no global runtime app directory or
 * iframe shell is introduced. The manifest in config/plugins.json remains the
 * single deployment contract.
 */
final class StandaloneDeploymentService
{
    public function __construct(
        private readonly PluginCatalog $catalog,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthSecurityService $security,
        private readonly ProviderOperationRegistry $operations,
        private readonly AppGrantService $grants,
        private readonly string $baseUrl,
        private readonly array $federationConfig = [],
        private readonly int $accessTokenTtl = 300,
        private readonly int $refreshTokenTtl = 28800,
        private readonly int $codeTtl = 120,
    ) {
    }

    /** @return array<string, mixed> */
    public function deploymentContract(string $appId, ?TenantDTO $tenant = null): array
    {
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::notFound('App not found.', 'app_not_found');
        }
        $frontend = is_array($app['frontend'] ?? null) ? $app['frontend'] : [];
        $standalone = is_array($frontend['standalone'] ?? null) ? $frontend['standalone'] : [];
        if ($standalone === []) {
            $standalone = [
                'enabled' => true,
                'mode' => (string) ($frontend['mode'] ?? 'bundled'),
                'origin' => '',
                'allowedOrigins' => [],
                'redirectUris' => [],
                'entry' => '/' . trim((string) ($frontend['mount'] ?? ('/apps/' . $appId)), '/') . '/',
                'assetBase' => '/' . trim((string) ($frontend['mount'] ?? ('/apps/' . $appId)), '/') . '/assets',
                'apiBase' => '/api',
                'cacheBusting' => 'content-hash',
                'locales' => ['en', 'de', 'ru'],
                'auth' => [
                    'flow' => 'oidc_pkce',
                    'codeChallengeMethod' => 'S256',
                    'delegatedTokenAudience' => 'tiny_tickets',
                    'refresh' => true,
                    'sessionless' => true,
                ],
                'csp' => [
                    'connectSrc' => [],
                    'frameAncestors' => ["'none'"],
                    'scriptSrc' => ["'self'"],
                    'styleSrc' => ["'self'", "'unsafe-inline'"],
                    'baseUri' => ["'self'"],
                    'formAction' => ["'self'"],
                ],
                'build' => ['command' => '', 'outputDir' => 'dist'],
            ];
        }
        $apiOrigin = $this->apiOrigin();
        $connectSrc = array_values($standalone['csp']['connectSrc'] ?? []);
        if ($apiOrigin !== '' && !in_array($apiOrigin, $connectSrc, true)) {
            $connectSrc[] = $apiOrigin;
        }
        if (!in_array("'self'", $connectSrc, true)) {
            array_unshift($connectSrc, "'self'");
        }
        $standalone['csp']['connectSrc'] = array_values($connectSrc);
        $contractConfig = ProviderApiContract::fromConfig(['federation' => $this->federationConfig]);
        $enabled = $tenant !== null ? $this->plugins->isEnabled($tenant->id, $appId) : true;
        $componentVersion = (string) ($app['version'] ?? '1.0.0');
        $cacheKey = substr(hash('sha256', implode('|', [
            $appId,
            $componentVersion,
            (string) ($standalone['entry'] ?? ''),
            (string) ($standalone['assetBase'] ?? ''),
            (string) ($standalone['cacheBusting'] ?? ''),
            implode(',', $standalone['locales'] ?? []),
        ])), 0, 16);

        return [
            'contractVersion' => 1,
            'app' => [
                'id' => (string) $app['id'],
                'kind' => (string) ($app['kind'] ?? 'app'),
                'label' => (string) ($app['label'] ?? $app['brand'] ?? $app['id']),
                'brand' => (string) ($app['brand'] ?? $app['label'] ?? $app['id']),
                'version' => $componentVersion,
                'description' => (string) ($app['description'] ?? ''),
            ],
            'enabled' => $enabled,
            'frontend' => [
                'mode' => (string) ($frontend['mode'] ?? 'bundled'),
                'mount' => (string) ($frontend['mount'] ?? ('/apps/' . $appId)),
                'standalone' => $standalone,
            ],
            'entryUrl' => (string) ($standalone['entry'] ?? '/'),
            'assetBase' => (string) ($standalone['assetBase'] ?? ''),
            'apiBase' => (string) ($standalone['apiBase'] ?? '/api'),
            'cacheKey' => $cacheKey,
            'cacheBusting' => (string) ($standalone['cacheBusting'] ?? 'content-hash'),
            'locales' => array_values($standalone['locales'] ?? ['en', 'de', 'ru']),
            'csp' => $standalone['csp'],
            'build' => $standalone['build'] ?? ['command' => '', 'outputDir' => 'dist'],
            'apiOrigin' => $apiOrigin,
            'providerApi' => [
                'version' => $contractConfig['apiVersion'],
                'supportedVersions' => $contractConfig['supportedVersions'],
                'mediaType' => $contractConfig['mediaType'],
                'versionHeader' => $contractConfig['apiVersionHeader'],
                'baseUrl' => rtrim($this->baseUrl, '/'),
                'pathTemplate' => '/api/provider/{version}/{provider}/{operation}',
                'handshakePathTemplate' => '/api/provider/{version}/{provider}/handshake',
                'legacyPaths' => $contractConfig['legacyPaths'],
                'errorEnvelope' => ['error' => ['code' => 'string', 'message' => 'string', 'details' => 'object']],
            ],
            'auth' => $this->authContract($appId, $standalone, $tenant),
            'providers' => $this->providerTargets($appId),
        ];
    }

    /** Public bootstrap payload for a standalone app (tenant-aware, no secrets). */
    public function bootstrap(TenantDTO $tenant, string $appId): array
    {
        $contract = $this->deploymentContract($appId, $tenant);
        $contract['bootstrap'] = [
            'schemaVersion' => 1,
            'generatedAt' => Dates::now(),
            'serverTime' => Dates::now(),
            'healthUrl' => $this->absoluteApiPath('/api/standalone/apps/' . rawurlencode($appId) . '/health', $tenant),
            'bootstrapUrl' => $this->absoluteApiPath('/api/standalone/apps/' . rawurlencode($appId) . '/bootstrap', $tenant),
            'tenantQueryParameter' => 'tenant',
        ];
        $contract['tenant'] = [
            'id' => $tenant->id,
            'slug' => $tenant->slug,
            'name' => $tenant->name,
            'brandColor' => $tenant->brandColor,
            'logoUrl' => $tenant->logoUrl,
            'loginMessage' => $tenant->loginMessage,
            'domains' => array_values($tenant->domains),
            'oidc' => $this->security->publicOidc($tenant->id),
        ];
        $contract['health'] = $this->health($tenant, $appId);
        return $contract;
    }

    /** Public enablement/health contract for a standalone app deployment. */
    public function health(TenantDTO $tenant, string $appId): array
    {
        $contract = $this->deploymentContract($appId, $tenant);
        $standalone = $contract['frontend']['standalone'];
        $enabled = (bool) $contract['enabled'];
        $standaloneEnabled = (bool) ($standalone['enabled'] ?? true);
        $status = !$enabled || !$standaloneEnabled
            ? 'disabled'
            : (($contract['frontend']['mode'] === 'remote' && trim((string) ($standalone['origin'] ?? '')) === '') ? 'action_required' : 'ok');
        return [
            'appId' => $appId,
            'status' => $status,
            'enabled' => $enabled,
            'standaloneEnabled' => $standaloneEnabled,
            'mode' => (string) $contract['frontend']['mode'],
            'origin' => (string) ($standalone['origin'] ?? ''),
            'entryUrl' => (string) $contract['entryUrl'],
            'apiVersion' => (string) $contract['providerApi']['version'],
            'cacheKey' => (string) $contract['cacheKey'],
            'tenant' => ['id' => $tenant->id, 'slug' => $tenant->slug],
            'checkedAt' => Dates::now(),
        ];
    }

    /** @return array<int, array<string, mixed>> normalized standalone app deployment summaries for admin UI/payloads */
    public function overviewForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->catalog->all() as $app) {
            $appId = (string) ($app['id'] ?? '');
            if ($appId === '') {
                continue;
            }
            $frontend = is_array($app['frontend'] ?? null) ? $app['frontend'] : [];
            $standalone = is_array($frontend['standalone'] ?? null) ? $frontend['standalone'] : [];
            $enabled = $this->plugins->isEnabled($tenantId, $appId);
            $standaloneEnabled = (bool) ($standalone['enabled'] ?? true);
            $base = rtrim($this->baseUrl, '/');
            $out[] = [
                'appId' => $appId,
                'label' => (string) ($app['label'] ?? $app['brand'] ?? $appId),
                'enabled' => $enabled,
                'standaloneEnabled' => $standaloneEnabled,
                'status' => (!$enabled || !$standaloneEnabled) ? 'disabled' : (($frontend['mode'] ?? 'bundled') === 'remote' && trim((string) ($standalone['origin'] ?? '')) === '' ? 'action_required' : 'ok'),
                'mode' => (string) ($frontend['mode'] ?? 'bundled'),
                'mount' => (string) ($frontend['mount'] ?? ('/apps/' . $appId)),
                'origin' => (string) ($standalone['origin'] ?? ''),
                'entry' => (string) ($standalone['entry'] ?? ''),
                'assetBase' => (string) ($standalone['assetBase'] ?? ''),
                'allowedOrigins' => array_values($standalone['allowedOrigins'] ?? []),
                'redirectUris' => array_values($standalone['redirectUris'] ?? []),
                'apiBase' => (string) ($standalone['apiBase'] ?? '/api'),
                'cacheBusting' => (string) ($standalone['cacheBusting'] ?? 'content-hash'),
                'locales' => array_values($standalone['locales'] ?? []),
                'bootstrapUrl' => $base . '/api/standalone/apps/' . rawurlencode($appId) . '/bootstrap',
                'healthUrl' => $base . '/api/standalone/apps/' . rawurlencode($appId) . '/health',
            ];
        }
        return $out;
    }

    /** @return string[] */
    public function allowedOrigins(): array
    {
        $out = [];
        foreach ($this->catalog->all() as $app) {
            $frontend = is_array($app['frontend'] ?? null) ? $app['frontend'] : [];
            $standalone = is_array($frontend['standalone'] ?? null) ? $frontend['standalone'] : [];
            if (empty($standalone['enabled'])) {
                continue;
            }
            foreach (is_array($standalone['allowedOrigins'] ?? null) ? $standalone['allowedOrigins'] : [] as $origin) {
                $origin = strtolower(trim((string) $origin));
                if ($origin !== '' && !in_array($origin, $out, true)) {
                    $out[] = $origin;
                }
            }
        }
        return $out;
    }

    /** @return string[] */
    public function allowedRedirectUris(string $appId): array
    {
        $app = $this->catalog->find($appId);
        if ($app === null) {
            return [];
        }
        $standalone = is_array($app['frontend']['standalone'] ?? null) ? $app['frontend']['standalone'] : [];
        return array_values(array_map('strval', is_array($standalone['redirectUris'] ?? null) ? $standalone['redirectUris'] : []));
    }

    public function assertRedirectUri(string $appId, string $redirectUri): string
    {
        $redirectUri = trim($redirectUri);
        if ($redirectUri === '') {
            throw HttpException::validation(['redirectUri' => 'Enter the registered standalone app redirect URI.']);
        }
        $allowed = $this->allowedRedirectUris($appId);
        if ($allowed === [] || !in_array($redirectUri, $allowed, true)) {
            throw new HttpException(400, 'redirect_uri_not_allowed', 'The redirect URI is not registered for this standalone app.', [
                'appId' => $appId,
                'redirectUri' => $redirectUri,
            ]);
        }
        return $redirectUri;
    }

    public function isCrossOriginPathAllowed(string $path): bool
    {
        $path = '/' . ltrim(trim($path), '/');
        foreach ([
            '/api/standalone/',
            '/api/auth/standalone/',
            '/api/auth/identity/',
            '/api/auth/oidc/callback',
            '/api/provider/',
            '/api/apps/',
            '/api/tiny-tickets/v1/portal/',
            '/api/platform/app-tokens/exchange',
            '/api/platform/app-tokens/client-credentials',
            '/api/meta/forms/',
            '/api/health',
        ] as $prefix) {
            if ($path === rtrim($prefix, '/') || str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public function isOriginAllowed(string $origin): bool
    {
        $origin = strtolower(rtrim(trim($origin), '/'));
        return $origin !== '' && $origin !== 'null' && in_array($origin, $this->allowedOrigins(), true);
    }

    /** Normalised Origin request header (or null when absent/invalid). */
    public function requestOrigin(Request $request): ?string
    {
        $origin = trim((string) ($request->header('origin') ?? ''));
        if ($origin === '') {
            return null;
        }
        if ($origin === 'null') {
            return 'null';
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return 'invalid';
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return 'invalid';
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return 'invalid';
        }
        $normalized = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $normalized .= ':' . (int) $parts['port'];
        }
        return $normalized;
    }

    public function isSameOrigin(Request $request): bool
    {
        $origin = $this->requestOrigin($request);
        if ($origin === null || $origin === 'invalid' || $origin === 'null') {
            return false;
        }
        $current = $this->currentRequestOrigin($request);
        return $current !== '' && $origin === $current;
    }

    public function currentRequestOrigin(Request $request): string
    {
        $scheme = trim(explode(',', (string) ($request->header('x-forwarded-proto') ?? ''))[0]);
        if (!in_array(strtolower($scheme), ['http', 'https'], true)) {
            $scheme = (string) (parse_url($this->baseUrl, PHP_URL_SCHEME) ?: 'http');
        }
        $host = trim((string) ($request->header('host') ?? ''));
        if ($host === '') {
            $host = (string) (parse_url($this->baseUrl, PHP_URL_HOST) ?: '');
            $port = parse_url($this->baseUrl, PHP_URL_PORT);
            if (is_int($port)) {
                $host .= ':' . $port;
            }
        }
        if ($host === '') {
            return '';
        }
        return strtolower($scheme) . '://' . strtolower($host);
    }

    public function apiOrigin(): string
    {
        $parts = parse_url($this->baseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        return $origin;
    }

    public function apiBaseUrl(): string
    {
        return rtrim($this->baseUrl, '/');
    }

    /** @return array<string, mixed> */
    private function authContract(string $appId, array $standalone, ?TenantDTO $tenant): array
    {
        $base = $this->apiBaseUrl();
        $tenantQuery = $tenant !== null ? ['tenant' => $tenant->slug] : [];
        return [
            'flow' => 'oidc_pkce',
            'codeChallengeMethod' => 'S256',
            'sessionless' => true,
            'oidcReady' => $tenant !== null ? (bool) ($this->security->publicOidc($tenant->id)['enabled'] ?? false) : false,
            'startUrl' => $base . '/api/auth/standalone/start',
            'tokenUrl' => $base . '/api/auth/standalone/token',
            'refreshUrl' => $base . '/api/auth/standalone/refresh',
            'revokeUrl' => $base . '/api/auth/standalone/revoke',
            'platformExchangeUrl' => $base . '/api/platform/app-tokens/exchange',
            'clientCredentialsUrl' => $base . '/api/platform/app-tokens/client-credentials',
            'redirectUris' => array_values($standalone['redirectUris'] ?? []),
            'delegatedTokenAudience' => (string) ($standalone['auth']['delegatedTokenAudience'] ?? 'tiny_tickets'),
            'refresh' => (bool) ($standalone['auth']['refresh'] ?? true),
            'accessTokenTtlSeconds' => $this->accessTokenTtl,
            'refreshTokenTtlSeconds' => $this->refreshTokenTtl,
            'codeTtlSeconds' => $this->codeTtl,
            'tenantResolution' => [
                'pathPrefix' => $tenant !== null ? '/t/' . rawurlencode($tenant->slug) : '/t/{slug}',
                'queryParameters' => ['tenant', 'tenantSlug'],
                'defaults' => $tenantQuery,
            ],
        ];
    }

    /** @return array<string, mixed> provider api target contracts for this app */
    private function providerTargets(string $appId): array
    {
        $base = $this->apiBaseUrl();
        $contractConfig = ProviderApiContract::fromConfig(['federation' => $this->federationConfig]);
        $requestedByProvider = $this->grants->requestedGrantsByProvider($appId);
        $out = [];
        foreach ($requestedByProvider as $provider => $requested) {
            $ops = [];
            foreach ($this->operations->forProvider($provider) as $operation) {
                if ($operation->scopes !== [] && array_intersect($operation->scopes, $requested) === [] && !in_array('*', $requested, true)) {
                    continue;
                }
                $ops[] = $operation->metadata() + [
                    'versionedPath' => '/api/provider/' . $contractConfig['apiVersion'] . '/' . rawurlencode($provider) . '/' . rawurlencode($operation->name),
                    'versionedPathTemplate' => '/api/provider/{version}/' . rawurlencode($provider) . '/' . rawurlencode($operation->name),
                ];
            }
            if ($ops === []) {
                continue;
            }
            $out[$provider] = [
                'provider' => $provider,
                'requestedScopes' => array_values($requested),
                'apiVersion' => $contractConfig['apiVersion'],
                'supportedVersions' => $contractConfig['supportedVersions'],
                'mediaType' => $contractConfig['mediaType'],
                'versionHeader' => $contractConfig['apiVersionHeader'],
                'pathTemplate' => '/api/provider/{version}/' . rawurlencode($provider) . '/{operation}',
                'handshakePathTemplate' => '/api/provider/{version}/' . rawurlencode($provider) . '/handshake',
                'baseUrl' => $base . '/api/provider/' . $contractConfig['apiVersion'] . '/' . rawurlencode($provider),
                'operations' => $ops,
            ];
        }
        return $out;
    }

    private function absoluteApiPath(string $path, TenantDTO $tenant): string
    {
        return $this->apiBaseUrl() . '/t/' . rawurlencode($tenant->slug) . $path;
    }
}
