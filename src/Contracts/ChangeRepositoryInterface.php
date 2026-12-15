<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\ChangeDTO;

/**
 * Persistence boundary for change requests. The JSON implementation stores
 * them in data/changes.json.
 */
interface ChangeRepositoryInterface
{
    /** @return ChangeDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?ChangeDTO;

    public function save(ChangeDTO $change): void;
}
