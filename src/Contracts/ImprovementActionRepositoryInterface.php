<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ImprovementActionDTO;

interface ImprovementActionRepositoryInterface
{
    /** @return ImprovementActionDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ImprovementActionDTO;

    public function save(ImprovementActionDTO $action): void;

    public function delete(string $tenantId, string $id): void;
}
