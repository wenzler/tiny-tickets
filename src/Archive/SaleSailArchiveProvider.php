<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\Support\Dates;

/** Sale Sail closed CRM leads, opportunities and offers archive provider. */
final class SaleSailArchiveProvider implements ArchiveObjectProviderInterface
{
    private ?Stage1PackageStore $packageStore = null;

    public function __construct(
        private readonly SaleSailRepositoryInterface $repo,
        private readonly StorageInterface $store,
    ) {
    }

    public function id(): string
    {
        return 'sale_sail';
    }

    public function objectTypes(): array
    {
        return [
            'sale_sail_leads' => [
                'label' => 'Sale Sail leads',
                'description' => 'Converted or disqualified Sale Sail leads move into the yearly tenant archive.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'record',
            ],
            'sale_sail_opportunities' => [
                'label' => 'Sale Sail opportunities',
                'description' => 'Won or lost Sale Sail opportunities move into the yearly tenant archive.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'record',
            ],
            'sale_sail_offers' => [
                'label' => 'Sale Sail offers',
                'description' => 'Accepted, declined or superseded Sale Sail offers move into the yearly tenant archive.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'record',
            ],
        ];
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        return match ($objectType) {
            'sale_sail_leads' => count($this->repo->leadsForTenant($tenantId)),
            'sale_sail_opportunities' => count($this->repo->opportunitiesForTenant($tenantId)),
            'sale_sail_offers' => count($this->repo->offersForTenant($tenantId)),
            default => 0,
        };
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return in_array($objectType, ['sale_sail_leads', 'sale_sail_opportunities', 'sale_sail_offers'], true)
            ? $this->library($tenantId)->count($tenantId, $objectType)
            : 0;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        $cutoff = time() - max(1, $ageDays) * 86400;
        $moved = 0;
        $years = [];
        if ($objectType === 'sale_sail_leads') {
            foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
                if (!in_array($lead->status, ['converted', 'disqualified'], true)) {
                    continue;
                }
                $ts = strtotime($lead->updatedAt !== '' ? $lead->updatedAt : $lead->createdAt);
                if ($ts === false || $ts >= $cutoff) {
                    continue;
                }
                $moved++;
                $year = gmdate('Y', $ts);
                $years[$year] = true;
                if ($dryRun) { continue; }
                $this->library($tenantId)->save($tenantId, $objectType, $lead->id, $lead->toArray(), [
                    'label' => trim($lead->companyName, ' ·'),
                    'archivedAt' => Dates::now(), 'archiveYear' => $year,
                ]);
                $this->repo->deleteLead($tenantId, $lead->id);
            }
        } elseif ($objectType === 'sale_sail_opportunities') {
            foreach ($this->repo->opportunitiesForTenant($tenantId) as $opp) {
                if (!in_array($opp->stage, ['won', 'lost'], true)) {
                    continue;
                }
                $stamp = $opp->closedAt !== null && $opp->closedAt !== '' ? $opp->closedAt : $opp->updatedAt;
                $ts = strtotime($stamp !== '' ? $stamp : $opp->createdAt);
                if ($ts === false || $ts >= $cutoff) {
                    continue;
                }
                $moved++;
                $year = gmdate('Y', $ts);
                $years[$year] = true;
                if ($dryRun) { continue; }
                $this->library($tenantId)->save($tenantId, $objectType, $opp->id, $opp->toArray(), [
                    'label' => $opp->name,
                    'archivedAt' => Dates::now(), 'archiveYear' => $year,
                ]);
                $this->repo->deleteOpportunity($tenantId, $opp->id);
            }
        } elseif ($objectType === 'sale_sail_offers') {
            foreach ($this->repo->offersForTenant($tenantId) as $offer) {
                if (!in_array($offer->status, ['accepted', 'declined', 'superseded'], true)) {
                    continue;
                }
                $ts = strtotime($offer->updatedAt !== '' ? $offer->updatedAt : $offer->createdAt);
                if ($ts === false || $ts >= $cutoff) {
                    continue;
                }
                $moved++;
                $year = gmdate('Y', $ts);
                $years[$year] = true;
                if ($dryRun) { continue; }
                $this->library($tenantId)->save($tenantId, $objectType, $offer->id, $offer->toArray(), [
                    'label' => $offer->title,
                    'archivedAt' => Dates::now(), 'archiveYear' => $year,
                ]);
                $this->repo->deleteOffer($tenantId, $offer->id);
            }
        }
        return ['moved' => $moved, 'entries' => [], 'errors' => [], 'archivedYears' => array_keys($years)];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        return in_array($objectType, ['sale_sail_leads', 'sale_sail_opportunities', 'sale_sail_offers'], true)
            ? $this->library($tenantId)->entries($tenantId, $objectType)
            : [];
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        return in_array($objectType, ['sale_sail_leads', 'sale_sail_opportunities', 'sale_sail_offers'], true)
            ? $this->library($tenantId)->find($tenantId, $objectType, $entryId)
            : null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if (in_array($objectType, ['sale_sail_leads', 'sale_sail_opportunities', 'sale_sail_offers'], true)) {
            $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, $meta);
        }
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if (in_array($objectType, ['sale_sail_leads', 'sale_sail_opportunities', 'sale_sail_offers'], true)) {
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
        $payload = $entry['payload'];
        if ($objectType === 'sale_sail_leads') {
            $this->repo->saveLead(SaleSailLeadDTO::fromArray($payload));
        } elseif ($objectType === 'sale_sail_opportunities') {
            $this->repo->saveOpportunity(SaleSailOpportunityDTO::fromArray($payload));
        } elseif ($objectType === 'sale_sail_offers') {
            $this->repo->saveOffer(SaleSailOfferDTO::fromArray($payload));
        }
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
        return [];
    }

    private function library(string $tenantId): Stage1PackageStore
    {
        return $this->packageStore ??= new Stage1PackageStore($this->store);
    }
}
