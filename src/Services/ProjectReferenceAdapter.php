<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerReferenceContractInterface;
use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\ProjectReferenceContractInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;

/** Scope Crepe-owned implementation of project/work item pointer validation. */
final class ProjectReferenceAdapter implements ProjectReferenceContractInterface
{
    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $workItems,
    ) {
    }

    public function projectExists(string $tenantId, string $projectId): bool
    {
        return $this->projects->find($tenantId, $projectId) !== null;
    }

    public function tenantHasProjects(string $tenantId): bool
    {
        return $this->projects->forTenant($tenantId) !== [];
    }

    public function workItemProjectId(string $tenantId, string $workItemId): ?string
    {
        $item = $this->workItems->find($tenantId, $workItemId);
        return $item?->projectId;
    }
}
