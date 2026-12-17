<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ProjectDTO;

interface ProjectRepositoryInterface
{
    /** @return ProjectDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ProjectDTO;

    public function findByKey(string $tenantId, string $key): ?ProjectDTO;

    public function save(ProjectDTO $project): void;

    public function delete(string $tenantId, string $id): void;
}
