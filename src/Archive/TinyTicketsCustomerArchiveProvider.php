<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\CustomerOrganisationRepositoryInterface;
use TinyTickets\Contracts\CustomerSiteRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\CustomerSiteDTO;
use TinyTickets\Support\Dates;

/** Tiny Tickets customer aggregates and ended contracts archive provider. */
final class TinyTicketsCustomerArchiveProvider implements ArchiveObjectProviderInterface
{
    public function __construct(
        private readonly CustomerOrganisationRepositoryInterface $organisations,
        private readonly CustomerContactRepositoryInterface $contacts,
        private readonly CustomerSiteRepositoryInterface $sites,
        private readonly ContractRepositoryInterface $contracts,
        private readonly Stage1PackageStore $packages,
    ) {
    }

    public function id(): string
    {
        return 'tiny_tickets_customers';
    }

    public function objectTypes(): array
    {
        return [
            'customers' => [
                'label' => 'Customers & contacts',
                'description' => 'Inactive customer organisations move into near-line packages with their contacts, sites and contracts.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'customer_aggregate',
            ],
            'contracts' => [
                'label' => 'Contracts',
                'description' => 'Expired or cancelled customer contracts move into the yearly tenant archive.',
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
            'customers' => count($this->organisations->forTenant($tenantId)),
            'contracts' => count($this->contracts->forTenant($tenantId)),
            default => 0,
        };
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return $this->packages->count($tenantId, $objectType);
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        $moved = 0;
        $years = [];
        $cutoff = time() - max(1, $ageDays) * 86400;
        if ($objectType === 'customers') {
            foreach ($this->organisations->forTenant($tenantId) as $organisation) {
                if ($organisation->status !== 'inactive') {
                    continue;
                }
                $ts = strtotime($organisation->updatedAt !== '' ? $organisation->updatedAt : $organisation->createdAt);
                if ($ts === false || $ts >= $cutoff) {
                    continue;
                }
                $thContact = array_values(array_filter($this->contacts->forTenant($tenantId), static fn (CustomerContactDTO $c): bool => $c->organisationId === $organisation->id));
                $thSite = array_values(array_filter($this->sites->forTenant($tenantId), static fn (CustomerSiteDTO $s): bool => $s->organisationId === $organisation->id));
                $thContract = array_values(array_filter($this->contracts->forTenant($tenantId), static fn (ContractDTO $c): bool => $c->organisationId === $organisation->id));
                $moved++;
                $year = gmdate('Y', $ts);
                $years[$year] = true;
                if ($dryRun) {
                    continue;
                }
                $payload = [
                    'format' => 'tiny-tickets-customer-aggregate-v1',
                    'organisation' => $organisation->toArray(),
                    'contacts' => array_map(static fn (CustomerContactDTO $c): array => $c->toArray(), $thContact),
                    'sites' => array_map(static fn (CustomerSiteDTO $s): array => $s->toArray(), $thSite),
                    'contracts' => array_map(static fn (ContractDTO $c): array => $c->toArray(), $thContract),
                ];
                $this->packages->save($tenantId, 'customers', $organisation->id, $payload, [
                    'objectId' => $organisation->id, 'label' => $organisation->name,
                    'archivedAt' => Dates::now(), 'archiveYear' => $year,
                ]);
                foreach ($thContact as $contact) {
                    $this->contacts->delete($tenantId, $contact->id);
                }
                foreach ($thSite as $site) {
                    $this->sites->delete($tenantId, $site->id);
                }
                foreach ($thContract as $contract) {
                    $this->contracts->delete($tenantId, $contract->id);
                }
                $this->organisations->delete($tenantId, $organisation->id);
            }
        } elseif ($objectType === 'contracts') {
            foreach ($this->contracts->forTenant($tenantId) as $contract) {
                if (!in_array($contract->status, ['expired', 'cancelled'], true)) {
                    continue;
                }
                $ts = strtotime($contract->updatedAt !== '' ? $contract->updatedAt : $contract->createdAt);
                if ($ts === false || $ts >= $cutoff) {
                    continue;
                }
                $moved++;
                $year = gmdate('Y', $ts);
                $years[$year] = true;
                if ($dryRun) {
                    continue;
                }
                $this->packages->save($tenantId, 'contracts', $contract->id, $contract->toArray(), [
                    'objectId' => $contract->id,
                    'label' => trim($contract->reference . ' - ' . $contract->name, ' -'),
                    'archivedAt' => Dates::now(), 'archiveYear' => $year,
                ]);
                $this->contracts->delete($tenantId, $contract->id);
            }
        }
        return ['moved' => $moved, 'entries' => [], 'errors' => [], 'archivedYears' => array_keys($years)];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        return $this->packages->entries($tenantId, $objectType);
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        return $this->packages->find($tenantId, $objectType, $entryId);
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        $this->packages->save($tenantId, $objectType, $entryId, $payload, $meta);
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        $this->packages->remove($tenantId, $objectType, $entryId);
    }

    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array
    {
        $entry = $this->packages->find($tenantId, $objectType, $entryId);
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
        if ($objectType === 'customers') {
            if (is_array($payload['organisation'] ?? null)) {
                $this->organisations->save(CustomerOrganisationDTO::fromArray($payload['organisation']));
            }
            foreach ((is_array($payload['contacts'] ?? null) ? $payload['contacts'] : []) as $row) {
                if (is_array($row)) { $this->contacts->save(CustomerContactDTO::fromArray($row)); }
            }
            foreach ((is_array($payload['sites'] ?? null) ? $payload['sites'] : []) as $row) {
                if (is_array($row)) { $this->sites->save(CustomerSiteDTO::fromArray($row)); }
            }
            foreach ((is_array($payload['contracts'] ?? null) ? $payload['contracts'] : []) as $row) {
                if (is_array($row)) { $this->contracts->save(ContractDTO::fromArray($row)); }
            }
        } elseif ($objectType === 'contracts') {
            $this->contracts->save(ContractDTO::fromArray($payload));
        }
        $this->packages->remove($tenantId, $objectType, $entryId);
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
        $this->packages->save($tenantId, $objectType, $entryId, $payload, [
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
        if ($objectType === 'customers' && is_array($clean['organisation'] ?? null)) {
            $clean['organisation']['name'] = 'Anonymised customer';
            $clean['organisation']['description'] = '[anonymised]';
            $clean['organisation']['code'] = 'ANON-' . substr(hash('sha256', (string) ($clean['organisation']['id'] ?? '')), 0, 8);
        }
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
}
