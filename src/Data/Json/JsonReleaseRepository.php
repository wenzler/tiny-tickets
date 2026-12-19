<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ReleaseRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ReleaseDTO;

final class JsonReleaseRepository implements ReleaseRepositoryInterface
{
    private const FILE = 'releases.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ReleaseDTO::fromArray($item);
            }
        }
        usort($out, static fn (ReleaseDTO $a, ReleaseDTO $b): int => [$a->plannedStart, $a->id] <=> [$b->plannedStart, $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?ReleaseDTO
    {
        foreach ($this->forTenant($tenantId) as $release) {
            if ($release->id === $id) {
                return $release;
            }
        }
        return null;
    }

    public function save(ReleaseDTO $release): void
    {
        $this->store->mutateTenant($release->tenantId, self::FILE, static function (array &$doc) use ($release): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $release->id) {
                    $doc['items'][$index] = $release->toArray();
                    return;
                }
            }
            $doc['items'][] = $release->toArray();
        }, self::DEFAULT_DOC);
    }
}
