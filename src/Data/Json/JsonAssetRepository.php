<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AssetDTO;

final class JsonAssetRepository implements AssetRepositoryInterface
{
    private const FILE = 'assets.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = AssetDTO::fromArray($item);
            }
        }
        usort($out, static fn (AssetDTO $a, AssetDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?AssetDTO
    {
        foreach ($this->forTenant($tenantId) as $asset) {
            if ($asset->id === $id) {
                return $asset;
            }
        }
        return null;
    }

    public function save(AssetDTO $asset): void
    {
        $this->store->mutateTenant($asset->tenantId, self::FILE, static function (array &$doc) use ($asset): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $asset->id) {
                    $doc['items'][$index] = $asset->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $asset->toArray();
            }
        }, self::DEFAULT_DOC);
    }
}
