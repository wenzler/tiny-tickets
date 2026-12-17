<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ViewDTO;

interface ViewRepositoryInterface
{
    /** @return ViewDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ViewDTO;

    public function save(ViewDTO $view): void;

    public function delete(string $tenantId, string $id): void;
}
