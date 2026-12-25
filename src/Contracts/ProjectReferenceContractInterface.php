<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** Cross-app pointer validation contract owned by Scope Crepe. */
interface ProjectReferenceContractInterface
{
    public function projectExists(string $tenantId, string $projectId): bool;

    public function tenantHasProjects(string $tenantId): bool;

    /** Return the owning project id for a work item, or null when missing. */
    public function workItemProjectId(string $tenantId, string $workItemId): ?string;
}
