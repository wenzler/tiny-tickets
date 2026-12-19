<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;

/**
 * Persistence boundary for Scope Crepe delivery history events and bounded
 * daily snapshots (project or sprint scope, per tenant).
 */
interface ProjectHistoryRepositoryInterface
{
    /** @return DeliveryHistoryEventDTO[] */
    public function eventsForTenant(string $tenantId): array;

    /** @return DeliverySnapshotDTO[] */
    public function snapshotsForTenant(string $tenantId): array;

    /** @return DeliveryHistoryEventDTO[] */
    public function eventsForProject(string $tenantId, string $projectId): array;

    /**
     * @param string|null $scope Filter by scope (project|sprint), or null for all.
     * @param string|null $sprintId Filter by sprint id when $scope is sprint.
     * @return DeliverySnapshotDTO[]
     */
    public function snapshotsForProject(string $tenantId, string $projectId, ?string $scope = null, ?string $sprintId = null): array;

    public function saveEvent(DeliveryHistoryEventDTO $event): void;

    /** Insert or replace the snapshot for the same tenant/project/scope/sprint/date. */
    public function saveSnapshot(DeliverySnapshotDTO $snapshot): void;
}
