<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;

/**
 * Offline upgrade helper for the reduced base CI option lists.
 *
 * Older releases shipped shared base entries for common locations and
 * operating systems. The current base lists only keep HQ Office / Remote /
 * home and Linux (other); specific values are tenant-managed. This service
 * scans assets and creates tenant list entries whose id/label match any
 * referenced location or operating-system value that is not already present
 * in the base list or tenant entries. Existing entries (including inactive
 * ones) are left untouched and assets are never rewritten, so the migration
 * is idempotent and preserves stored values exactly.
 */
final class CiOptionListMigrationService
{
    /** @var array<string, array{field:string, description:string}> */
    private const LIST_FIELDS = [
        'asset_locations' => [
            'field' => 'location',
            'description' => 'Migrated legacy CI location value.',
        ],
        'asset_operating_systems' => [
            'field' => 'operatingSystem',
            'description' => 'Migrated legacy operating system value.',
        ],
    ];

    /**
     * @param array<string, mixed> $optionLists Option list definitions from config/itsm/lists.json.
     * @return array{
     *   dryRun: bool,
     *   tenantsScanned: int,
     *   entriesCreated: int,
     *   locationsCreated: int,
     *   operatingSystemsCreated: int,
     *   tenantsUpdated: int,
     *   tenants: array<string, array<string, string[]>>
     * }
     */
    public function run(StorageInterface $store, array $optionLists, bool $dryRun = false): array
    {
        $baseIds = [];
        foreach (array_keys(self::LIST_FIELDS) as $listKey) {
            $baseIds[$listKey] = [];
            $base = $optionLists[$listKey]['base'] ?? [];
            if (!is_array($base)) {
                continue;
            }
            foreach ($base as $entry) {
                if (is_array($entry) && isset($entry['id']) && (string) $entry['id'] !== '') {
                    $baseIds[$listKey][(string) $entry['id']] = true;
                }
            }
        }

        $summary = [
            'dryRun' => $dryRun,
            'tenantsScanned' => 0,
            'entriesCreated' => 0,
            'locationsCreated' => 0,
            'operatingSystemsCreated' => 0,
            'tenantsUpdated' => 0,
            'tenants' => [],
        ];
        $now = gmdate('Y-m-d\TH:i:s\Z');

        foreach ($store->tenantIds() as $tenantId) {
            $summary['tenantsScanned']++;
            if (!$store->tenantFileExists($tenantId, 'assets.json')) {
                continue;
            }
            $assetsDoc = $store->readTenant($tenantId, 'assets.json', ['version' => 1, 'items' => []]);
            $assets = is_array($assetsDoc['items'] ?? null) ? $assetsDoc['items'] : [];
            $needed = [];
            foreach ($assets as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                foreach (self::LIST_FIELDS as $listKey => $spec) {
                    $value = $asset[$spec['field']] ?? null;
                    if (!is_string($value) || trim($value) === '') {
                        continue;
                    }
                    if (isset($baseIds[$listKey][$value])) {
                        continue;
                    }
                    $needed[$listKey][$value] = true;
                }
            }
            if ($needed === []) {
                continue;
            }

            $appendEntries = function (array &$doc) use ($tenantId, $needed, $baseIds, $now): array {
                $doc['version'] = (int) ($doc['version'] ?? 1);
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $existing = [];
                foreach ($doc['items'] as $item) {
                    if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId && isset($item['listKey'], $item['id'])) {
                        $existing[(string) $item['listKey']][(string) $item['id']] = true;
                    }
                }
                $added = [];
                foreach (self::LIST_FIELDS as $listKey => $spec) {
                    foreach (array_keys($needed[$listKey] ?? []) as $value) {
                        if (isset($baseIds[$listKey][$value]) || isset($existing[$listKey][$value])) {
                            continue;
                        }
                        $doc['items'][] = [
                            'id' => $value,
                            'tenantId' => $tenantId,
                            'listKey' => $listKey,
                            'label' => $value,
                            'description' => $spec['description'],
                            'active' => true,
                            'icon' => '',
                            'color' => '',
                            'sortOrder' => 100,
                            'createdAt' => $now,
                            'updatedAt' => $now,
                        ];
                        $existing[$listKey][$value] = true;
                        $added[$listKey][] = $value;
                    }
                }
                return $added;
            };

            if ($dryRun) {
                $doc = $store->readTenant($tenantId, 'tenant_value_lists.json', ['version' => 1, 'items' => []]);
                $added = $appendEntries($doc);
            } else {
                $added = $store->mutateTenant(
                    $tenantId,
                    'tenant_value_lists.json',
                    $appendEntries,
                    ['version' => 1, 'items' => []]
                );
            }

            $created = 0;
            foreach ($added as $listKey => $values) {
                $created += count($values);
                $summary['tenants'][$tenantId][$listKey] = $values;
            }
            if ($created === 0) {
                continue;
            }
            $summary['entriesCreated'] += $created;
            $summary['locationsCreated'] += count($added['asset_locations'] ?? []);
            $summary['operatingSystemsCreated'] += count($added['asset_operating_systems'] ?? []);
            if (!$dryRun) {
                $summary['tenantsUpdated']++;
            }
        }

        return $summary;
    }
}
