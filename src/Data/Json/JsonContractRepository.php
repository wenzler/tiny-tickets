<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ContractDTO;

final class JsonContractRepository implements ContractRepositoryInterface
{
    private const FILE = 'customer_contracts.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ContractDTO::fromArray($item);
            }
        }
        usort($out, static fn (ContractDTO $a, ContractDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?ContractDTO
    {
        foreach ($this->forTenant($tenantId) as $contract) {
            if ($contract->id === $id) {
                return $contract;
            }
        }
        return null;
    }

    public function save(ContractDTO $contract): void
    {
        $this->store->mutateTenant($contract->tenantId, self::FILE, static function (array &$doc) use ($contract): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $contract->id) {
                    $doc['items'][$index] = $contract->toArray();
                    return;
                }
            }
            $doc['items'][] = $contract->toArray();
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
