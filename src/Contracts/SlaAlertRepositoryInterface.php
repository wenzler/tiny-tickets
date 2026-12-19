<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SlaAlertDTO;

interface SlaAlertRepositoryInterface
{
    /** @return SlaAlertDTO[] */
    public function forTenant(string $tenantId): array;

    public function save(SlaAlertDTO $alert): void;
}
