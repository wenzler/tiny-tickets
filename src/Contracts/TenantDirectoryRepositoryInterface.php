<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TenantDirectoryDTO;

interface TenantDirectoryRepositoryInterface
{
    /** @return TenantDirectoryDTO[] */
    public function all(): array;

    public function find(string $tenantId): ?TenantDirectoryDTO;

    public function save(TenantDirectoryDTO $directory): void;
}
