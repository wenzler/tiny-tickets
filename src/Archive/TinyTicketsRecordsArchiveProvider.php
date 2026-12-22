<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Services\ArchiveService;
use TinyTickets\Support\Dates;

/** Tiny Tickets core ITSM records archive provider (incidents, changes, problems, service requests). */
final class TinyTicketsRecordsArchiveProvider implements ArchiveObjectProviderInterface
{
    private const TYPES = [
        'tickets' => ['file' => 'tickets.json', 'label' => 'Incidents', 'description' => 'Closed/cancelled incidents move into the yearly tenant archive.'],
        'changes' => ['file' => 'changes.json', 'label' => 'Changes', 'description' => 'Completed/failed/cancelled changes move into the yearly tenant archive.'],
        'problems' => ['file' => 'problems.json', 'label' => 'Problems', 'description' => 'Closed/cancelled problems move into the yearly tenant archive.'],
        'service_requests' => ['file' => 'service_requests.json', 'label' => 'Service requests', 'description' => 'Fulfilled/rejected/cancelled requests move into the yearly tenant archive.'],
    ];
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ArchiveService $recordsArchive,
    ) {
    }

    public function id(): string
    {
        return 'tiny_tickets';
    }

    public function objectTypes(): array
    {
        $out = [];
        foreach (self::TYPES as $type => $row) {
            $out[$type] = [
                'label' => $row['label'],
                'description' => $row['description'],
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'record',
            ];
        }
        return $out;
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        if (!isset(self::TYPES[$objectType])) {
            return 0;
        }
        $doc = $this->store->readTenant($tenantId, self::TYPES[$objectType]['file'], self::DEFAULT_DOC);
        return count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        if (!isset(self::TYPES[$objectType])) {
            return 0;
        }
        $count = 0;
        foreach ($this->store->tenantArchiveFiles($tenantId, $objectType) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, self::DEFAULT_DOC);
            $count += count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
        }
        return $count;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        if (!isset(self::TYPES[$objectType])) {
            return ['moved' => 0, 'entries' => [], 'errors' => [], 'archivedYears' => []];
        }
        $result = $this->recordsArchive->run($ageDays, $dryRun, $tenantId, [$objectType]);
        return [
            'moved' => (int) ($result['moved'][$objectType] ?? 0),
            'entries' => [],
            'errors' => [],
            'archivedYears' => array_values(array_map('strval', (array) ($result['archivedYears'] ?? []))),
        ];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        if (!isset(self::TYPES[$objectType])) {
            return [];
        }
        $out = [];
        foreach ($this->store->tenantArchiveFiles($tenantId, $objectType) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, self::DEFAULT_DOC);
            $year = preg_match('#^archive/(\d{4})/#', $rel, $m) === 1 ? $m[1] : gmdate('Y');
            foreach (($doc['items'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = (string) ($item['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $archivedAt = (string) ($item['archivedAt'] ?? '');
                $out[] = [
                    'id' => $id,
                    'objectType' => $objectType,
                    'objectId' => $id,
                    'label' => (string) ($item['reference'] ?? $item['number'] ?? $id),
                    'archivedAt' => $archivedAt,
                    'stage1EnteredAt' => $archivedAt,
                    'archiveYear' => $year,
                    'checksum' => hash('sha256', json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
                    'anonymisedAt' => isset($item['anonymisedAt']) && $item['anonymisedAt'] !== '' ? (string) $item['anonymisedAt'] : null,
                    'payload' => $item,
                ];
            }
        }
        return $out;
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        foreach ($this->stage1Entries($tenantId, $objectType) as $entry) {
            if ($entry['id'] === $entryId || $entry['objectId'] === $entryId) {
                return $entry;
            }
        }
        return null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if (!isset(self::TYPES[$objectType])) {
            return;
        }
        $record = $payload;
        if (!isset($record['id']) || $record['id'] === '') {
            $record['id'] = $entryId;
        }
        if (!isset($record['tenantId']) || $record['tenantId'] === '') {
            $record['tenantId'] = $tenantId;
        }
        if (isset($meta['archivedAt']) && $meta['archivedAt'] !== '') {
            $record['archivedAt'] = (string) $meta['archivedAt'];
        }
        if (array_key_exists('anonymisedAt', $meta)) {
            if ($meta['anonymisedAt'] !== null && $meta['anonymisedAt'] !== '') {
                $record['anonymisedAt'] = (string) $meta['anonymisedAt'];
            } else {
                unset($record['anonymisedAt']);
            }
        }
        $year = (string) ($meta['archiveYear'] ?? '');
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            $stamp = (string) ($record['archivedAt'] ?? $meta['archivedAt'] ?? 'now');
            $year = gmdate('Y', strtotime($stamp) ?: time());
        }
        $rel = 'archive/' . $year . '/' . $objectType . '.json';
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($record, $year, $objectType): void {
            $doc['version'] = 1;
            $doc['year'] = (int) $year;
            $doc['type'] = $objectType;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && (string) ($existing['id'] ?? '') === (string) ($record['id'] ?? '')) {
                    $doc['items'][$index] = $record;
                    return;
                }
            }
            $doc['items'][] = $record;
        }, ['version' => 1, 'year' => (int) $year, 'type' => $objectType, 'items' => []]);
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if (!isset(self::TYPES[$objectType])) {
            return;
        }
        foreach ($this->store->tenantArchiveFiles($tenantId, $objectType) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, self::DEFAULT_DOC);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $filtered = array_values(array_filter($items, static fn (mixed $item): bool => !(is_array($item) && (string) ($item['id'] ?? '') === $entryId)));
            if (count($filtered) === count($items)) {
                continue;
            }
            $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($filtered): void {
                $target['items'] = $filtered;
            }, ['version' => 1, 'items' => []]);
        }
    }

    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array
    {
        $entry = $this->findStage1Entry($tenantId, $objectType, $entryId);
        if ($entry === null) {
            throw HttpException::notFound('Archived entry not found.', 'archive_entry_not_found');
        }
        $summary = [
            'objectType' => $objectType,
            'objectId' => $entry['objectId'],
            'label' => $entry['label'],
            'archiveYear' => $entry['archiveYear'],
            'checksum' => $entry['checksum'],
            'dryRun' => $dryRun,
            'alreadyActive' => false,
        ];
        if ($dryRun) {
            return $summary;
        }
        $file = self::TYPES[$objectType]['file'] ?? ($objectType . '.json');
        $record = $entry['payload'];
        unset($record['archivedAt']);
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($record): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && (string) ($existing['id'] ?? '') === (string) ($record['id'] ?? '')) {
                    $doc['items'][$index] = $record;
                    return;
                }
            }
            $doc['items'][] = $record;
        }, self::DEFAULT_DOC);
        $this->removeStage1Entry($tenantId, $objectType, $entryId);
        return $summary;
    }

    public function stage2Package(string $tenantId, string $objectType, array $entry): array
    {
        return [
            'format' => 'tiny-tickets-archived-record-v1',
            'version' => 1,
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $entry['objectId'],
            'archiveYear' => $entry['archiveYear'],
            'archivedAt' => $entry['archivedAt'],
            'record' => $entry['payload'],
        ];
    }

    public function storeStage2Package(string $tenantId, string $objectType, array $package): void
    {
        $record = is_array($package['record'] ?? null) ? $package['record'] : [];
        $recordId = (string) ($record['id'] ?? $package['objectId'] ?? '');
        if ($recordId === '' || $record === []) {
            throw HttpException::conflict('The stage-2 record package is invalid.', 'archive_stage2_integrity_failed');
        }
        $this->saveStage1Entry($tenantId, $objectType, $recordId, $record, [
            'objectId' => (string) ($package['objectId'] ?? $recordId),
            'label' => (string) ($record['reference'] ?? $record['number'] ?? $recordId),
            'archivedAt' => (string) ($package['archivedAt'] ?? $record['archivedAt'] ?? Dates::now()),
            'archiveYear' => (string) ($package['archiveYear'] ?? gmdate('Y')),
        ]);
    }

    public function anonymisePayload(string $tenantId, string $objectType, array $payload): array
    {
        return ArchivePayloadAnonymizer::anonymise($payload);
    }

    public function anonymisePackage(string $tenantId, string $objectType, array $package): array
    {
        if (is_array($package['record'] ?? null)) {
            $package['record'] = ArchivePayloadAnonymizer::anonymise($package['record']);
        } else {
            $package = ArchivePayloadAnonymizer::anonymise($package);
        }
        $package['anonymisedAt'] = Dates::now();
        return $package;
    }

    public function resealPackage(string $tenantId, string $objectType, array $package): array
    {
        return $package;
    }

    public function activePayloads(string $tenantId, string $objectType): array
    {
        if (!isset(self::TYPES[$objectType])) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::TYPES[$objectType]['file'], self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
