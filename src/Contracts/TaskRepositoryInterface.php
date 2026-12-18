<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\TaskDTO;

interface TaskRepositoryInterface
{
    /** @return TaskDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return TaskDTO[] */
    public function forParent(string $tenantId, string $parentType, string $parentId): array;
    public function find(string $tenantId, string $id): ?TaskDTO;
    public function save(TaskDTO $task): void;
    public function delete(string $tenantId, string $id): void;
}
