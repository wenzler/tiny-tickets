<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

interface SequenceRepositoryInterface
{
    /** Atomically allocate the next human-readable incident number for a tenant. */
    public function nextTicketNumber(string $tenantId): string;
}
