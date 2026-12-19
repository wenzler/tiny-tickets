<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\CustomerOrganisationRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\CustomerOrganisationDTO;

final class JsonCustomerOrganisationRepository implements CustomerOrganisationRepositoryInterface
{
    private const FILE = 'customer_organisations.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = CustomerOrganisationDTO::fromArray($item);
            }
        }
        usort($out, static fn (CustomerOrganisationDTO $a, CustomerOrganisationDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?CustomerOrganisationDTO
    {
        foreach ($this->forTenant($tenantId) as $org) {
            if ($org->id === $id) {
                return $org;
            }
        }
        return null;
    }

    public function save(CustomerOrganisationDTO $organisation): void
    {
        $this->store->mutateTenant($organisation->tenantId, self::FILE, static function (array &$doc) use ($organisation): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $organisation->id) {
                    $doc['items'][$index] = $organisation->toArray();
                    return;
                }
            }
            $doc['items'][] = $organisation->toArray();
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
