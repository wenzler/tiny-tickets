<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ServiceCatalogRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ServiceCatalogItemDTO;

final class JsonServiceCatalogRepository implements ServiceCatalogRepositoryInterface
{
    private const FILE = 'service_catalog_items.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ServiceCatalogItemDTO::fromArray($item);
            }
        }
        usort($out, static fn (ServiceCatalogItemDTO $a, ServiceCatalogItemDTO $b): int => [$a->sortOrder, strtolower($a->name), $a->id] <=> [$b->sortOrder, strtolower($b->name), $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?ServiceCatalogItemDTO
    {
        foreach ($this->forTenant($tenantId) as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        return null;
    }

    public function findByCode(string $tenantId, string $code): ?ServiceCatalogItemDTO
    {
        $code = strtolower(trim($code));
        foreach ($this->forTenant($tenantId) as $item) {
            if (strtolower($item->code) === $code) {
                return $item;
            }
        }
        return null;
    }

    public function save(ServiceCatalogItemDTO $item): void
    {
        $this->store->mutateTenant($item->tenantId, self::FILE, static function (array &$doc) use ($item): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $item->id) {
                    $doc['items'][$index] = $item->toArray();
                    return;
                }
            }
            $doc['items'][] = $item->toArray();
        }, self::DEFAULT_DOC);
    }
}
