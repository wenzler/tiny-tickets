<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\WorkPlazaApiClientInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\WorkPlazaProductDTO;

/**
 * Work Plaza application facade.
 *
 * Work Plaza is an API consumer: this service has no Tiny Tickets repositories
 * or domain services injected. Every operation delegates to the injected
 * WorkPlazaApiClientInterface (in-shell local adapter today; an HTTP adapter
 * can replace it when Work Plaza runs as a standalone app). The provider side
 * enforces tenant-scoped app grants and the acting user's own permissions.
 */
final class WorkPlazaService
{
    private ?AuthorizationService $authorization = null;
    private ?AppEventService $events = null;
    private ?DomainEventPipeline $domainEvents = null;

    public function __construct(
        private readonly WorkPlazaApiClientInterface $api,
        private readonly WorkPlazaInventoryService $inventory,
    ) {
    }

    public function setAuthorization(AuthorizationService $authorization): void
    {
        $this->authorization = $authorization;
    }

    public function setEvents(AppEventService $events): void
    {
        $this->events = $events;
    }

    public function setDomainEvents(DomainEventPipeline $domainEvents): void
    {
        $this->domainEvents = $domainEvents;
    }

    private function publishDomainEvent(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        if ($this->domainEvents !== null) {
            $this->domainEvents->publish($ctx, 'work_plaza', $type, $payload, $idempotencyKey);
            return;
        }
        $this->events?->emit($ctx, 'work_plaza', $type, $payload, $idempotencyKey);
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    private function productAccessMap(AuthContextDTO $ctx, WorkPlazaProductDTO $product): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'work_plaza_product', WorkPlazaPolicies::productObject($product), WorkPlazaPolicies::PRODUCT_OPERATIONS);
        }
        return ['read' => true, 'manage' => $this->allows($ctx, 'app:work_plaza:products.manage'), 'update' => $this->allows($ctx, 'app:work_plaza:products.manage'), 'remove' => false];
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        return $this->api->overview($ctx);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function catalogueList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->api->catalogueList($ctx, $params);
    }

    /** @return array<string, mixed> */
    public function categories(AuthContextDTO $ctx): array
    {
        return $this->api->categories($ctx);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function ciReferences(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->api->ciReferences($ctx, $params);
    }

    /** @return array<string, mixed> */
    public function catalogueShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->catalogueShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitRequest(AuthContextDTO $ctx, array $input): array
    {
        $result = $this->api->submitRequest($ctx, $input);
        $requestId = (string) ($result['id'] ?? $result['request']['id'] ?? '');
        if ($requestId !== '' && $this->events !== null) {
            $payload = [
                'requestId' => $requestId,
                'status' => (string) ($result['status'] ?? 'new'),
                'catalogueItemId' => (string) ($input['catalogueItemId'] ?? ''),
            ];
            $this->publishDomainEvent($ctx, 'request.submitted', $payload, 'request.submitted:' . $requestId);
            if (array_key_exists('productId', $input) || array_key_exists('productAction', $input)) {
                $this->publishDomainEvent($ctx, 'product.requested', $payload + ['productId' => $input['productId'] ?? null, 'productAction' => $input['productAction'] ?? 'add'], 'product.requested:' . $requestId);
            }
        }
        return $result;
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function requestList(AuthContextDTO $ctx): array
    {
        return $this->api->requestList($ctx);
    }

    /** @return array<string, mixed> */
    public function requestShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->requestShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestAction(AuthContextDTO $ctx, string $id, array $input): array
    {
        $result = $this->api->requestAction($ctx, $id, $input);
        $this->publishDomainEvent($ctx, 'request.action', [
            'requestId' => (string) ($result['id'] ?? $id),
            'reference' => (string) ($result['reference'] ?? ''),
            'action' => (string) ($input['action'] ?? ''),
            'status' => (string) ($result['status'] ?? ''),
        ], 'request.action:' . $id . ':' . (string) ($result['updatedAt'] ?? '') . ':' . (string) ($input['action'] ?? ''));
        return $result;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestMessage(AuthContextDTO $ctx, string $id, array $input): array
    {
        $result = $this->api->requestMessage($ctx, $id, $input);
        $eventId = '';
        $events = is_array($result['events'] ?? null) ? $result['events'] : [];
        $last = $events !== [] ? end($events) : null;
        if (is_array($last)) {
            $eventId = (string) ($last['id'] ?? '');
        }
        $this->publishDomainEvent($ctx, 'request.follow_up', [
            'requestId' => (string) ($result['id'] ?? $id),
            'reference' => (string) ($result['reference'] ?? ''),
            'status' => (string) ($result['status'] ?? ''),
            'eventId' => $eventId,
        ], 'request.follow_up:' . (string) ($result['id'] ?? $id) . ':' . $eventId);
        return $result;
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function incidentList(AuthContextDTO $ctx): array
    {
        return $this->api->incidentList($ctx);
    }

    /** @return array<string, mixed> */
    public function incidentShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->incidentShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function incidentReply(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->api->incidentReply($ctx, $id, $input);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function feedbackList(AuthContextDTO $ctx): array
    {
        return $this->api->feedbackList($ctx);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function approvalInbox(AuthContextDTO $ctx): array
    {
        return $this->api->approvalInbox($ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function decideApproval(AuthContextDTO $ctx, string $approvalId, array $input): array
    {
        $result = $this->api->decideApproval($ctx, $approvalId, $input);
        $request = is_array($result['request'] ?? null) ? $result['request'] : [];
        $approval = is_array($result['approval'] ?? null) ? $result['approval'] : [];
        $decision = (string) ($input['action'] ?? $approval['status'] ?? '');
        $this->publishDomainEvent($ctx, 'request.decision', [
            'requestId' => (string) ($request['id'] ?? ''),
            'approvalId' => $approvalId,
            'reference' => (string) ($request['reference'] ?? ''),
            'status' => (string) ($request['status'] ?? ''),
            'decision' => $decision,
        ], 'request.decision:' . $approvalId . ':' . (string) ($approval['status'] ?? $decision));
        return $result;
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function helpList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->api->helpList($ctx, $params);
    }

    /** @return array<string, mixed> */
    public function helpShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->helpShow($ctx, $id);
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function productList(AuthContextDTO $ctx, array $params = []): array
    {
        $canManage = $this->allows($ctx, 'app:work_plaza:products.manage') || $ctx->isMasterAdmin();
        $scopeAll = ($params['scope'] ?? '') === 'all' && $canManage;
        $products = $scopeAll ? $this->inventory->allForTenant($ctx->tenant->id) : $this->inventory->forUser($ctx);
        $removalCache = [];
        $items = [];
        foreach ($products as $product) {
            $row = $product->toArray();
            $row['canRemove'] = $product->status === 'active' && $product->removalCatalogItemId !== null && $product->removalCatalogItemId !== '';
            $row['access'] = $this->productAccessMap($ctx, $product);
            $row['removalOffering'] = null;
            if ($product->status === 'active' && $product->removalCatalogItemId !== null && $product->removalCatalogItemId !== '') {
                $rid = $product->removalCatalogItemId;
                if (!array_key_exists($rid, $removalCache)) {
                    try {
                        $offering = $this->api->catalogueShow($ctx, $rid);
                        $removalCache[$rid] = [
                            'id' => (string) ($offering['id'] ?? $rid),
                            'name' => (string) ($offering['name'] ?? 'Removal request'),
                            'description' => (string) ($offering['description'] ?? ''),
                            'formFields' => is_array($offering['formFields'] ?? null) ? $offering['formFields'] : [],
                        ];
                    } catch (\Throwable) {
                        $removalCache[$rid] = null;
                    }
                }
                $row['removalOffering'] = $removalCache[$rid];
            }
            $items[] = $row;
        }
        $active = count(array_filter($items, static fn (array $row): bool => ($row['status'] ?? '') === 'active'));
        return [
            'items' => $items,
            'counts' => ['total' => count($items), 'active' => $active, 'removed' => count($items) - $active],
            'scope' => $scopeAll ? 'all' : 'own',
            'permissions' => ['canManageProducts' => $canManage],
            'access' => ['read' => true, 'create' => true, 'manage' => $canManage, 'scope_all' => $canManage],
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function removeProduct(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $product = $this->inventory->find($ctx->tenant->id, $id);
        if ($product === null || ($product->userId !== $ctx->user->id && strcasecmp($product->userEmail, $ctx->user->email) !== 0)) {
            throw HttpException::notFound('Product inventory item not found.', 'work_plaza_product_not_found');
        }
        if ($product->status !== 'active') {
            throw HttpException::conflict('This product is not active.', 'work_plaza_product_not_active');
        }
        if ($product->removalCatalogItemId === null || $product->removalCatalogItemId === '') {
            throw HttpException::conflict('No removal request is configured for this offering.', 'work_plaza_product_not_removable');
        }
        $formData = is_array($input['formData'] ?? null) ? $input['formData'] : [];
        $request = $this->api->submitRequest($ctx, [
            'catalogueItemId' => $product->removalCatalogItemId,
            'formData' => $formData,
            'productId' => $product->id,
            'productAction' => 'remove',
        ]);
        $row = $product->toArray();
        $row['access'] = $this->productAccessMap($ctx, $product);
        return ['product' => $row, 'request' => $request];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function managerUpdateProduct(AuthContextDTO $ctx, string $id, array $input): array
    {
        $product = $this->inventory->managerUpdate($ctx, $id, $input);
        $row = $product->toArray();
        $row['access'] = $this->productAccessMap($ctx, $product);
        return ['product' => $row];
    }
}
