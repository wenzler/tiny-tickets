<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\ReleaseRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\TinyTicketsContractInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TicketDTO;

/** Tiny Tickets-owned cross-app contract implementation. */
final class TinyTicketsContractAdapter implements TinyTicketsContractInterface
{
    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly ChangeRepositoryInterface $changes,
        private readonly ReleaseRepositoryInterface $releases,
        private readonly ProblemRepositoryInterface $problems,
    ) {
    }

    public function findTicket(string $tenantId, string $ticketId): ?TicketDTO
    {
        return $this->tickets->find($tenantId, $ticketId);
    }

    public function saveTicket(TicketDTO $ticket): void
    {
        $this->tickets->save($ticket);
    }

    public function hasRecord(string $tenantId, string $recordType, string $id): bool
    {
        return match ($recordType) {
            'ticket' => $this->tickets->find($tenantId, $id) !== null,
            'change' => $this->changes->find($tenantId, $id) !== null,
            'release' => $this->releases->find($tenantId, $id) !== null,
            default => false,
        };
    }

    public function projectLinkedIncidents(AuthContextDTO $ctx, string $projectId): array
    {
        $rows = [];
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if ($ticket->archived || $ticket->projectId !== $projectId) {
                continue;
            }
            $rows[] = [
                'id' => $ticket->id,
                'number' => $ticket->number,
                'title' => $ticket->title,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'workItemId' => $ticket->workItemId,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['number'], $a['number']));
        return $rows;
    }

    public function projectLinkedProblems(AuthContextDTO $ctx, string $projectId): array
    {
        $rows = [];
        foreach ($this->problems->forTenant($ctx->tenant->id) as $problem) {
            if ($problem->archived || $problem->projectId !== $projectId) {
                continue;
            }
            $rows[] = [
                'id' => $problem->id,
                'reference' => $problem->reference,
                'title' => $problem->title,
                'status' => $problem->status,
                'priority' => $problem->priority,
                'workItemId' => $problem->workItemId,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['reference'], $a['reference']));
        return $rows;
    }
}
