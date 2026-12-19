<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SlaPolicyDTO;

interface SlaPolicyRepositoryInterface
{
    public function findForTenant(string $tenantId): ?SlaPolicyDTO;

    public function save(SlaPolicyDTO $policy): void;
}
