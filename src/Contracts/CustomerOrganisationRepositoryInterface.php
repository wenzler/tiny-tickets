<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\CustomerOrganisationDTO;

interface CustomerOrganisationRepositoryInterface
{
    /** @return CustomerOrganisationDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?CustomerOrganisationDTO;

    public function save(CustomerOrganisationDTO $organisation): void;

    public function delete(string $tenantId, string $id): void;
}
