<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TenantDirectoryDTO;

interface TenantDirectoryRepositoryInterface
{
    public function find(string $tenantId): ?TenantDirectoryDTO;

    public function save(TenantDirectoryDTO $directory): void;
}
