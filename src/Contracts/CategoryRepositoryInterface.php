<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\CategoryDTO;
interface CategoryRepositoryInterface {
    /** @return CategoryDTO[] */
    public function forTenant(string $tenantId): array;
    public function find(string $tenantId, string $id): ?CategoryDTO;
    public function save(CategoryDTO $category): void;
}
