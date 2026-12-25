<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TicketDTO;

/** Cross-app read/pointer contract owned by Tiny Tickets. */
interface TinyTicketsContractInterface
{
    public function findTicket(string $tenantId, string $ticketId): ?TicketDTO;

    public function saveTicket(TicketDTO $ticket): void;

    /** Whether a ticket/change/release exists in the tenant. */
    public function hasRecord(string $tenantId, string $recordType, string $id): bool;

    /** @return array<int, array<string, mixed>> */
    public function projectLinkedIncidents(AuthContextDTO $ctx, string $projectId): array;

    /** @return array<int, array<string, mixed>> */
    public function projectLinkedProblems(AuthContextDTO $ctx, string $projectId): array;
}
