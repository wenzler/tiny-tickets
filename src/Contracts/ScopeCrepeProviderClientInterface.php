<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/** Cross-app provider client used by Doc Drawer's built-in Scope Crepe connectors. */
interface ScopeCrepeProviderClientInterface
{
    /** @return array<string, mixed> */
    public function projectShow(AuthContextDTO $ctx, string $projectId): array;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function workItemList(AuthContextDTO $ctx, array $params = []): array;
}
