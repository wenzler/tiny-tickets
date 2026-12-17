<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TenantDTO;

interface TenantRepositoryInterface
{
    /** @return TenantDTO[] */
    public function all(): array;

    public function find(string $id): ?TenantDTO;

    public function findBySlug(string $slug): ?TenantDTO;

    public function save(TenantDTO $tenant): void;

    public function delete(string $id): void;
}
