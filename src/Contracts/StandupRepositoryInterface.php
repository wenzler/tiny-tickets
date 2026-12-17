<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\StandupDTO;

interface StandupRepositoryInterface
{
    /** @return StandupDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return StandupDTO[] */
    public function forProject(string $tenantId, string $projectId): array;

    public function find(string $tenantId, string $id): ?StandupDTO;

    public function findByDateAndUser(string $tenantId, string $projectId, string $date, string $userId): ?StandupDTO;

    public function save(StandupDTO $standup): void;

    public function delete(string $tenantId, string $id): void;
}
