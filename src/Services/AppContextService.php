<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Dto\AppContextDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TenantContextDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\TenantStorageProfile;

/** Builds tenant and app runtime contexts from the control record and app manifest. */
final class AppContextService
{
    public function __construct(
        private readonly TenantStorageRouter $storage,
        private readonly PluginCatalog $catalog,
        private readonly WorkspacePluginService $plugins,
        private readonly AppGrantService $grants,
    ) {
    }

    public function tenantContext(TenantDTO $tenant): TenantContextDTO
    {
        return new TenantContextDTO(
            tenantId: $tenant->id,
            slug: $tenant->slug,
            name: $tenant->name,
            domains: array_values($tenant->domains),
            brandColor: $tenant->brandColor,
            logoUrl: $tenant->logoUrl,
            loginMessage: $tenant->loginMessage,
            status: (string) ($tenant->storage['state'] ?? 'active'),
            storageProfile: TenantStorageProfile::publicSummary($tenant->storage),
        );
    }

    public function appContext(TenantDTO $tenant, string $appId): AppContextDTO
    {
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::notFound('App not found.', 'app_not_found');
        }
        $grants = [];
        foreach ($this->grants->grantStateFor($tenant->id, $appId) as $row) {
            $provider = (string) ($row['provider'] ?? '');
            if ($provider !== '') {
                $grants[$provider] = array_values(array_map('strval', $row['granted'] ?? []));
            }
        }
        return new AppContextDTO(
            tenantId: $tenant->id,
            appId: $appId,
            namespace: (string) ($app['storage']['namespace'] ?? $appId),
            enabled: $this->plugins->isEnabled($tenant->id, $appId),
            storage: $this->storage->appStorageSummary($tenant->id, $appId),
            blobDirectory: $this->storage->tenantBlobDirectory($tenant->id, $appId),
            frontend: is_array($app['frontend'] ?? null) ? $app['frontend'] : [],
            api: is_array($app['api'] ?? null) ? $app['api'] : [],
            provides: array_values(array_map('strval', is_array($app['provides'] ?? null) ? $app['provides'] : [$appId])),
            requires: array_values(array_map('strval', is_array($app['requires'] ?? null) ? $app['requires'] : [])),
            events: is_array($app['events'] ?? null) ? $app['events'] : [],
            grants: $grants,
        );
    }

    public function forAuthContext(AuthContextDTO $ctx, string $appId): AppContextDTO
    {
        return $this->appContext($ctx->tenant, $appId);
    }
}
