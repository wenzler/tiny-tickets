<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SprintDTO;

interface SprintRepositoryInterface
{
    /** @return SprintDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return SprintDTO[] */
    public function forProject(string $tenantId, string $projectId): array;

    public function find(string $tenantId, string $id): ?SprintDTO;

    public function save(SprintDTO $sprint): void;

    public function delete(string $tenantId, string $id): void;
}
