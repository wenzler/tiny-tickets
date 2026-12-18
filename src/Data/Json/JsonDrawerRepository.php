<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;

final class JsonDrawerRepository implements DrawerRepositoryInterface
{
    private const DRAWERS = 'drawer_drawers.json';
    private const NODES = 'drawer_nodes.json';
    private const REVISIONS = 'drawer_revisions.json';
    private const FILES = 'drawer_files.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function drawersForTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::DRAWERS, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = DrawerDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function findDrawer(string $tenantId, string $id): ?DrawerDTO
    {
        foreach ($this->drawersForTenant($tenantId) as $drawer) {
            if ($drawer->id === $id) {
                return $drawer;
            }
        }
        return null;
    }

    public function findDrawerByKey(string $tenantId, string $key): ?DrawerDTO
    {
        foreach ($this->drawersForTenant($tenantId) as $drawer) {
            if (strcasecmp($drawer->key, $key) === 0) {
                return $drawer;
            }
        }
        return null;
    }

    public function saveDrawer(DrawerDTO $drawer): void
    {
        $this->upsert($drawer->tenantId, self::DRAWERS, $drawer->id, $drawer->toArray());
    }

    public function nodesForDrawer(string $tenantId, string $drawerId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::NODES, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['drawerId'] ?? null) === $drawerId) {
                $out[] = DrawerNodeDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function findNode(string $tenantId, string $id): ?DrawerNodeDTO
    {
        foreach (($this->store->readTenant($tenantId, self::NODES, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                return DrawerNodeDTO::fromArray($row);
            }
        }
        return null;
    }

    public function saveNode(DrawerNodeDTO $node): void
    {
        $this->upsert($node->tenantId, self::NODES, $node->id, $node->toArray());
    }

    public function revisionsForNode(string $tenantId, string $nodeId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::REVISIONS, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['nodeId'] ?? null) === $nodeId) {
                $out[] = DrawerRevisionDTO::fromArray($row);
            }
        }
        usort($out, static fn (DrawerRevisionDTO $a, DrawerRevisionDTO $b): int => $b->revisionNumber <=> $a->revisionNumber);
        return $out;
    }

    public function findRevision(string $tenantId, string $id): ?DrawerRevisionDTO
    {
        foreach (($this->store->readTenant($tenantId, self::REVISIONS, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                return DrawerRevisionDTO::fromArray($row);
            }
        }
        return null;
    }

    public function saveRevision(DrawerRevisionDTO $revision): void
    {
        $this->upsert($revision->tenantId, self::REVISIONS, $revision->id, $revision->toArray());
    }

    public function filesForDrawer(string $tenantId, string $drawerId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILES, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['drawerId'] ?? null) === $drawerId) {
                $out[] = DrawerFileDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function filesForNode(string $tenantId, string $nodeId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILES, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['nodeId'] ?? null) === $nodeId) {
                $out[] = DrawerFileDTO::fromArray($row);
            }
        }
        usort($out, static fn (DrawerFileDTO $a, DrawerFileDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return $out;
    }

    public function findFile(string $tenantId, string $id): ?DrawerFileDTO
    {
        foreach (($this->store->readTenant($tenantId, self::FILES, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                return DrawerFileDTO::fromArray($row);
            }
        }
        return null;
    }

    public function saveFile(DrawerFileDTO $file): void
    {
        $this->upsert($file->tenantId, self::FILES, $file->id, $file->toArray());
    }

    /** @param array<string, mixed> $row */
    private function upsert(string $tenantId, string $file, string $id, array $row): void
    {
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id, $row): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['id'] ?? null) === $id) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
        }, self::DEFAULT_DOC);
    }
}
