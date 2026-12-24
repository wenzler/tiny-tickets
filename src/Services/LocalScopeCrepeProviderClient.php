<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ScopeCrepeProviderClientInterface;
use TinyTickets\Dto\AuthContextDTO;

/** In-shell adapter from Doc Drawer to the Scope Crepe provider API. */
final class LocalScopeCrepeProviderClient implements ScopeCrepeProviderClientInterface
{
    public function __construct(
        private readonly ScopeCrepeProviderApi $provider,
        private readonly string $callingApp = AppGrantService::APP_DOC_DRAWER,
    ) {
    }

    public function projectShow(AuthContextDTO $ctx, string $projectId): array
    {
        return $this->provider->projectShow($ctx, $this->callingApp, $projectId);
    }

    public function workItemList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->provider->workItemList($ctx, $this->callingApp, $params);
    }
}
