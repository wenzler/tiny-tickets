<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ChangeTemplateDTO;

interface ChangeTemplateRepositoryInterface
{
    /** @return ChangeTemplateDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ChangeTemplateDTO;

    public function save(ChangeTemplateDTO $template): void;
}
