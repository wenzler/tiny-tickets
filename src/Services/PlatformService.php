<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Shell/platform composition: app manifests (core + workspace plugins),
 * authentication handler summary and per-user main-app selection. This is the
 * backing service for the shared Setup hub in the application rail.
 */
final class PlatformService
{
    private const FILE = 'platform_preferences.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly PluginCatalog $catalog,
        private readonly WorkspacePluginService $plugins,
        private readonly StorageInterface $store,
        private readonly ?TenantDirectoryRepositoryInterface $directories = null,
        private readonly ?AppGrantService $grants = null,
        private readonly ?AppCredentialService $credentials = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?RemoteProviderEndpointService $endpoints = null,
        private readonly ?FederationPeerService $peers = null,
        private readonly ?StandaloneDeploymentService $standalone = null,
        private readonly ?HaRuntimeService $ha = null,
    ) {
    }

    /** Administration is restricted to master and tenant administrators. */
    public function canAccessSetup(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'core_platform', 'setup_access', CorePolicies::tenantObject($ctx->tenant->id));
        }
        return $ctx->isPlatformAdmin() || $ctx->hasRole(\TinyTickets\Support\Roles::TENANT_ADMIN);
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $pluginList = $this->plugins->listFor($ctx);
        $enabledOptional = $pluginList['enabled'];
        $optionalEnabled = array_values(array_diff($enabledOptional, $this->plugins->alwaysEnabledIds()));
        if (!$this->canAccessSetup($ctx) && $optionalEnabled !== []) {
            throw HttpException::forbidden('Administration is only available to master and tenant administrators.');
        }
        $standaloneSummaries = $this->standalone?->overviewForTenant($tenantId) ?? [];
        $standaloneByApp = [];
        foreach ($standaloneSummaries as $summaryRow) {
            $standaloneByApp[(string) ($summaryRow['appId'] ?? '')] = $summaryRow;
        }
        $apps = [];
        foreach ($this->catalog->all() as $app) {
            $enabled = in_array($app['id'], $enabledOptional, true);
            $apps[] = $this->appPayload($app, $enabled, (bool) $pluginList['canManage'], $tenantId, $standaloneByApp[(string) $app['id']] ?? null);
        }
        $directory = $this->directories?->find($tenantId);
        $isDirectoryEnabled = $directory !== null && $directory->enabled;
        $canManageTenantAdmin = $ctx->isMasterAdmin() || $ctx->canAny(['core:admin.tenant', 'core:admin.users', 'core:admin.auth']);
        $canManageFederation = $this->authorization !== null
            ? ($ctx->isMasterAdmin() || $this->authorization->can($ctx, 'core_federation_peer', 'manage', CorePolicies::tenantObject($tenantId)))
            : ($ctx->isMasterAdmin() || $ctx->can('core:federation.manage'));
        $canManageDirectory = $this->canAccessSetup($ctx) && $canManageTenantAdmin;
        $canViewDirectoryDetails = $canManageDirectory;
        $auth = [
            'handler' => $isDirectoryEnabled ? 'ldap' : 'local',
            'availableHandlers' => [
                ['id' => 'local', 'label' => 'Local accounts'],
                ['id' => 'ldap', 'label' => 'LDAP / Active Directory'],
            ],
            'session' => 'PHP session cookie + CSRF token',
            'apiTokens' => 'Bearer API tokens (hashed at rest; service accounts supported)',
            'directory' => $directory === null ? null : [
                'configured' => true,
                'enabled' => $directory->enabled,
                'host' => $canViewDirectoryDetails ? $directory->host : null,
                'port' => $canViewDirectoryDetails ? $directory->port : null,
                'encryption' => $canViewDirectoryDetails ? $directory->encryption : null,
                'baseDn' => $canViewDirectoryDetails ? $directory->baseDn : null,
                'userFilter' => $canViewDirectoryDetails ? $directory->userFilter : null,
                'roleMappingsCount' => $canViewDirectoryDetails ? count($directory->roleMappings) : null,
                'lastGroupSyncAt' => $canViewDirectoryDetails ? $this->lastDirectoryGroupSync($tenantId) : null,
                'groupSyncErrors' => $canViewDirectoryDetails ? $this->directoryGroupSyncErrors($tenantId) : 0,
                'updatedAt' => $directory->updatedAt,
            ],
            'canManageDirectory' => $canManageDirectory,
            'canViewDirectoryDetails' => $canViewDirectoryDetails,
        ];
        return [
            'tenant' => ['id' => $tenantId, 'name' => $ctx->tenant->name, 'slug' => $ctx->tenant->slug],
            'apps' => $apps,
            'enabledApps' => array_values(array_map(static fn (array $a): string => $a['id'], array_filter($apps, static fn (array $a): bool => $a['enabled']))),
            'standaloneApps' => array_values($standaloneSummaries),
            'ha' => $this->canAccessSetup($ctx) ? $this->ha?->status() : null,
            'auth' => $auth,
            'mainApp' => $this->mainApp($ctx),
            'grantAudit' => $canManageTenantAdmin ? ($this->grants?->auditEntries($tenantId, 30) ?? []) : [],
            'serviceAccounts' => $canManageTenantAdmin ? ($this->credentials?->serviceAccountsForTenant($tenantId) ?? []) : [],
            'providerEndpoints' => $canManageTenantAdmin ? ($this->endpoints?->endpointsForTenant($tenantId) ?? []) : [],
            'federationIdentity' => $canManageFederation && $this->peers !== null ? $this->peers->localIdentity() : null,
            'federationPeers' => $canManageFederation ? ($this->peers?->peersForTenant($tenantId) ?? []) : [],
            'storage' => $this->store->capabilities()->toArray(),
            'adminSections' => $this->adminSectionsFor($ctx),
            'sharedAdmin' => $this->sharedAdminFor($ctx),
            'permissions' => [
                'canAccessSetup' => $this->canAccessSetup($ctx),
                'canManagePlugins' => (bool) $pluginList['canManage'],
                'canManageDirectory' => $canManageDirectory,
                'canManageFederation' => $canManageFederation,
                'canChooseMainApp' => true,
            ],
            'access' => $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'core_platform', CorePolicies::tenantObject($tenantId))
                : [
                    'setup_access' => $this->canAccessSetup($ctx),
                    'manage_plugins' => (bool) $pluginList['canManage'],
                    'manage_directory' => $canManageDirectory,
                    'manage_grants' => $canManageTenantAdmin && ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant')),
                    'manage_credentials' => $canManageTenantAdmin && ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant')),
                    'manage_endpoints' => $canManageTenantAdmin && ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant')),
                    'manage_federation' => $canManageFederation,
                ],
        ];
    }

    private function lastDirectoryGroupSync(string $tenantId): ?string
    {
        if ($this->users === null) {
            return null;
        }
        $last = null;
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->authSource === 'ldap' && $user->active && $user->directoryGroupsSyncedAt !== null && ($last === null || $user->directoryGroupsSyncedAt > $last)) {
                $last = $user->directoryGroupsSyncedAt;
            }
        }
        return $last;
    }

    private function directoryGroupSyncErrors(string $tenantId): int
    {
        if ($this->users === null) {
            return 0;
        }
        $count = 0;
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->authSource === 'ldap' && $user->active && $user->directoryGroupsSyncError !== null && $user->directoryGroupsSyncError !== '') {
                $count++;
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createAppCredential(AuthContextDTO $ctx, string $appId, array $input): array
    {
        if ($this->credentials === null) {
            throw new HttpException(500, 'server_error', 'App credentials are not configured.');
        }
        $result = $this->credentials->create($ctx, $appId, $input);
        $result['credentials'] = $this->credentials->credentialsForTenant($ctx->tenant->id, $appId);
        return $result;
    }

    /** @return array<string, mixed> */
    public function rotateAppCredential(AuthContextDTO $ctx, string $appId, string $credentialId): array
    {
        if ($this->credentials === null) {
            throw new HttpException(500, 'server_error', 'App credentials are not configured.');
        }
        $result = $this->credentials->rotate($ctx, $appId, $credentialId);
        $result['credentials'] = $this->credentials->credentialsForTenant($ctx->tenant->id, $appId);
        return $result;
    }

    /** @return array<string, mixed> */
    public function revokeAppCredential(AuthContextDTO $ctx, string $appId, string $credentialId): array
    {
        if ($this->credentials === null) {
            throw new HttpException(500, 'server_error', 'App credentials are not configured.');
        }
        $credential = $this->credentials->revoke($ctx, $appId, $credentialId);
        return [
            'credential' => $credential,
            'credentials' => $this->credentials->credentialsForTenant($ctx->tenant->id, $appId),
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createProviderEndpoint(AuthContextDTO $ctx, string $appId, array $input): array
    {
        if ($this->endpoints === null) {
            throw new HttpException(500, 'server_error', 'Remote provider endpoint configuration is not enabled.');
        }
        $row = $this->endpoints->create($ctx, $appId, $input);
        return ['endpoint' => $row, 'endpoints' => $this->endpoints->endpointsForTenant($ctx->tenant->id, $appId)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateProviderEndpoint(AuthContextDTO $ctx, string $appId, string $endpointId, array $input): array
    {
        if ($this->endpoints === null) {
            throw new HttpException(500, 'server_error', 'Remote provider endpoint configuration is not enabled.');
        }
        $row = $this->endpoints->update($ctx, $appId, $endpointId, $input);
        return ['endpoint' => $row, 'endpoints' => $this->endpoints->endpointsForTenant($ctx->tenant->id, $appId)];
    }

    /** @return array<string, mixed> */
    public function deleteProviderEndpoint(AuthContextDTO $ctx, string $appId, string $endpointId): array
    {
        if ($this->endpoints === null) {
            throw new HttpException(500, 'server_error', 'Remote provider endpoint configuration is not enabled.');
        }
        $result = $this->endpoints->delete($ctx, $appId, $endpointId);
        $result['endpoints'] = $this->endpoints->endpointsForTenant($ctx->tenant->id, $appId);
        return $result;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function setAppGrants(AuthContextDTO $ctx, string $appId, array $input): array
    {
        if ($this->grants === null) {
            throw new HttpException(500, 'server_error', 'Application grants are not configured.');
        }
        $grants = $this->grants->setGrants($ctx, $appId, $input);
        return [
            'appId' => $appId,
            'grants' => $grants,
            'grantAudit' => $this->grants->auditEntries($ctx->tenant->id, 30),
        ];
    }

    /** @return array<string, mixed> */
    public function mainApp(AuthContextDTO $ctx): array
    {
        $preference = $this->preference($ctx);
        $options = [];
        foreach ($this->catalog->all() as $app) {
            if (($app['mainApp'] ?? true) === false) {
                continue;
            }
            if (!$this->plugins->isEnabled($ctx->tenant->id, (string) $app['id'])) {
                continue;
            }
            $options[] = [
                'id' => (string) $app['id'],
                'label' => (string) ($app['label'] ?? $app['brand'] ?? $app['id']),
                'brand' => (string) ($app['brand'] ?? $app['label'] ?? $app['id']),
                'description' => (string) ($app['description'] ?? ''),
                'entryRoute' => (string) ($app['entryRoute'] ?? '/dashboard'),
                'railIcon' => (string) ($app['railIcon'] ?? 'bi-grid'),
                'kind' => (string) ($app['kind'] ?? 'app'),
                'builtIn' => (bool) ($app['builtIn'] ?? false),
            ];
        }
        $current = null;
        if ($preference !== null) {
            foreach ($options as $option) {
                if ($option['id'] === $preference) {
                    $current = $option;
                    break;
                }
            }
        }
        if ($current === null && $options !== []) {
            $current = $options[0];
        }
        if ($current === null) {
            return [
                'current' => 'platform',
                'entryRoute' => '/admin/overview',
                'label' => 'Administration',
                'options' => [],
                'preferenceStored' => false,
                'fallbackToSetup' => true,
            ];
        }
        return [
            'current' => $current['id'],
            'entryRoute' => $current['entryRoute'],
            'label' => $current['label'],
            'options' => $options,
            'preferenceStored' => $preference !== null && ($current['id'] ?? '') === $preference,
            'fallbackToSetup' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function setMainApp(AuthContextDTO $ctx, array $input): array
    {
        $appId = trim((string) ($input['appId'] ?? ''));
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::validation(['appId' => 'Select a valid main app.']);
        }
        if (!$this->plugins->isEnabled($ctx->tenant->id, $appId)) {
            throw HttpException::validation(['appId' => 'Enable this app before choosing it as your main app.']);
        }
        $tenantId = $ctx->tenant->id;
        $userId = $ctx->user->id;
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $userId, $appId, $now): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items = [];
            foreach ($doc['items'] as $row) {
                if (!is_array($row) || ($row['userId'] ?? null) === $userId) {
                    continue;
                }
                $items[] = $row;
            }
            $items[] = ['tenantId' => $tenantId, 'userId' => $userId, 'mainApp' => $appId, 'updatedAt' => $now];
            $doc['items'] = $items;
        }, self::DEFAULT_DOC);
        return $this->mainApp($ctx);
    }

    private function preference(AuthContextDTO $ctx): ?string
    {
        $doc = $this->store->readTenant($ctx->tenant->id, self::FILE, self::DEFAULT_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['userId'] ?? null) === $ctx->user->id) {
                $value = trim((string) ($row['mainApp'] ?? ''));
                return $value !== '' ? $value : null;
            }
        }
        return null;
    }

    /**
     * Administration sections contributed by enabled apps through their manifest
     * `adminSections` entries. Sections are filtered by app enablement and the
     * acting user's permissions before being exposed to the shell/overview.
     *
     * @return array<int, array<string, mixed>>
     */
    public function adminSectionsFor(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $out = [];
        foreach ($this->catalog->all() as $app) {
            $appId = (string) ($app['id'] ?? '');
            if ($appId === '' || !$this->plugins->isEnabled($tenantId, $appId)) {
                continue;
            }
            foreach (($app['adminSections'] ?? []) as $section) {
                if (!is_array($section) || !isset($section['href'], $section['label'])) {
                    continue;
                }
                $permissions = is_array($section['permissions'] ?? null) ? $section['permissions'] : [];
                $allowed = $permissions === [];
                foreach ($permissions as $permission) {
                    $permissionAllowed = $this->authorization !== null
                        ? $this->authorization->allowsCapability($ctx, (string) $permission)
                        : $ctx->can((string) $permission);
                    if ($permissionAllowed) {
                        $allowed = true;
                        break;
                    }
                }
                if (!$allowed) {
                    continue;
                }
                $out[] = [
                    'id' => (string) ($section['id'] ?? ''),
                    'app' => $appId,
                    'group' => (string) ($section['group'] ?? 'Apps'),
                    'label' => (string) $section['label'],
                    'description' => (string) ($section['description'] ?? ''),
                    'icon' => (string) ($section['icon'] ?? 'bi-grid'),
                    'href' => (string) $section['href'],
                    'permissions' => array_values(array_map('strval', $permissions)),
                ];
            }
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function sharedAdminFor(AuthContextDTO $ctx): array
    {
        $entries = [
            ['id' => 'users', 'label' => 'Users & roles', 'description' => 'Tenant user accounts, role assignments and API tokens.', 'href' => '/admin/users', 'icon' => 'bi-people-fill', 'permissions' => ['core:admin.users', 'core:delegated.users']],
            ['id' => 'auth', 'label' => 'Authentication', 'description' => 'Local/LDAP backend switching, directory connection and role mappings.', 'href' => '/admin/auth', 'icon' => 'bi-shield-lock-fill', 'permissions' => ['core:admin.auth', 'core:admin.users', 'core:delegated.audit']],
            ['id' => 'tenants', 'label' => $ctx->isPlatformAdmin() ? 'Tenants' : 'Workspace settings', 'description' => $ctx->isPlatformAdmin() ? 'Create, clone, import/export or delete tenants.' : 'Organisation name, branding, timezone and service desk contact details.', 'href' => '/admin/tenants', 'icon' => 'bi-buildings-fill', 'permissions' => ['core:admin.tenants', 'core:admin.tenant']],
            ['id' => 'apps', 'label' => 'Apps & plugins', 'description' => 'Manifest catalogue and app enablement for this tenant.', 'href' => '/admin/apps', 'icon' => 'bi-puzzle-fill', 'permissions' => ['core:admin.tenant', 'core:admin.users']],
            ['id' => 'mail', 'label' => 'Mail accounts & delivery agents', 'description' => 'Central sender mail accounts, delivery agents/heartbeats and outbox delivery infrastructure shared by apps.', 'href' => '/admin/mail', 'icon' => 'bi-envelope-arrow-up-fill', 'permissions' => ['core:admin.mail', 'core:admin.notifications', 'core:delegated.mail']],
            ['id' => 'notifications', 'label' => 'Outbox & email log', 'description' => 'Central delivery queue: queued messages, attempts, failures, bounces and retries.', 'href' => '/admin/notifications', 'icon' => 'bi-envelope-check-fill', 'permissions' => ['core:admin.notifications']],
        ];
        $out = [];
        foreach ($entries as $entry) {
            $allowed = false;
            foreach ($entry['permissions'] as $permission) {
                $permissionAllowed = $this->authorization !== null
                    ? $this->authorization->allowsCapability($ctx, (string) $permission)
                    : $ctx->can((string) $permission);
                if ($permissionAllowed && str_starts_with((string) $permission, 'core:delegated.')) {
                    $permissionAllowed = CorePolicies::hasDelegatedArea($ctx, substr((string) $permission, strlen('core:delegated.')), (string) $permission);
                }
                if ($permissionAllowed) {
                    $allowed = true;
                    break;
                }
            }
            if ($allowed) {
                $out[] = $entry;
            }
        }
        foreach ($this->adminSectionsFor($ctx) as $section) {
            $out[] = [
                'id' => $section['id'],
                'app' => $section['app'],
                'group' => $section['group'],
                'label' => $section['label'],
                'description' => $section['description'],
                'href' => $section['href'],
                'icon' => $section['icon'],
            ];
        }
        return $out;
    }

    /** @return string|null app id that owns an API path, if any */
    public function appForApiPath(string $path): ?string
    {
        $match = $this->catalog->appForApiPath($path);
        return $match['app'] ?? null;
    }

    public function isApiPathEnabled(string $tenantId, string $path): bool
    {
        $appId = $this->appForApiPath($path);
        return $appId === null || $this->plugins->isEnabled($tenantId, $appId);
    }

    /** @param array<string, mixed> $app @return array<string, mixed> */
    private function appPayload(array $app, bool $enabled, bool $canManage, string $tenantId, ?array $standaloneSummary = null): array
    {
        return [
            'id' => (string) $app['id'],
            'kind' => (string) ($app['kind'] ?? 'app'),
            'builtIn' => (bool) ($app['builtIn'] ?? false),
            'alwaysEnabled' => (bool) ($app['alwaysEnabled'] ?? false),
            'label' => (string) ($app['label'] ?? $app['brand'] ?? $app['id']),
            'brand' => (string) ($app['brand'] ?? $app['label'] ?? $app['id']),
            'version' => (string) ($app['version'] ?? '1.0.0'),
            'description' => (string) ($app['description'] ?? ''),
            'railIcon' => (string) ($app['railIcon'] ?? 'bi-puzzle'),
            'railShortLabel' => (string) ($app['railShortLabel'] ?? strtoupper(substr((string) $app['id'], 0, 2))),
            'entryRoute' => (string) ($app['entryRoute'] ?? '/dashboard'),
            'sidebarNote' => (string) ($app['sidebarNote'] ?? ''),
            'primaryAction' => is_array($app['primaryAction'] ?? null) ? $app['primaryAction'] : null,
            'enabled' => $enabled,
            'canToggle' => $canManage && !(bool) ($app['alwaysEnabled'] ?? false),
            'manifest' => is_array($app['manifest'] ?? null) ? $app['manifest'] : [],
            'frontend' => is_array($app['frontend'] ?? null) ? $app['frontend'] : [],
            'standaloneDeployment' => $standaloneSummary,
            'grants' => $this->grants?->grantStateFor($tenantId, (string) $app['id']) ?? [],
            'credentials' => $this->credentials?->credentialsForTenant($tenantId, (string) $app['id']) ?? [],
            'providerEndpoints' => $this->endpoints?->endpointsForTenant($tenantId, (string) $app['id']) ?? [],
        ];
    }
}
