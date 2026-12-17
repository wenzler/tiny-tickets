<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\FeedbackDTO;

interface FeedbackRepositoryInterface
{
    /** @return FeedbackDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?FeedbackDTO;

    public function findForTicket(string $tenantId, string $ticketId): ?FeedbackDTO;

    public function save(FeedbackDTO $feedback): void;
}
