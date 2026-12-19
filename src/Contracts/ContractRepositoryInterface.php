<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ContractDTO;

interface ContractRepositoryInterface
{
    /** @return ContractDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ContractDTO;

    public function save(ContractDTO $contract): void;

    public function delete(string $tenantId, string $id): void;
}
