<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ReleaseDTO;

/**
 * Persistence boundary for release/deployment records. The JSON implementation
 * stores them in tenants/<tenantId>/releases.json.
 */
interface ReleaseRepositoryInterface
{
    /** @return ReleaseDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ReleaseDTO;

    public function save(ReleaseDTO $release): void;
}
