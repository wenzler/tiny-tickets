<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AccessGrantDTO;

/** Tenant-scoped persistence boundary for reusable object access grants. */
interface AccessGrantRepositoryInterface
{
    /** @return AccessGrantDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return AccessGrantDTO[] */
    public function forObject(string $tenantId, string $appId, string $objectType, string $objectId): array;

    public function find(string $tenantId, string $id): ?AccessGrantDTO;

    public function save(AccessGrantDTO $grant): void;

    /** @param AccessGrantDTO[] $grants */
    public function replaceForObject(string $tenantId, string $appId, string $objectType, string $objectId, array $grants): void;

    public function delete(string $tenantId, string $id): bool;

    public function deleteForObject(string $tenantId, string $appId, string $objectType, string $objectId): int;
}
