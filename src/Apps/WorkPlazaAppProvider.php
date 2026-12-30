<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Archive\WorkPlazaArchiveProvider;
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Privacy\WorkPlazaPrivacyProvider;
use TinyTickets\Services\Context\WorkPlazaContextProvider;
use TinyTickets\Services\LocalWorkPlazaApiClient;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Services\WorkPlazaService;

/** Work Plaza self-service portal app runtime ownership and AppModel bindings. */
final class WorkPlazaAppProvider extends AbstractAppRuntimeProvider implements AppModelContributorInterface
{
    private ?App $app = null;
    private ?WorkPlazaContextProvider $contextProvider = null;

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

    public function frameworkMigration(): array
    {
        return [
            'ownershipDocuments' => [[
                'file' => 'work_plaza_products.json',
                'appId' => 'work_plaza',
                'scope' => 'tenant',
                'collection' => 'items',
                'fields' => [
                    'ownerId' => ['from' => ['ownerId', 'userId'], 'kind' => 'user', 'default' => null],
                    'ownerTeamId' => ['from' => ['ownerTeamId'], 'kind' => 'team', 'default' => null],
                    'sharedWith' => ['from' => ['sharedWith'], 'kind' => 'shares', 'default' => []],
                ],
            ]],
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
        return [];
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return WorkPlazaAppModel::definition(
            fn (string $objectId, string $operation, string $kind): mixed => $this->methodBinding($objectId, $operation, $kind)
        );
    }

    public function registerSupportServices(App $app): void
    {
        $this->app = $app;
        $this->contextProvider = new WorkPlazaContextProvider($app->teamHierarchy);
        $app->fulfilmentHooks->register(WorkPlazaInventoryService::HOOK_KEY, function (ServiceRequestDTO $request, ServiceCatalogItemDTO $item) use ($app): void {
            $app->workPlazaInventory->onRequestFulfilled($request, $item);
        });
    }

    public function registerRepositories(App $app): void
    {
        $this->app = $app;
        $app->workPlazaInventory = new WorkPlazaInventoryService($app->store, $app->authorization);
    }

    public function registerServices(App $app): void
    {
        $this->app = $app;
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
                    $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? $raw['userId'] ?? null, $maps['user']);
                    $raw['ownerTeamId'] = $this->mapId($raw['ownerTeamId'] ?? null, $maps['group']);
                    if (is_array($raw['sharedWith'] ?? null)) {
                        $raw['sharedWith'] = array_values(array_filter(array_map(static function (mixed $share) use ($maps): mixed {
                            if (is_string($share)) {
                                return $maps['group'][$share] ?? null;
                            }
                            if (is_array($share) && isset($share['teamId']) && is_string($share['teamId'])) {
                                $mapped = $maps['group'][$share['teamId']] ?? null;
                                if ($mapped !== null) {
                                    $share['teamId'] = $mapped;
                                    return $share;
                                }
                            }
                            return null;
                        }, $raw['sharedWith'])));
                    }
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

    private function methodBinding(string $objectId, string $operation, string $kind): mixed
    {
        if ($this->app === null) {
            return 'work_plaza.method.' . $kind;
        }
        return function (array $params, Request $request, EvaluationContext $context, PolicyDecisionResult $decision) use ($objectId, $operation, $kind): Response {
            $model = $this->app->appModels->get('work_plaza');
            $object = $model?->objects[$objectId] ?? null;
            $method = $object?->methods[$operation] ?? null;
            if ($object !== null && $method !== null && $method->query !== null) {
                $this->app->appModelQueryCompiler->compileQuery($object, $method, $context, $request->query);
            }
            $ctx = $this->app->auth->requireContext();
            $result = $this->dispatchMethodKind($kind, $ctx, $request, $params);
            if ($result instanceof Response) {
                return $result;
            }
            return Response::json(['data' => $result]);
        };
    }

    /** @param array<string,mixed> $result @return array<string,mixed> */
    private function listPayload(array $result): array
    {
        if (!isset($result['rows']) && is_array($result['items'] ?? null)) {
            $result['rows'] = $result['items'];
        }
        if (!isset($result['total']) && is_array($result['items'] ?? null)) {
            $result['total'] = count($result['items']);
        }
        return $result;
    }

    private function dispatchMethodKind(string $kind, AuthContextDTO $ctx, Request $request, array $params): Response|array
    {
        $service = $this->app->workPlazaService;
        $id = (string) ($params['id'] ?? '');
        $input = $request->json();
        $query = $request->query;
        return match ($kind) {
            'overview.read' => $service->overview($ctx),
            'offering.list' => $this->listPayload($service->catalogueList($ctx, [
                'category' => (string) ($query['category'] ?? ''),
                'search' => (string) ($query['search'] ?? $query['q'] ?? ''),
                'limit' => $query['limit'] ?? '',
                'offset' => $query['offset'] ?? '',
            ])),
            'offering.read' => $service->catalogueShow($ctx, $id),
            'offering.categories' => $service->categories($ctx),
            'offering.ci_references' => $this->listPayload($service->ciReferences($ctx, [
                'search' => (string) ($query['search'] ?? $query['q'] ?? ''),
                'type' => (string) ($query['type'] ?? ''),
                'limit' => $query['limit'] ?? '',
                'offset' => $query['offset'] ?? '',
            ])),
            'request.list' => $this->listPayload($service->requestList($ctx)),
            'request.create' => Response::json(['data' => $service->submitRequest($ctx, $input)], 201),
            'request.read' => $service->requestShow($ctx, $id),
            'request.action' => $service->requestAction($ctx, $id, $input),
            'request.message' => Response::json(['data' => $service->requestMessage($ctx, $id, $input)], 201),
            'product.list' => $this->listPayload($service->productList($ctx, ['scope' => (string) ($query['scope'] ?? '')])),
            'product.manage_list' => $this->listPayload($service->productList($ctx, ['scope' => 'all'])),
            'product.remove' => Response::json(['data' => $service->removeProduct($ctx, $id, $input)], 201),
            'product.update' => $service->managerUpdateProduct($ctx, $id, $input),
            'incident.list' => $this->listPayload($service->incidentList($ctx)),
            'incident.read' => $service->incidentShow($ctx, $id),
            'incident.reply' => Response::json(['data' => $service->incidentReply($ctx, $id, $input)], 201),
            'approval.list' => $this->listPayload($service->approvalInbox($ctx)),
            'approval.decide' => $service->decideApproval($ctx, $id, $input),
            'feedback.list' => $this->listPayload($service->feedbackList($ctx)),
            'help.list' => $this->listPayload($service->helpList($ctx, ['search' => (string) ($query['search'] ?? '')])),
            'help.read' => $service->helpShow($ctx, $id),
            default => throw new \RuntimeException('Unknown Work Plaza AppModel handler: ' . $kind),
        };
    }
}
