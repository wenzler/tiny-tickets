<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Dto\GroupDTO;

final class JsonGroupRepository implements GroupRepositoryInterface
{
    private const FILE = 'groups.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = GroupDTO::fromArray($item);
            }
        }
        usort($out, static fn (GroupDTO $a, GroupDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $out;
    }

    public function find(string $tenantId, string $id): ?GroupDTO
    {
        foreach ($this->forTenant($tenantId) as $group) {
            if ($group->id === $id) {
                return $group;
            }
        }
        return null;
    }

    public function save(GroupDTO $group): void
    {
        $this->store->mutateTenant($group->tenantId, self::FILE, static function (array &$doc) use ($group): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $group->id) {
                    $doc['items'][$index] = $group->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $group->toArray();
            }
        }, self::DEFAULT_DOC);
    }

    public function claimRoundRobinIndex(string $tenantId, string $groupId, int $memberCount): int
    {
        if ($memberCount < 1) {
            return 0;
        }
        return (int) $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $groupId, $memberCount): int {
            foreach (($doc['items'] ?? []) as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $groupId && ($item['tenantId'] ?? null) === $tenantId) {
                    $cursor = max(0, (int) ($item['routingCursor'] ?? 0));
                    $doc['items'][$index]['routingCursor'] = $cursor + 1;
                    return $cursor % $memberCount;
                }
            }
            throw new RuntimeException('Support group not found for round-robin routing.');
        }, self::DEFAULT_DOC);
    }
}
