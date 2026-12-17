<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\SlaLevelDTO;
interface SlaLevelRepositoryInterface {
    /** @return SlaLevelDTO[] */
    public function forTenant(string $tenantId): array;
    public function find(string $tenantId,string $id): ?SlaLevelDTO;
    public function save(SlaLevelDTO $level): void;
}
