<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\ApprovalDTO;

interface ApprovalRepositoryInterface
{
    /** @return ApprovalDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return ApprovalDTO[] */
    public function forParent(string $tenantId, string $parentType, string $parentId): array;
    public function find(string $tenantId, string $id): ?ApprovalDTO;
    public function save(ApprovalDTO $approval): void;
    public function delete(string $tenantId, string $id): void;
}
