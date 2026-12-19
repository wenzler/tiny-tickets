<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\CustomerContactDTO;

interface CustomerContactRepositoryInterface
{
    /** @return CustomerContactDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?CustomerContactDTO;

    public function findByEmail(string $tenantId, string $email): ?CustomerContactDTO;

    public function save(CustomerContactDTO $contact): void;

    public function delete(string $tenantId, string $id): void;
}
