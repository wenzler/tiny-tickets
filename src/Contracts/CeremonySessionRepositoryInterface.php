<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\CeremonySessionDTO;

interface CeremonySessionRepositoryInterface
{
    /** @return CeremonySessionDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return CeremonySessionDTO[] */
    public function forProject(string $tenantId, string $projectId): array;

    public function find(string $tenantId, string $id): ?CeremonySessionDTO;

    public function findByContext(string $tenantId, string $projectId, string $ceremonyId, string $contextId): ?CeremonySessionDTO;

    public function save(CeremonySessionDTO $session): void;

    public function delete(string $tenantId, string $id): void;
}
