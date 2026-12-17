<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\StandupSessionDTO;

interface StandupSessionRepositoryInterface
{
    /** @return StandupSessionDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return StandupSessionDTO[] */
    public function forProject(string $tenantId, string $projectId): array;

    public function find(string $tenantId, string $id): ?StandupSessionDTO;

    public function findByDate(string $tenantId, string $projectId, string $date): ?StandupSessionDTO;

    public function save(StandupSessionDTO $session): void;

    public function delete(string $tenantId, string $id): void;
}
