<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Support\Dates;

/** Work Plaza product/subscription inventory archive provider. */
final class WorkPlazaArchiveProvider implements ArchiveObjectProviderInterface
{
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private ?Stage1PackageStore $packageStore = null;

    public function __construct(
        private readonly WorkPlazaInventoryService $inventory,
        private readonly StorageInterface $store,
    ) {
    }

    public function id(): string
    {
        return 'work_plaza';
    }

    public function objectTypes(): array
    {
        return [
            'work_plaza_products' => [
                'label' => 'Work Plaza product inventory',
                'description' => 'Removed Work Plaza user product/subscription inventory lines move into the yearly tenant archive. Work Plaza service requests follow the Tiny Tickets service_requests policy.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'record',
            ],
        ];
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        return $objectType === 'work_plaza_products' ? count($this->inventory->allForTenant($tenantId)) : 0;
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return $objectType === 'work_plaza_products' ? $this->library($tenantId)->count($tenantId, $objectType) : 0;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        if ($objectType !== 'work_plaza_products') {
            return ['moved' => 0, 'entries' => [], 'errors' => [], 'archivedYears' => []];
        }
        $cutoff = time() - max(1, $ageDays) * 86400;
        $moved = 0;
        $years = [];
        $removeIds = [];
        foreach ($this->inventory->allForTenant($tenantId) as $product) {
            if ($product->status !== 'removed') {
                continue;
            }
            $ts = strtotime($product->updatedAt !== '' ? $product->updatedAt : ($product->removedAt ?? ''));
            if ($ts === false || $ts >= $cutoff) {
                continue;
            }
            $moved++;
            $year = gmdate('Y', $ts);
            $years[$year] = true;
            if ($dryRun) {
                continue;
            }
            $this->library($tenantId)->save($tenantId, $objectType, $product->id, $product->toArray(), [
                'label' => trim($product->offeringName . ' · ' . $product->productKey, ' ·'),
                'archivedAt' => Dates::now(),
                'archiveYear' => $year,
            ]);
            $removeIds[$product->id] = true;
        }
        if ($removeIds !== []) {
            $this->store->mutateTenant($tenantId, WorkPlazaInventoryService::FILE, static function (array &$doc) use ($removeIds): void {
                $doc['version'] = 1;
                $doc['items'] = array_values(array_filter(
                    is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    static fn (mixed $row): bool => !(is_array($row) && isset($removeIds[(string) ($row['id'] ?? '')]))
                ));
            }, self::DEFAULT_DOC);
        }
        return ['moved' => $moved, 'entries' => [], 'errors' => [], 'archivedYears' => array_keys($years)];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        return $objectType === 'work_plaza_products' ? $this->library($tenantId)->entries($tenantId, $objectType) : [];
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        return $objectType === 'work_plaza_products' ? $this->library($tenantId)->find($tenantId, $objectType, $entryId) : null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if ($objectType === 'work_plaza_products') {
            $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, $meta);
        }
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if ($objectType === 'work_plaza_products') {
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
        if ($dryRun) {
            return $summary;
        }
        $this->inventory->save(WorkPlazaProductDTO::fromArray($entry['payload']));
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
        if ($entryId === '' || $payload === []) {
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
        $clean = ArchivePayloadAnonymizer::anonymise($payload);
        $clean['userName'] = 'Anonymised person';
        $clean['userEmail'] = 'anonymised@redacted.invalid';
        return $clean;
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
        return [];
    }

    private function library(string $tenantId): Stage1PackageStore
    {
        return $this->packageStore ??= new Stage1PackageStore($this->store);
    }
}
