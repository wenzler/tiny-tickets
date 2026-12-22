<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Support\Dates;

/**
 * Shared stage-1 JSON package storage for providers whose records are archived
 * as self-contained aggregate payloads under archive/<year>/<objectType>.json.
 * Each item is an entry envelope with provider payload and checksum.
 */
final class Stage1PackageStore
{
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    /** @return array<int,array<string,mixed>> */
    public function entries(string $tenantId, string $objectType): array
    {
        $entries = [];
        foreach ($this->store->tenantArchiveFiles($tenantId, $objectType) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
            $year = preg_match('#^archive/(\d{4})/#', $rel, $m) === 1 ? $m[1] : gmdate('Y');
            foreach (($doc['items'] ?? []) as $item) {
                if (!is_array($item) || ($item['tenantId'] ?? $tenantId) !== $tenantId) {
                    continue;
                }
                $entryId = (string) ($item['id'] ?? $item['objectId'] ?? '');
                if ($entryId === '') {
                    continue;
                }
                $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
                $entries[] = [
                    'id' => $entryId,
                    'objectType' => $objectType,
                    'objectId' => (string) ($item['objectId'] ?? $entryId),
                    'label' => (string) ($item['label'] ?? $entryId),
                    'archivedAt' => (string) ($item['archivedAt'] ?? ''),
                    'stage1EnteredAt' => (string) ($item['stage1EnteredAt'] ?? ($item['archivedAt'] ?? '')),
                    'archiveYear' => (string) ($item['archiveYear'] ?? $year),
                    'checksum' => (string) ($item['checksum'] ?? hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '')),
                    'anonymisedAt' => isset($item['anonymisedAt']) && $item['anonymisedAt'] !== '' ? (string) $item['anonymisedAt'] : null,
                    'payload' => $payload,
                ];
            }
        }
        return $entries;
    }

    /** @return array<string,mixed>|null */
    public function find(string $tenantId, string $objectType, string $entryId): ?array
    {
        foreach ($this->entries($tenantId, $objectType) as $entry) {
            if ($entry['id'] === $entryId || $entry['objectId'] === $entryId) {
                return $entry;
            }
        }
        return null;
    }

    public function count(string $tenantId, string $objectType): int
    {
        return count($this->entries($tenantId, $objectType));
    }

    /** @param array<string,mixed> $payload @param array<string,mixed> $meta */
    public function save(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        $year = (string) ($meta['archiveYear'] ?? '');
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            $year = gmdate('Y', strtotime((string) ($meta['archivedAt'] ?? 'now')) ?: time());
        }
        $now = Dates::now();
        $archivedAt = (string) ($meta['archivedAt'] ?? $now);
        $stage1EnteredAt = (string) ($meta['stage1EnteredAt'] ?? $archivedAt);
        $row = [
            'id' => $entryId,
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => (string) ($meta['objectId'] ?? $entryId),
            'label' => (string) ($meta['label'] ?? $entryId),
            'archivedAt' => $archivedAt,
            'stage1EnteredAt' => $stage1EnteredAt,
            'archiveYear' => $year,
            'checksum' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
            'anonymisedAt' => isset($meta['anonymisedAt']) && $meta['anonymisedAt'] !== null ? (string) $meta['anonymisedAt'] : null,
            'payload' => $payload,
        ];
        $rel = 'archive/' . $year . '/' . $objectType . '.json';
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($row, $year, $objectType, $entryId): void {
            $doc['version'] = 1;
            $doc['year'] = (int) $year;
            $doc['type'] = $objectType;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ((string) ($existing['id'] ?? '') === $entryId || (string) ($existing['objectId'] ?? '') === $row['objectId'])) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
        }, ['version' => 1, 'year' => (int) $year, 'type' => $objectType, 'items' => []]);
    }

    public function remove(string $tenantId, string $objectType, string $entryId): void
    {
        foreach ($this->store->tenantArchiveFiles($tenantId, $objectType) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, self::DEFAULT_DOC);
            $before = count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
            $items = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && ((string) ($row['id'] ?? '') === $entryId || (string) ($row['objectId'] ?? '') === $entryId))
            ));
            if (count($items) === $before) {
                continue;
            }
            $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($items): void {
                $target['items'] = $items;
            }, ['version' => 1, 'items' => []]);
        }
    }
}
