<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** Cross-app pointer validation contract owned by Doc Drawer. */
interface DrawerReferenceContractInterface
{
    public function drawerExists(string $tenantId, string $drawerId): bool;

    public function tenantHasDrawers(string $tenantId): bool;
}
