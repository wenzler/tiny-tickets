<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ViewRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ViewDTO;

final class JsonViewRepository implements ViewRepositoryInterface
{
    private const FILE = 'views.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ViewDTO::fromArray($item);
            }
        }
        usort($out, static fn (ViewDTO $a, ViewDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?ViewDTO
    {
        foreach ($this->forTenant($tenantId) as $view) {
            if ($view->id === $id) {
                return $view;
            }
        }
        return null;
    }

    public function save(ViewDTO $view): void
    {
        $this->store->mutateTenant($view->tenantId, self::FILE, static function (array &$doc) use ($view): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $view->id) {
                    $doc['items'][$index] = $view->toArray();
                    return;
                }
            }
            $doc['items'][] = $view->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id): void {
            $doc['items'] = array_values(array_filter(
                $doc['items'] ?? [],
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id && ($item['tenantId'] ?? null) === $tenantId)
            ));
        }, self::DEFAULT_DOC);
    }
}
