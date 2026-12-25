<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/** Append-only tenant log for declarative domain event audit projections. */
final class DomainAuditService
{
    public const FILE = 'domain_audit.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const MAX_ENTRIES = 2000;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function rowsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(
            (string) ($b['at'] ?? '') . '|' . (string) ($b['id'] ?? ''),
            (string) ($a['at'] ?? '') . '|' . (string) ($a['id'] ?? '')
        ));
        return $rows;
    }

    /** @param array<string,mixed> $entry */
    public function record(string $tenantId, array $entry, ?string $dedupeKey = null): ?array
    {
        if ($this->readOnly || trim($tenantId) === '') {
            return null;
        }
        $saved = null;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $entry, $dedupeKey, &$saved): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            if ($dedupeKey !== null && $dedupeKey !== '') {
                foreach ($items as $row) {
                    if (is_array($row) && ($row['tenantId'] ?? '') === $tenantId && ($row['dedupeKey'] ?? null) === $dedupeKey) {
                        $saved = $row;
                        return;
                    }
                }
            }
            $saved = array_merge($entry, [
                'id' => (string) ($entry['id'] ?? Ids::new('daud')),
                'tenantId' => $tenantId,
                'at' => (string) ($entry['at'] ?? Dates::now()),
                'dedupeKey' => $dedupeKey,
            ]);
            $items[] = $saved;
            if (count($items) > self::MAX_ENTRIES) {
                $items = array_slice($items, -self::MAX_ENTRIES);
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
        return is_array($saved) ? $saved : null;
    }
}
