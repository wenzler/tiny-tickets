<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Privacy\PrivacyPayload;
use TinyTickets\Support\Dates;

/**
 * Reusable document-backed lifecycle/archive provider.
 *
 * Handles the standard stage-1/stage-2 package and restore lifecycle for
 * record-oriented collections; apps provide only row loading/removal/restore,
 * eligibility and optional anonymisation hooks.
 */
class DocumentArchiveProvider implements ArchiveObjectProviderInterface
{
    private ?Stage1PackageStore $packageStore = null;

    /**
     * @param array<string, array{
     *   meta:array<string,mixed>,
     *   load:callable(string):array<int,array<string,mixed>>,
     *   remove:callable(string, string):void,
     *   restore:callable(string, array<string,mixed>):void,
     *   eligible:callable(array<string,mixed>, int):?string,
     *   label:callable(array<string,mixed>):string,
     *   anonymise?:callable(array<string,mixed>):array<string,mixed>,
     *   active?:callable(string):array<int,array<string,mixed>>
     * }> $types
     */
    public function __construct(
        private readonly string $id,
        private readonly StorageInterface $store,
        private readonly array $types,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function objectTypes(): array
    {
        $out = [];
        foreach ($this->types as $objectType => $config) {
            $out[(string) $objectType] = $config['meta'];
        }
        return $out;
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        return isset($this->types[$objectType]) ? count(($this->types[$objectType]['load'])($tenantId)) : 0;
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return isset($this->types[$objectType]) ? $this->library($tenantId)->count($tenantId, $objectType) : 0;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        if (!isset($this->types[$objectType])) {
            return ['moved' => 0, 'entries' => [], 'errors' => [], 'archivedYears' => []];
        }
        $config = $this->types[$objectType];
        $cutoff = time() - max(1, $ageDays) * 86400;
        $moved = 0;
        $years = [];
        foreach (($config['load'])($tenantId) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $stamp = ($config['eligible'])($row, $ageDays);
            if ($stamp === null || $stamp === '') {
                continue;
            }
            $ts = strtotime($stamp);
            if ($ts === false || $ts >= $cutoff) {
                continue;
            }
            $moved++;
            $year = gmdate('Y', $ts);
            $years[$year] = true;
            if ($dryRun) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $this->library($tenantId)->save($tenantId, $objectType, $id, $row, [
                'label' => ($config['label'])($row),
                'archivedAt' => Dates::now(),
                'archiveYear' => $year,
            ]);
            ($config['remove'])($tenantId, $id);
        }
        return ['moved' => $moved, 'entries' => [], 'errors' => [], 'archivedYears' => array_keys($years)];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        return isset($this->types[$objectType]) ? $this->library($tenantId)->entries($tenantId, $objectType) : [];
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        return isset($this->types[$objectType]) ? $this->library($tenantId)->find($tenantId, $objectType, $entryId) : null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if (isset($this->types[$objectType])) {
            $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, $meta);
        }
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if (isset($this->types[$objectType])) {
            $this->library($tenantId)->remove($tenantId, $objectType, $entryId);
        }
    }

    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array
    {
        $entry = $this->findStage1Entry($tenantId, $objectType, $entryId);
        if ($entry === null) {
            throw HttpException::notFound('Archived entry not found.', 'archive_entry_not_found');
        }
        $summary = [
            'objectType' => $objectType, 'objectId' => $entry['objectId'], 'label' => $entry['label'],
            'archiveYear' => $entry['archiveYear'], 'checksum' => $entry['checksum'], 'dryRun' => $dryRun,
        ];
        if ($dryRun || !isset($this->types[$objectType])) {
            return $summary;
        }
        ($this->types[$objectType]['restore'])($tenantId, is_array($entry['payload'] ?? null) ? $entry['payload'] : []);
        $this->removeStage1Entry($tenantId, $objectType, $entryId);
        return $summary;
    }

    public function stage2Package(string $tenantId, string $objectType, array $entry): array
    {
        return [
            'format' => 'tiny-tickets-archive-package-v1',
            'version' => 1,
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $entry['objectId'],
            'label' => $entry['label'],
            'archiveYear' => $entry['archiveYear'],
            'archivedAt' => $entry['archivedAt'],
            'stage1EnteredAt' => $entry['stage1EnteredAt'],
            'payload' => $entry['payload'],
        ];
    }

    public function storeStage2Package(string $tenantId, string $objectType, array $package): void
    {
        $payload = is_array($package['payload'] ?? null) ? $package['payload'] : [];
        $entryId = (string) ($package['objectId'] ?? '');
        if (!isset($this->types[$objectType]) || $entryId === '' || $payload === []) {
            throw HttpException::conflict('The stage-2 archive package is invalid.', 'archive_stage2_integrity_failed');
        }
        $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, [
            'objectId' => $entryId,
            'label' => (string) ($package['label'] ?? $entryId),
            'archivedAt' => (string) ($package['archivedAt'] ?? Dates::now()),
            'stage1EnteredAt' => (string) ($package['stage1EnteredAt'] ?? ($package['archivedAt'] ?? Dates::now())),
            'archiveYear' => (string) ($package['archiveYear'] ?? gmdate('Y')),
        ]);
    }

    public function anonymisePayload(string $tenantId, string $objectType, array $payload): array
    {
        $hook = $this->types[$objectType]['anonymise'] ?? null;
        if (is_callable($hook)) {
            return $hook($payload);
        }
        return ArchivePayloadAnonymizer::anonymise($payload);
    }

    public function anonymisePackage(string $tenantId, string $objectType, array $package): array
    {
        if (is_array($package['payload'] ?? null)) {
            $package['payload'] = $this->anonymisePayload($tenantId, $objectType, $package['payload']);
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
        $hook = $this->types[$objectType]['active'] ?? null;
        return isset($this->types[$objectType]) && is_callable($hook) ? $hook($tenantId) : [];
    }

    private function library(string $tenantId): Stage1PackageStore
    {
        return $this->packageStore ??= new Stage1PackageStore($this->store);
    }
}
