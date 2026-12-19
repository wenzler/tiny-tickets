<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\CustomerContactDTO;

final class JsonCustomerContactRepository implements CustomerContactRepositoryInterface
{
    private const FILE = 'customer_contacts.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = CustomerContactDTO::fromArray($item);
            }
        }
        usort($out, static fn (CustomerContactDTO $a, CustomerContactDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?CustomerContactDTO
    {
        foreach ($this->forTenant($tenantId) as $contact) {
            if ($contact->id === $id) {
                return $contact;
            }
        }
        return null;
    }

    public function findByEmail(string $tenantId, string $email): ?CustomerContactDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) === $email) {
                return $contact;
            }
        }
        return null;
    }

    public function save(CustomerContactDTO $contact): void
    {
        $this->store->mutateTenant($contact->tenantId, self::FILE, static function (array &$doc) use ($contact): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $contact->id) {
                    $doc['items'][$index] = $contact->toArray();
                    return;
                }
            }
            $doc['items'][] = $contact->toArray();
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
