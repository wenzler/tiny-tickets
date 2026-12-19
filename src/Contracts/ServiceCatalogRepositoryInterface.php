<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ServiceCatalogItemDTO;

interface ServiceCatalogRepositoryInterface
{
    /** @return ServiceCatalogItemDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ServiceCatalogItemDTO;

    public function findByCode(string $tenantId, string $code): ?ServiceCatalogItemDTO;

    public function save(ServiceCatalogItemDTO $item): void;
}
