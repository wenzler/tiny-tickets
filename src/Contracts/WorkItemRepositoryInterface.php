<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\WorkItemDTO;

interface WorkItemRepositoryInterface
{
    /** @return WorkItemDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return WorkItemDTO[] */
    public function forProject(string $tenantId, string $projectId): array;

    public function find(string $tenantId, string $id): ?WorkItemDTO;

    public function save(WorkItemDTO $item): void;

    public function delete(string $tenantId, string $id): void;
}
