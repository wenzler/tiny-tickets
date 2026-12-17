<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ChangeCalendarWindowDTO;

interface ChangeCalendarWindowRepositoryInterface
{
    /** @return ChangeCalendarWindowDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ChangeCalendarWindowDTO;

    public function save(ChangeCalendarWindowDTO $window): void;

    public function delete(string $tenantId, string $id): void;
}
