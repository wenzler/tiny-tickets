<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerReferenceContractInterface;
use TinyTickets\Contracts\DrawerRepositoryInterface;

/** Doc Drawer-owned implementation of drawer pointer validation. */
final class DrawerReferenceAdapter implements DrawerReferenceContractInterface
{
    public function __construct(private readonly DrawerRepositoryInterface $drawers)
    {
    }

    public function drawerExists(string $tenantId, string $drawerId): bool
    {
        return $this->drawers->findDrawer($tenantId, $drawerId) !== null;
    }

    public function tenantHasDrawers(string $tenantId): bool
    {
        return $this->drawers->drawersForTenant($tenantId) !== [];
    }
}
