<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SlaCalendarDTO;

interface SlaCalendarRepositoryInterface
{
    /** @return SlaCalendarDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?SlaCalendarDTO;

    public function save(SlaCalendarDTO $calendar): void;

    public function delete(string $tenantId, string $id): void;
}
