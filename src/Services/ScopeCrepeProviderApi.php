<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Scope Crepe provider API boundary for consumer apps (Doc Drawer built-in
 * connectors and remote adapters). Every call is grant-scoped, audited and
 * still enforces the acting user's Scope Crepe project permissions.
 */
final class ScopeCrepeProviderApi
{
    public function __construct(
        private readonly ProjectService $projects,
        private readonly WorkItemService $workItems,
        private readonly AppGrantService $grants,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function projectShow(AuthContextDTO $ctx, string $callingApp, string $projectId): array
    {
        $this->grants->authorize($ctx, $callingApp, 'scope_crepe', ['projects:read'], 'projects.show');
        return $this->projects->findOrFail($ctx, $projectId)->toArray();
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function workItemList(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->grants->authorize($ctx, $callingApp, 'scope_crepe', ['work_items:read'], 'work_items.list');
        return $this->workItems->list($ctx, $params);
    }
}
