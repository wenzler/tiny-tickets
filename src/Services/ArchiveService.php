<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Support\Dates;

/**
 * Moves terminal records older than the retention window into yearly archive
 * files: data/tenants/<tenantId>/archive/<year>/<type>.json. Active files stay
 * small so normal lists/searches do not decode years of closed history.
 *
 * Archived records remain readable by id; mutations are refused by the
 * relevant services. Run from CLI/cron (bin/archive-records).
 */
final class ArchiveService
{
    private const TYPES = [
        'tickets' => [
            'file' => 'tickets.json',
            'statuses' => ['closed', 'cancelled'],
            'dateFields' => ['closedAt', 'resolvedAt', 'updatedAt'],
        ],
        'changes' => [
            'file' => 'changes.json',
            'statuses' => ['completed', 'failed', 'cancelled'],
            'dateFields' => ['actualEndAt', 'cancelledAt', 'updatedAt'],
        ],
        'problems' => [
            'file' => 'problems.json',
            'statuses' => ['closed', 'cancelled'],
            'dateFields' => ['closedAt', 'cancelledAt', 'updatedAt'],
        ],
        'service_requests' => [
            'file' => 'service_requests.json',
            'statuses' => ['fulfilled', 'rejected', 'cancelled'],
            'dateFields' => ['fulfilledAt', 'cancelledAt', 'updatedAt'],
        ],
    ];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    /** @return array<string,mixed> */
    /**
     * @param string[]|null $types optional subset of core record types
     * @return array<string,mixed>
     */
    public function run(int $olderThanDays = 90, bool $dryRun = false, ?string $tenantId = null, ?array $types = null): array
    {
        if ($this->store->isReadOnly()) {
            throw new \RuntimeException('The data store is read-only; archival cannot run.');
        }
        $olderThanDays = max(0, $olderThanDays);
        $now = time();
        $cutoffTs = $now - $olderThanDays * 86400;
        $summary = ['olderThanDays' => $olderThanDays, 'dryRun' => $dryRun, 'moved' => [], 'archivedYears' => []];
        $archivedAt = Dates::now();

        $selectedTypes = self::TYPES;
        if ($types !== null) {
            $selectedTypes = array_intersect_key(self::TYPES, array_flip(array_map('strval', $types)));
            if ($selectedTypes === []) {
                return $summary;
            }
        }
        foreach ($selectedTypes as $type => $config) {
            $summary['moved'][$type] = $summary['moved'][$type] ?? 0;
        }
        $tenantIds = $tenantId !== null ? [$tenantId] : $this->store->tenantIds();
        foreach ($tenantIds as $tenantId) {
            foreach ($selectedTypes as $type => $config) {
                $file = $config['file'];
                if (!$this->store->tenantFileExists($tenantId, $file)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
                $byYear = [];
                $moveIds = [];
                foreach (($doc['items'] ?? []) as $item) {
                    if (!is_array($item) || !in_array($item['status'] ?? '', $config['statuses'], true)) {
                        continue;
                    }
                    $timestamp = '';
                    foreach ($config['dateFields'] as $field) {
                        $value = $item[$field] ?? null;
                        if (is_string($value) && $value !== '') {
                            $timestamp = $value;
                            break;
                        }
                    }
                    $ts = $timestamp !== '' ? strtotime($timestamp) : false;
                    if ($ts === false || $ts >= $cutoffTs) {
                        continue;
                    }
                    $year = substr($timestamp, 0, 4);
                    if (preg_match('/^\d{4}$/', $year) !== 1) {
                        $year = gmdate('Y', $ts);
                    }
                    $item['archivedAt'] = $archivedAt;
                    $byYear[$year][] = $item;
                    $moveIds[(string) ($item['id'] ?? '')] = true;
                }
                $count = count($moveIds);
                $summary['moved'][$type] += $count;
                if ($count === 0) {
                    continue;
                }
                foreach (array_keys($byYear) as $year) {
                    $summary['archivedYears'][$year] = true;
                }
                if ($dryRun) {
                    continue;
                }
                // Write archive files first (idempotent by id), then trim active file.
                foreach ($byYear as $year => $items) {
                    $rel = 'archive/' . $year . '/' . $type . '.json';
                    $this->store->mutateTenant($tenantId, $rel, static function (array &$archive) use ($items, $year, $type): void {
                        $archive['version'] = 1;
                        $archive['year'] = (int) $year;
                        $archive['type'] = $type;
                        $archive['items'] = is_array($archive['items'] ?? null) ? $archive['items'] : [];
                        $existing = [];
                        foreach ($archive['items'] as $existingItem) {
                            if (is_array($existingItem) && isset($existingItem['id'])) {
                                $existing[(string) $existingItem['id']] = true;
                            }
                        }
                        foreach ($items as $item) {
                            if (!isset($existing[(string) ($item['id'] ?? '')])) {
                                $archive['items'][] = $item;
                            }
                        }
                    }, ['version' => 1, 'year' => (int) $year, 'type' => $type, 'items' => []]);
                }
                $this->store->mutateTenant($tenantId, $file, static function (array &$active) use ($moveIds): void {
                    $active['items'] = array_values(array_filter(
                        is_array($active['items'] ?? null) ? $active['items'] : [],
                        static fn (mixed $item): bool => !(is_array($item) && isset($item['id']) && isset($moveIds[(string) $item['id']]))
                    ));
                }, ['version' => 1, 'items' => []]);
            }
        }
        $summary['archivedYears'] = array_keys($summary['archivedYears']);
        sort($summary['archivedYears']);
        return $summary;
    }
}
