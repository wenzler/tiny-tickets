<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

interface SequenceRepositoryInterface
{
    /** Atomically allocate the next human-readable incident number for a tenant. */
    public function nextTicketNumber(string $tenantId): string;

    /** Atomically allocate the next human-readable configuration item number for a tenant. */
    public function nextAssetNumber(string $tenantId): string;

    /** Atomically allocate the next human-readable change reference for a tenant. */
    public function nextChangeNumber(string $tenantId): string;

    public function nextProblemNumber(string $tenantId): string;

    public function nextServiceRequestNumber(string $tenantId): string;

    public function nextKnowledgeNumber(string $tenantId): string;

    /** Atomically allocate the next human-readable release reference for a tenant. */
    public function nextReleaseNumber(string $tenantId): string;
}
