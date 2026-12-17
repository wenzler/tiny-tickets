<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;

interface DrawerRepositoryInterface
{
    /** @return DrawerDTO[] */
    public function drawersForTenant(string $tenantId): array;
    public function findDrawer(string $tenantId, string $id): ?DrawerDTO;
    public function findDrawerByKey(string $tenantId, string $key): ?DrawerDTO;
    public function saveDrawer(DrawerDTO $drawer): void;

    /** @return DrawerNodeDTO[] */
    public function nodesForDrawer(string $tenantId, string $drawerId): array;
    public function findNode(string $tenantId, string $id): ?DrawerNodeDTO;
    public function saveNode(DrawerNodeDTO $node): void;

    /** @return DrawerRevisionDTO[] */
    public function revisionsForNode(string $tenantId, string $nodeId): array;
    public function findRevision(string $tenantId, string $id): ?DrawerRevisionDTO;
    public function saveRevision(DrawerRevisionDTO $revision): void;

    /** @return DrawerFileDTO[] */
    public function filesForDrawer(string $tenantId, string $drawerId): array;
    /** @return DrawerFileDTO[] */
    public function filesForNode(string $tenantId, string $nodeId): array;
    public function findFile(string $tenantId, string $id): ?DrawerFileDTO;
    public function saveFile(DrawerFileDTO $file): void;
}
