<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Work Plaza-owned user product/subscription inventory and the built-in
 * `work_plaza_inventory` fulfilment hook. It has no Tiny Tickets repository
 * dependency: requests supply snapshots of offering, quantity and pricing.
 */
final class WorkPlazaInventoryService
{
    public const FILE = 'work_plaza_products.json';
    public const HOOK_KEY = 'work_plaza_inventory';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return WorkPlazaProductDTO[] */
    public function allForTenant(string $tenantId): array
    {
        $rows = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $rows[] = WorkPlazaProductDTO::fromArray($item);
            }
        }
        usort($rows, static fn (WorkPlazaProductDTO $a, WorkPlazaProductDTO $b): int => [$a->status === 'active' ? 0 : 1, $b->updatedAt, $b->id] <=> [$b->status === 'active' ? 0 : 1, $a->updatedAt, $a->id]);
        return $rows;
    }

    /** @return WorkPlazaProductDTO[] */
    public function forUser(AuthContextDTO $ctx): array
    {
        return array_values(array_filter(
            $this->allForTenant($ctx->tenant->id),
            static fn (WorkPlazaProductDTO $product): bool => $product->userId === $ctx->user->id
        ));
    }

    public function find(string $tenantId, string $id): ?WorkPlazaProductDTO
    {
        foreach ($this->allForTenant($tenantId) as $product) {
            if ($product->id === $id) {
                return $product;
            }
        }
        return null;
    }

    public function save(WorkPlazaProductDTO $product): void
    {
        $this->store->mutateTenant($product->tenantId, self::FILE, static function (array &$doc) use ($product): void {
            $doc['version'] = 1;
            $items = [];
            $found = false;
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $product->tenantId && ($item['id'] ?? null) === $product->id) {
                    $items[] = $product->toArray();
                    $found = true;
                } else {
                    $items[] = $item;
                }
            }
            if (!$found) {
                $items[] = $product->toArray();
            }
            $doc['items'] = $items;
        }, self::DEFAULT_DOC);
    }

    public function deleteForTenant(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id): void {
            $doc['version'] = 1;
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $tenantId && (string) ($row['id'] ?? '') === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    /** Built-in fulfilment hook for catalogue items configured with work_plaza_inventory. */
    public function onRequestFulfilled(ServiceRequestDTO $request, ServiceCatalogItemDTO $item): void
    {
        $now = Dates::now();
        if ($request->productAction === 'remove') {
            if ($request->productId === null || $request->productId === '') {
                return;
            }
            $product = $this->find($request->tenantId, $request->productId);
            if ($product === null || !$this->belongsToRequester($product, $request)) {
                return; // Idempotent/ghost tolerance: already gone or not the requester's product.
            }
            if ($product->removalCatalogItemId !== null && $request->catalogueItemId !== $product->removalCatalogItemId) {
                return;
            }
            if ($product->status === 'removed') {
                return;
            }
            $product->status = 'removed';
            $product->removedAt = $now;
            $product->updatedAt = $now;
            $product->removalRequestId = $request->id;
            $product->removalRequestReference = $request->reference;
            $product->lastRequestId = $request->id;
            $product->events[] = ['type' => 'removed', 'at' => $now, 'actorName' => $request->requesterName, 'params' => ['reference' => $request->reference], 'message' => 'Product removed via request ' . $request->reference . '.'];
            $this->save($product);
            return;
        }
        if ($request->productAction === 'change') {
            if ($request->productId === null || $request->productId === '') {
                return;
            }
            $product = $this->find($request->tenantId, $request->productId);
            if ($product === null || !$this->belongsToRequester($product, $request)) {
                return;
            }
            if ($product->offeringId !== (string) $request->catalogueItemId) {
                return;
            }
            $product->quantity = max(1, $request->quantity);
            if ($request->pricing !== []) {
                $product->pricing = $request->pricing;
            }
            $product->lastRequestId = $request->id;
            $product->updatedAt = $now;
            $product->events[] = ['type' => 'changed', 'at' => $now, 'actorName' => $request->requesterName, 'params' => ['reference' => $request->reference], 'message' => 'Subscription updated via request ' . $request->reference . '.'];
            $this->save($product);
            return;
        }
        if ($request->billingModel !== 'subscription' || $item->billingModel !== 'subscription') {
            return;
        }
        if ($request->requestedById === '') {
            return;
        }
        $existing = null;
        foreach ($this->allForTenant($request->tenantId) as $product) {
            if ($product->sourceRequestId === $request->id) {
                $existing = $product;
                break;
            }
        }
        if ($existing !== null) {
            return;
        }
        $product = new WorkPlazaProductDTO(
            id: Ids::new('prd'),
            tenantId: $request->tenantId,
            userId: $request->requestedById,
            userEmail: $request->requesterEmail,
            userName: $request->requesterName,
            offeringId: (string) $request->catalogueItemId,
            offeringName: (string) ($request->catalogueItemName ?? $item->name),
            productKey: (string) ($request->productKey ?? $item->productKey ?? ''),
            status: 'active',
            quantity: max(1, $request->quantity),
            pricing: $request->pricing,
            billingModel: 'subscription',
            sourceRequestId: $request->id,
            sourceRequestReference: $request->reference,
            lastRequestId: $request->id,
            removalCatalogItemId: $item->removalCatalogItemId,
            activatedAt: $now,
            updatedAt: $now,
            events: [['type' => 'activated', 'at' => $now, 'actorName' => $request->requesterName, 'params' => ['reference' => $request->reference], 'message' => 'Product activated from request ' . $request->reference . '.']],
        );
        $this->save($product);
    }

    private function belongsToRequester(WorkPlazaProductDTO $product, ServiceRequestDTO $request): bool
    {
        return $product->userId === $request->requestedById
            || ($product->userEmail !== '' && strcasecmp($product->userEmail, $request->requesterEmail) === 0);
    }

    /** Product-manager correction for ghost entries/quantities. */
    public function managerUpdate(AuthContextDTO $ctx, string $id, array $input): WorkPlazaProductDTO
    {
        $canManage = $this->authorization !== null
            ? ($this->authorization->allowsCapability($ctx, 'app:work_plaza:products.manage') || $ctx->isMasterAdmin())
            : ($ctx->can('app:work_plaza:products.manage') || $ctx->isMasterAdmin());
        if (!$canManage) {
            throw HttpException::forbidden('You do not have permission to manage Work Plaza product inventory.');
        }
        $product = $this->find($ctx->tenant->id, $id);
        if ($product === null) {
            throw HttpException::notFound('Product inventory item not found.', 'work_plaza_product_not_found');
        }
        $errors = [];
        if (array_key_exists('quantity', $input)) {
            $quantity = Input::int($input['quantity'], $product->quantity) ?? $product->quantity;
            if ($quantity < 1 || $quantity > 100000) {
                $errors['quantity'] = 'Quantity must be between 1 and 100000.';
            } else {
                $product->quantity = $quantity;
            }
        }
        if (array_key_exists('status', $input)) {
            $status = strtolower(trim((string) $input['status']));
            if (!in_array($status, ['active', 'removed'], true)) {
                $errors['status'] = 'Select active or removed.';
            } else {
                $product->status = $status;
                $product->removedAt = $status === 'removed' ? Dates::now() : null;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $note = trim((string) ($input['note'] ?? ''));
        $product->updatedAt = $now;
        $product->events[] = [
            'type' => 'manager_adjusted', 'at' => $now, 'actorName' => $ctx->user->name,
            'params' => ['hasNote' => $note !== ''],
            'message' => $note !== '' ? $note : 'Product inventory entry updated by product manager.',
        ];
        $this->save($product);
        return $product;
    }
}
