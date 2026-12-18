<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\WorkItemDTO;

final class JsonWorkItemRepository implements WorkItemRepositoryInterface
{
    private const FILE = 'work_items.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = WorkItemDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forProject(string $tenantId, string $projectId): array
    {
        $out = [];
        foreach ($this->forTenant($tenantId) as $item) {
            if ($item->projectId === $projectId) {
                $out[] = $item;
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?WorkItemDTO
    {
        foreach ($this->forTenant($tenantId) as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        return null;
    }

    public function save(WorkItemDTO $item): void
    {
        $this->store->mutateTenant($item->tenantId, self::FILE, static function (array &$doc) use ($item): void {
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

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }
}
