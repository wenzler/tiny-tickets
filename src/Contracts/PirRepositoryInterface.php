<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\PirDTO;

interface PirRepositoryInterface
{
    /** @return PirDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?PirDTO;

    public function findForTicket(string $tenantId, string $ticketId): ?PirDTO;

    public function save(PirDTO $pir): void;
}
