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

    public function documents(): array
    {
        return [
            'work_plaza_products.json' => $this->doc('work_plaza_products.json', ['archiveType' => 'work_plaza_products']),
        ];
    }
    public function domainEvents(): array
    {
        return [
            \TinyTickets\Domain\DomainDefinitionFactory::event('work_plaza', 'request.submitted', 'service_request', 'requestId', null),
            \TinyTickets\Domain\DomainDefinitionFactory::audit('work_plaza', 'request.submitted', 'service_request', 'requestId', 'requestId', ['status', 'catalogueItemId'], 'success'),
            \TinyTickets\Domain\DomainDefinitionFactory::event('work_plaza', 'product.requested', 'work_plaza_product', 'productId', null),
            \TinyTickets\Domain\DomainDefinitionFactory::audit('work_plaza', 'product.requested', 'work_plaza_product', 'productId', 'requestId', ['status', 'productAction', 'requestId'], 'info'),
            \TinyTickets\Domain\DomainDefinitionFactory::event('work_plaza', 'request.action', 'service_request', 'requestId', 'reference'),
            \TinyTickets\Domain\DomainDefinitionFactory::audit('work_plaza', 'request.action', 'service_request', 'requestId', 'reference', ['action', 'status'], 'success'),
            \TinyTickets\Domain\DomainDefinitionFactory::event('work_plaza', 'request.follow_up', 'service_request', 'requestId', 'reference'),
            \TinyTickets\Domain\DomainDefinitionFactory::audit('work_plaza', 'request.follow_up', 'service_request', 'requestId', 'reference', ['status', 'eventId'], 'info'),
            \TinyTickets\Domain\DomainDefinitionFactory::event('work_plaza', 'request.decision', 'service_request', 'requestId', 'reference'),
            \TinyTickets\Domain\DomainDefinitionFactory::audit('work_plaza', 'request.decision', 'service_request', 'requestId', 'reference', ['approvalId', 'status', 'decision'], 'success'),
        ];
    }

    public function modules(): array
    {
        return [new \TinyTickets\Modules\WorkPlazaModule()];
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
        $app->workPlazaService->setDomainEvents($app->domainEvents);
    }

    public function archiveProviders(App $app): array
    {
        return [new WorkPlazaArchiveProvider($app->workPlazaInventory, $app->store)];
    }

    public function privacyProviders(App $app): array
    {
        return [new WorkPlazaPrivacyProvider($app->workPlazaInventory)];
    }

    public function transferSections(): array
    {
        return [
            'workPlazaProducts' => new \TinyTickets\Services\AppTransferSection(
                name: 'workPlazaProducts',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'prd',
                export: static fn (App $app, string $tenantId): array => array_map(
                    static fn (\TinyTickets\Dto\WorkPlazaProductDTO $product): array => $product->toArray(),
                    $app->workPlazaInventory->allForTenant($tenantId)
                ),
                prepare: function (array $raw, \TinyTickets\Services\AppTransferContext $ctx): array {
                    $maps = &$ctx->maps;
                    $raw['userId'] = $this->mapId($raw['userId'] ?? null, $maps['user']) ?? '';
                    $raw['sourceRequestId'] = $this->mapId($raw['sourceRequestId'] ?? null, $maps['serviceRequest']) ?? '';
                    $raw['lastRequestId'] = $this->mapId($raw['lastRequestId'] ?? null, $maps['serviceRequest']) ?? '';
                    $raw['removalRequestId'] = $this->mapId($raw['removalRequestId'] ?? null, $maps['serviceRequest']) ?? '';
                    $raw['removalCatalogItemId'] = $this->mapId($raw['removalCatalogItemId'] ?? null, $maps['catalog']);
                    $raw['events'] = array_values(array_filter(is_array($raw['events'] ?? null) ? $raw['events'] : [], 'is_array'));
                    return $raw;
                },
                save: static function (array $row, \TinyTickets\Services\AppTransferContext $ctx): void {
                    $ctx->app->workPlazaInventory->save(\TinyTickets\Dto\WorkPlazaProductDTO::fromArray($row));
                },
            ),
        ];
    }
}
