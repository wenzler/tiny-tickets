<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * Cross-app audit source adapter for the unified Governance audit ledger.
 *
 * Implementations return tenant-scoped, already-redacted event rows. The
 * GovernanceLedgerService adds source metadata, stable ids, sorting, search,
 * filtering, KPI/exception derivation and export handling.
 */
interface GovernanceAuditSourceInterface
{
    public function id(): string;

    public function label(): string;

    public function category(): string;

    public function app(): string;

    /**
     * @return array<int, array{
     *   id?:string,
     *   at:string,
     *   action:string,
     *   summary:string,
     *   outcome?:string,
     *   actorId?:?string,
     *   actorName?:string,
     *   targetType?:string,
     *   targetId?:?string,
     *   targetLabel?:string,
     *   details?:array<string,mixed>
     * }>
     */
    public function events(string $tenantId): array;
}
