<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\GroupDTO;

interface GroupRepositoryInterface
{
    /** @return GroupDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?GroupDTO;

    public function save(GroupDTO $group): void;

    /**
     * Atomically advance the round-robin cursor and return the selected index
     * (0 .. $memberCount - 1). Implementations must make this an atomic claim.
     */
    public function claimRoundRobinIndex(string $tenantId, string $groupId, int $memberCount): int;
}
