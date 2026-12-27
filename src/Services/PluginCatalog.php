<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use RuntimeException;

/** Loads the platform app/plugin manifests from config/plugins.json. */
final class PluginCatalog
{
    /** @var array<int, array<string, mixed>> */
    private array $apps = [];

    public function __construct(string $manifestPath)
    {
        if (!is_file($manifestPath)) {
            throw new RuntimeException('Plugin manifest catalogue is missing: ' . $manifestPath);
        }
        $raw = file_get_contents($manifestPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read plugin manifest catalogue: ' . $manifestPath);
        }
        $doc = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        foreach (($doc['apps'] ?? []) as $app) {
            if (!is_array($app) || !isset($app['id']) || !is_string($app['id']) || $app['id'] === '') {
                continue;
            }
            if (!in_array($app['kind'] ?? '', ['core', 'workspace', 'app'], true)) {
                $app['kind'] = 'app';
            }
            $app['builtIn'] = (bool) ($app['builtIn'] ?? ($app['kind'] === 'core'));
            $app['runtimeProvider'] = is_string($app['runtimeProvider'] ?? null) ? trim($app['runtimeProvider']) : '';
            $app['alwaysEnabled'] = (bool) ($app['alwaysEnabled'] ?? false);
            $app['moduleIds'] = is_array($app['moduleIds'] ?? null) ? array_values(array_map('strval', $app['moduleIds'])) : [];
            $app['apiPrefixes'] = is_array($app['apiPrefixes'] ?? null) ? array_values(array_map('strval', $app['apiPrefixes'])) : [];
            $app['manifest'] = is_array($app['manifest'] ?? null) ? $app['manifest'] : [];
            $app['storage'] = is_array($app['storage'] ?? null) ? $app['storage'] : [];
            $app['storage']['namespace'] = trim((string) ($app['storage']['namespace'] ?? $app['id'])) ?: (string) $app['id'];
            $app['storage']['migrations'] = is_array($app['storage']['migrations'] ?? null) ? array_values($app['storage']['migrations']) : [];
            $app['frontend'] = is_array($app['frontend'] ?? null) ? $app['frontend'] : [];
            $app['frontend']['mode'] = in_array($app['frontend']['mode'] ?? 'bundled', ['bundled', 'remote'], true) ? (string) ($app['frontend']['mode'] ?? 'bundled') : 'bundled';
            $app['frontend']['mount'] = trim((string) ($app['frontend']['mount'] ?? ('/apps/' . str_replace('_', '-', (string) $app['id'])))) ?: ('/apps/' . str_replace('_', '-', (string) $app['id']));
            if (isset($app['frontend']['url']) && !is_string($app['frontend']['url'])) {
                unset($app['frontend']['url']);
            }
            $app['frontend']['standalone'] = self::normalizeStandalone(
                $app['frontend']['standalone'] ?? [],
                (string) ($app['frontend']['mode'] ?? 'bundled'),
                (string) $app['frontend']['mount'],
                is_string($app['frontend']['url'] ?? null) ? $app['frontend']['url'] : ''
            );
            $app['api'] = is_array($app['api'] ?? null) ? $app['api'] : [];
            $app['api']['base'] = trim((string) ($app['api']['base'] ?? ($app['apiPrefixes'][0] ?? ('/api/apps/' . str_replace('_', '-', (string) $app['id']))))) ?: ('/api/apps/' . str_replace('_', '-', (string) $app['id']));
            $app['api']['canonical'] = trim((string) ($app['api']['canonical'] ?? ('/api/apps/' . str_replace('_', '-', (string) $app['id'])))) ?: ('/api/apps/' . str_replace('_', '-', (string) $app['id']));
            $app['provides'] = is_array($app['provides'] ?? null) ? array_values(array_map('strval', $app['provides'])) : [(string) $app['id']];
            $app['requires'] = is_array($app['requires'] ?? null) ? array_values(array_map('strval', $app['requires'])) : [];
            $app['events'] = is_array($app['events'] ?? null) ? array_values($app['events']) : [];
            $rawActorless = is_array($app['actorlessOperations'] ?? null)
                ? $app['actorlessOperations']
                : (is_array($app['manifest']['actorlessOperations'] ?? null) ? $app['manifest']['actorlessOperations'] : []);
            $app['actorlessOperations'] = array_values(array_filter(array_map(static fn ($op): string => trim((string) $op), $rawActorless), static fn (string $op): bool => $op !== ''));
            $rawAdminSections = is_array($app['adminSections'] ?? null)
                ? $app['adminSections']
                : (is_array($app['manifest']['adminSections'] ?? null) ? $app['manifest']['adminSections'] : []);
            $adminSections = [];
            foreach ($rawAdminSections as $section) {
                if (!is_array($section)) {
                    continue;
                }
                $id = trim((string) ($section['id'] ?? ''));
                $label = trim((string) ($section['label'] ?? ''));
                $href = trim((string) ($section['href'] ?? ''));
                if ($id === '' || $label === '' || $href === '' || !str_starts_with($href, '/')) {
                    continue;
                }
                $adminSections[] = [
                    'id' => $id,
                    'app' => (string) $app['id'],
                    'group' => trim((string) ($section['group'] ?? 'Apps')) ?: 'Apps',
                    'label' => $label,
                    'description' => trim((string) ($section['description'] ?? '')),
                    'icon' => trim((string) ($section['icon'] ?? 'bi-grid')) ?: 'bi-grid',
                    'href' => $href,
                    'permissions' => is_array($section['permissions'] ?? null)
                        ? array_values(array_filter(array_map(static fn ($p): string => trim((string) $p), $section['permissions']), static fn (string $p): bool => $p !== ''))
                        : [],
                ];
            }
            $app['adminSections'] = $adminSections;
            $this->apps[] = $app;
        }
        if ($this->apps === []) {
            throw new RuntimeException('Plugin manifest catalogue does not contain any apps.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->apps;
    }

    /** @return array<string, array<string, mixed>> */
    public function byId(): array
    {
        $out = [];
        foreach ($this->apps as $app) {
            $out[(string) $app['id']] = $app;
        }
        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    public function core(): array
    {
        return array_filter($this->byId(), static fn (array $app): bool => ($app['kind'] ?? '') === 'core');
    }

    /** @return array<string, array<string, mixed>> */
    public function optional(): array
    {
        return array_filter($this->byId(), static fn (array $app): bool => ($app['kind'] ?? '') !== 'core');
    }

    public function find(string $id): ?array
    {
        return $this->byId()[$id] ?? null;
    }

    /** @return string[] */
    public function moduleIds(): array
    {
        $ids = [];
        foreach ($this->apps as $app) {
            foreach ($app['moduleIds'] as $moduleId) {
                $ids[$moduleId] = (string) $app['id'];
            }
        }
        return $ids;
    }

    public function appForModule(string $moduleId): ?string
    {
        foreach ($this->apps as $app) {
            if (in_array($moduleId, $app['moduleIds'], true)) {
                return (string) $app['id'];
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    public function contract(string $appId): array
    {
        $app = $this->find($appId);
        if ($app === null) {
            throw new RuntimeException('Unknown app: ' . $appId);
        }
        return [
            'id' => (string) $app['id'],
            'storage' => $app['storage'],
            'frontend' => $app['frontend'],
            'api' => $app['api'],
            'provides' => $app['provides'],
            'requires' => $app['requires'],
            'events' => $app['events'],
            'actorlessOperations' => $app['actorlessOperations'],
            'moduleIds' => $app['moduleIds'],
            'apiPrefixes' => $app['apiPrefixes'],
            'manifest' => $app['manifest'],
        ];
    }

    /** Runtime provider class declared by an app manifest (empty when none). */
    public function runtimeProviderClass(string $appId): ?string
    {
        $app = $this->find($appId);
        $class = $app !== null ? trim((string) ($app['runtimeProvider'] ?? '')) : '';
        return $class !== '' ? $class : null;
    }

    /** @return array<string, array<string, mixed>> */
    public function contracts(): array
    {
        $out = [];
        foreach ($this->apps as $app) {
            $out[(string) $app['id']] = $this->contract((string) $app['id']);
        }
        return $out;
    }

    /** @return string[] */
    public function storageNamespaces(): array
    {
        $out = [];
        foreach ($this->apps as $app) {
            $out[] = (string) $app['storage']['namespace'];
        }
        return array_values(array_unique($out));
    }

    /** @return array{app:string,prefix:string}|null */
    public function appForApiPath(string $path): ?array
    {
        $best = null;
        foreach ($this->apps as $app) {
            foreach ($app['apiPrefixes'] as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    if ($best === null || strlen($prefix) > strlen($best['prefix'])) {
                        $best = ['app' => (string) $app['id'], 'prefix' => $prefix];
                    }
                }
            }
        }
        return $best;
    }

    /** @return string[] operations this app allows for actorless provider principals */
    public function actorlessOperations(string $appId): array
    {
        $app = $this->find($appId);
        return $app === null ? [] : array_values(array_map('strval', $app['actorlessOperations'] ?? []));
    }

    /** Explicit manifest declaration required for actorless provider calls. */
    public function allowsActorlessOperation(string $appId, string $operation): bool
    {
        $operation = trim($operation);
        if ($operation === '') {
            return false;
        }
        foreach ($this->actorlessOperations($appId) as $allowed) {
            if ($allowed === '*' || $allowed === $operation) {
                return true;
            }
            if (str_ends_with($allowed, '.*') && str_starts_with($operation, substr($allowed, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalise the standalone deployment/auth contract declared under
     * frontend.standalone. When origin is empty the deployment uses the
     * recommended same-origin reverse-proxy path (frontend.mount).
     *
     * @param array<string, mixed>|mixed $raw
     * @return array<string, mixed>
     */
    private static function normalizeStandalone(mixed $raw, string $mode, string $mount, string $frontendUrl): array
    {
        $raw = is_array($raw) ? $raw : [];
        $mount = '/' . trim($mount, '/');
        $origin = self::normalizeOrigin((string) ($raw['origin'] ?? ''));
        $frontendOrigin = self::originFromUrl($frontendUrl);
        if ($origin === '' && $frontendOrigin !== '') {
            $origin = $frontendOrigin;
        }
        $allowedOrigins = [];
        foreach (is_array($raw['allowedOrigins'] ?? null) ? $raw['allowedOrigins'] : [] as $candidate) {
            $normalized = self::normalizeOrigin((string) $candidate);
            if ($normalized !== '' && !in_array($normalized, $allowedOrigins, true)) {
                $allowedOrigins[] = $normalized;
            }
        }
        if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
            array_unshift($allowedOrigins, $origin);
        }
        $redirectUris = [];
        foreach (is_array($raw['redirectUris'] ?? null) ? $raw['redirectUris'] : [] as $candidate) {
            $normalized = self::normalizeAbsoluteHttpUrl((string) $candidate, true);
            if ($normalized !== '' && !in_array($normalized, $redirectUris, true)) {
                $redirectUris[] = $normalized;
            }
        }
        if ($redirectUris === [] && $origin !== '') {
            $redirectUris[] = rtrim($origin, '/') . '/auth/callback';
        }
        $entryRaw = trim((string) ($raw['entry'] ?? ''));
        $entry = $entryRaw !== '' && self::normalizeAbsoluteHttpUrl($entryRaw, false) !== ''
            ? self::normalizeAbsoluteHttpUrl($entryRaw, false)
            : ($origin !== '' ? rtrim($origin, '/') . '/' : $mount . '/');
        $assetRaw = trim((string) ($raw['assetBase'] ?? ''));
        $assetBase = $assetRaw !== '' && self::normalizeAbsoluteHttpUrl($assetRaw, false) !== ''
            ? rtrim(self::normalizeAbsoluteHttpUrl($assetRaw, false), '/')
            : ($origin !== '' ? rtrim($origin, '/') . '/assets' : $mount . '/assets');
        $apiBaseRaw = trim((string) ($raw['apiBase'] ?? '/api'));
        $apiBase = str_starts_with($apiBaseRaw, '/') && !str_starts_with($apiBaseRaw, '//')
            ? '/' . trim($apiBaseRaw, '/')
            : (self::normalizeAbsoluteHttpUrl($apiBaseRaw, false) !== '' ? rtrim(self::normalizeAbsoluteHttpUrl($apiBaseRaw, false), '/') : '/api');
        $cacheBusting = (string) ($raw['cacheBusting'] ?? 'content-hash');
        if (!in_array($cacheBusting, ['content-hash', 'query', 'none'], true)) {
            $cacheBusting = 'content-hash';
        }
        $locales = [];
        foreach (is_array($raw['locales'] ?? null) ? $raw['locales'] : ['en', 'de', 'ru'] as $locale) {
            $locale = strtolower(trim((string) $locale));
            if ($locale !== '' && preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{2,8})?$/', $locale) === 1 && !in_array($locale, $locales, true)) {
                $locales[] = $locale;
            }
        }
        if ($locales === []) {
            $locales = ['en', 'de', 'ru'];
        }
        $authRaw = is_array($raw['auth'] ?? null) ? $raw['auth'] : [];
        $auth = [
            'flow' => 'oidc_pkce',
            'codeChallengeMethod' => 'S256',
            'delegatedTokenAudience' => trim((string) ($authRaw['delegatedTokenAudience'] ?? 'tiny_tickets')) ?: 'tiny_tickets',
            'refresh' => array_key_exists('refresh', $authRaw) ? (bool) $authRaw['refresh'] : true,
            'sessionless' => true,
        ];
        $cspRaw = is_array($raw['csp'] ?? null) ? $raw['csp'] : [];
        $cspConnect = [];
        foreach (is_array($cspRaw['connectSrc'] ?? null) ? $cspRaw['connectSrc'] : [] as $entryValue) {
            $value = trim((string) $entryValue);
            if ($value !== '' && strlen($value) <= 300 && !in_array($value, $cspConnect, true)) {
                $cspConnect[] = $value;
            }
        }
        $buildRaw = is_array($raw['build'] ?? null) ? $raw['build'] : [];
        $outputDir = trim((string) ($buildRaw['outputDir'] ?? 'dist'));
        if ($outputDir === '' || preg_match('#^[A-Za-z0-9._/-]{1,80}$#', $outputDir) !== 1 || str_contains($outputDir, '..')) {
            $outputDir = 'dist';
        }
        return [
            'enabled' => array_key_exists('enabled', $raw) ? (bool) $raw['enabled'] : true,
            'mode' => $mode,
            'origin' => $origin,
            'allowedOrigins' => array_values($allowedOrigins),
            'redirectUris' => array_values($redirectUris),
            'entry' => $entry,
            'assetBase' => $assetBase,
            'apiBase' => $apiBase,
            'cacheBusting' => $cacheBusting,
            'locales' => array_values($locales),
            'auth' => $auth,
            'csp' => [
                'connectSrc' => array_values($cspConnect),
                'frameAncestors' => ["'none'"],
                'scriptSrc' => ["'self'"],
                'styleSrc' => ["'self'", "'unsafe-inline'"],
                'baseUri' => ["'self'"],
                'formAction' => ["'self'"],
            ],
            'build' => [
                'command' => mb_substr(trim((string) ($buildRaw['command'] ?? '')), 0, 500),
                'outputDir' => $outputDir,
            ],
        ];
    }

    private static function originFromUrl(string $url): string
    {
        $normalized = self::normalizeAbsoluteHttpUrl($url, false);
        if ($normalized === '') {
            return '';
        }
        $parts = parse_url($normalized);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $authority = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $authority .= ':' . (int) $parts['port'];
        }
        return $authority;
    }

    private static function normalizeOrigin(string $origin): string
    {
        $origin = trim($origin);
        if ($origin === '' || $origin === 'null') {
            return '';
        }
        $normalized = self::normalizeAbsoluteHttpUrl($origin, false);
        if ($normalized === '') {
            return '';
        }
        $parts = parse_url($normalized);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return '';
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $origin = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }
        return $origin;
    }

    private static function normalizeAbsoluteHttpUrl(string $url, bool $allowQuery): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20]/', $url) === 1) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        if (!$allowQuery && isset($parts['query'])) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        $localHttp = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.example');
        if ($scheme === 'http' && !$localHttp) {
            return '';
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = isset($parts['path']) && $parts['path'] !== '' ? (string) $parts['path'] : '/';
        $query = $allowQuery && isset($parts['query']) ? '?' . $parts['query'] : '';
        return $scheme . '://' . $host . $port . $path . $query;
    }
}
