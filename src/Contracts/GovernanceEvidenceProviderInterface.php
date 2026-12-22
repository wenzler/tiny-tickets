<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Cross-app evidence index provider for the Governance audit/evidence view.
 *
 * Implementations return tenant-scoped evidence artifacts the actor may see
 * (for example governed assessment snapshots, Doc Drawer manifests, privacy
 * export bundles and archive packages). The GovernanceLedgerService adds
 * source metadata, search/filtering, verification roll-ups and export support.
 */
interface GovernanceEvidenceProviderInterface
{
    public function id(): string;

    public function label(): string;

    public function app(): string;

    public function category(): string;

    /**
     * @return array<int, array{
     *   id?:string,
     *   evidenceType:string,
     *   reference:string,
     *   title:string,
     *   status:string,
     *   verified?:bool,
     *   targetType?:string,
     *   targetId?:?string,
     *   targetLabel?:string,
     *   app?:string,
     *   manifestId?:?string,
     *   hash?:?string,
     *   at:string,
     *   expiresAt?:?string,
     *   link?:?string,
     *   details?:array<string,mixed>
     * }>
     */
    public function evidence(AuthContextDTO $ctx): array;
}
