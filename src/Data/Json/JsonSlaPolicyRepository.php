<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SlaPolicyRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SlaPolicyDTO;

final class JsonSlaPolicyRepository implements SlaPolicyRepositoryInterface
{
    private const FILE = 'sla_policies.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function findForTenant(string $tenantId): ?SlaPolicyDTO
    {
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                return SlaPolicyDTO::fromArray($item);
            }
        }
        return null;
    }

    public function save(SlaPolicyDTO $policy): void
    {
        $this->store->mutateTenant($policy->tenantId, self::FILE, static function (array &$doc) use ($policy): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $policy->tenantId) {
                    $doc['items'][$index] = $policy->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $policy->toArray();
            }
        }, self::DEFAULT_DOC);
    }
}
