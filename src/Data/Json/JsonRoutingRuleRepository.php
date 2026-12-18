<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\RoutingRuleRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\RoutingRuleDTO;

final class JsonRoutingRuleRepository implements RoutingRuleRepositoryInterface
{
    private const FILE = 'routing_rules.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = RoutingRuleDTO::fromArray($item);
            }
        }
        usort($out, static function (RoutingRuleDTO $a, RoutingRuleDTO $b): int {
            return [$a->order, $a->createdAt, $a->id] <=> [$b->order, $b->createdAt, $b->id];
        });
        return $out;
    }

    public function find(string $tenantId, string $id): ?RoutingRuleDTO
    {
        foreach ($this->forTenant($tenantId) as $rule) {
            if ($rule->id === $id) {
                return $rule;
            }
        }
        return null;
    }

    public function save(RoutingRuleDTO $rule): void
    {
        $this->store->mutateTenant($rule->tenantId, self::FILE, static function (array &$doc) use ($rule): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $rule->id) {
                    $doc['items'][$index] = $rule->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $rule->toArray();
            }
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
