<?php
declare(strict_types=1);
namespace TinyTickets\Support;

use TinyTickets\Data\Json\JsonFileStore;

/**
 * Read access to cold archived records stored under
 * data/tenants/<tenantId>/archive/<year>/<type>.json. Archival moves terminal records out of the active JSON files
 * so normal searches keep scanning only current data while details remain
 * resolvable by id.
 */
final class JsonArchiveStore
{
    public function __construct(private readonly JsonFileStore $store)
    {
    }

    /** @return array<int, array<string, mixed>> archived records for one tenant and type, newest years first */
    public function forType(string $tenantId, string $type): array
    {
        if (preg_match('/^[a-z_]+$/', $type) !== 1) {
            return [];
        }
        $root = $this->store->tenantDirectory($tenantId) . '/archive';
        $files = glob($root . '/*/' . $type . '.json') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach ($files as $file) {
            $year = basename(dirname($file));
            if (preg_match('/^\d{4}$/', $year) !== 1) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, 'archive/' . $year . '/' . $type . '.json', ['version' => 1, 'items' => []]);
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item)) {
                    $out[] = $item;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function find(string $type, string $tenantId, string $id): ?array
    {
        foreach ($this->forType($tenantId, $type) as $item) {
            if (($item['id'] ?? null) === $id) {
                return $item;
            }
        }
        return null;
    }
}
