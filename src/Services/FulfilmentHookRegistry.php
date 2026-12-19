<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;

/**
 * Generic service-request fulfilment hook registry. Catalogue items declare
 * hook keys in their hooks map; domain apps (Work Plaza inventory, future
 * integrations) register handlers without adding app-specific logic to
 * ServiceRequestService.
 */
final class FulfilmentHookRegistry
{
    /** @var array<string, callable(ServiceRequestDTO, ServiceCatalogItemDTO): void> */
    private array $handlers = [];

    /** @param callable(ServiceRequestDTO, ServiceCatalogItemDTO): void $handler */
    public function register(string $key, callable $handler): void
    {
        $this->handlers[$key] = $handler;
    }

    public function dispatch(ServiceRequestDTO $request, ?ServiceCatalogItemDTO $item): void
    {
        if ($item === null) {
            return;
        }
        $hooks = $item->hooks;
        $key = match ($request->productAction) {
            'remove' => (string) ($hooks['deactivate'] ?? ''),
            'change' => (string) ($hooks['change'] ?? $hooks['activate'] ?? ''),
            default => (string) ($hooks['activate'] ?? ''),
        };
        if ($key === '' || !isset($this->handlers[$key])) {
            return;
        }
        ($this->handlers[$key])($request, $item);
    }
}
