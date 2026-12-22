<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\CustomerSiteRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\CustomerSiteDTO;

final class JsonCustomerSiteRepository implements CustomerSiteRepositoryInterface
{
    private const FILE = 'customer_sites.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = CustomerSiteDTO::fromArray($item);
            }
        }
        usort($out, static fn (CustomerSiteDTO $a, CustomerSiteDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?CustomerSiteDTO
    {
        foreach ($this->forTenant($tenantId) as $site) {
            if ($site->id === $id) {
                return $site;
            }
        }
        return null;
    }

    public function save(CustomerSiteDTO $site): void
    {
        $this->store->mutateTenant($site->tenantId, self::FILE, static function (array &$doc) use ($site): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $site->id) {
                    $doc['items'][$index] = $site->toArray();
                    return;
                }
            }
            $doc['items'][] = $site->toArray();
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
