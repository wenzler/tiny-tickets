<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\TicketSearchResultDTO;

interface TicketRepositoryInterface
{
    public function search(TicketFilterDTO $filter, int $offset = 0, int $limit = 25): TicketSearchResultDTO;

    public function find(string $tenantId, string $id): ?TicketDTO;

    public function save(TicketDTO $ticket): void;

    /**
     * Number of open incidents (New, Assigned, In progress, On hold) assigned
     * to each user in the tenant. Used by the least-load routing strategy.
     *
     * @return array<string, int> userId => open incident count
     */
    public function countOpenAssignedByUser(string $tenantId): array;

    /**
     * Link counts for every configuration item referenced by incidents in a
     * tenant. Used by the asset register and by the decommission guard.
     *
     * @return array<string, array{total:int, open:int}> asset id => counts
     */
    public function assetLinkStats(string $tenantId): array;
}
