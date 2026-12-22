<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\CustomerSiteDTO;

interface CustomerSiteRepositoryInterface
{
    /** @return CustomerSiteDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?CustomerSiteDTO;

    public function save(CustomerSiteDTO $site): void;

    public function delete(string $tenantId, string $id): void;
}
