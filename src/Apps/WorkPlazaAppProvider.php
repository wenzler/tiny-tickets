<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Archive\WorkPlazaArchiveProvider;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Privacy\WorkPlazaPrivacyProvider;
use TinyTickets\Services\LocalWorkPlazaApiClient;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Services\WorkPlazaService;

/** Work Plaza self-service portal app runtime ownership. */
final class WorkPlazaAppProvider extends AbstractAppRuntimeProvider
{
    public function appId(): string
    {
        return 'work_plaza';
    }

    public function storageFiles(): array
    {
        return ['work_plaza_products.json'];
    }

    public function deletionFiles(): array
    {
        return ['work_plaza_products.json'];
    }

    public function archiveTypes(): array
    {
        return ['work_plaza_products'];
    }

    public function registerRepositories(App $app): void
    {
        $app->workPlazaInventory = new WorkPlazaInventoryService($app->store, $app->authorization);
    }

    public function registerSupportServices(App $app): void
    {
        $app->fulfilmentHooks->register(WorkPlazaInventoryService::HOOK_KEY, function (ServiceRequestDTO $request, ServiceCatalogItemDTO $item) use ($app): void {
            $app->workPlazaInventory->onRequestFulfilled($request, $item);
        });
    }

    public function registerServices(App $app): void
    {
        $app->workPlazaService = new WorkPlazaService(new LocalWorkPlazaApiClient($app->tinyTicketsPortalApi), $app->workPlazaInventory);
        $app->workPlazaService->setAuthorization($app->authorization);
        $app->workPlazaService->setEvents($app->appEvents);
    }

    public function archiveProviders(App $app): array
    {
        return [new WorkPlazaArchiveProvider($app->workPlazaInventory, $app->store)];
    }

    public function privacyProviders(App $app): array
    {
        return [new WorkPlazaPrivacyProvider($app->workPlazaInventory)];
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'workPlazaProducts' => array_map(static fn (\TinyTickets\Dto\WorkPlazaProductDTO $p): array => $p->toArray(), $app->workPlazaInventory->allForTenant($tenantId)),
        ], []);
    }


    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        if (!($ctx->full && $ctx->includeTransactions)) {
            return;
        }
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $userMap = &$maps['user'];
        $serviceRequestMap = &$maps['serviceRequest'];
        $catalogMap = &$maps['catalog'];
        $counts['workPlazaProducts'] = 0;
        foreach (($sections['workPlazaProducts'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $raw['id'] = \TinyTickets\Support\Ids::new('prd');
            $raw['tenantId'] = $realTarget;
            $raw['userId'] = $this->mapId($raw['userId'] ?? null, $userMap) ?? '';
            $raw['sourceRequestId'] = $this->mapId($raw['sourceRequestId'] ?? null, $serviceRequestMap) ?? '';
            $raw['lastRequestId'] = $this->mapId($raw['lastRequestId'] ?? null, $serviceRequestMap) ?? '';
            $raw['removalRequestId'] = $this->mapId($raw['removalRequestId'] ?? null, $serviceRequestMap) ?? '';
            $raw['removalCatalogItemId'] = $this->mapId($raw['removalCatalogItemId'] ?? null, $catalogMap);
            $raw['events'] = array_values(array_filter(is_array($raw['events'] ?? null) ? $raw['events'] : [], 'is_array'));
            $counts['workPlazaProducts']++;
            if (!$dry) {
                $app->workPlazaInventory->save(\TinyTickets\Dto\WorkPlazaProductDTO::fromArray($raw));
            }
        }
    }

}
