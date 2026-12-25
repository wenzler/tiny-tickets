<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Services\WorkPlazaInventoryService;

/** Work Plaza product/subscription inventory archive provider (generic document adapter). */
final class WorkPlazaArchiveProvider extends DocumentArchiveProvider
{
    public function __construct(WorkPlazaInventoryService $inventory, StorageInterface $store)
    {
        parent::__construct(
            id: 'work_plaza',
            store: $store,
            types: [
                'work_plaza_products' => [
                    'meta' => [
                        'label' => 'Work Plaza product inventory',
                        'description' => 'Removed Work Plaza user product/subscription inventory lines move into the yearly tenant archive. Work Plaza service requests follow the Tiny Tickets service_requests policy.',
                        'defaultAgeDays' => 90,
                        'supportsAnonymise' => true,
                        'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                        'archiveUnit' => 'record',
                    ],
                    'load' => fn (string $tenantId): array => array_map(static fn (WorkPlazaProductDTO $p): array => $p->toArray(), $inventory->allForTenant($tenantId)),
                    'remove' => function (string $tenantId, string $id) use ($inventory): void {
                        $inventory->deleteForTenant($tenantId, $id);
                    },
                    'restore' => function (string $tenantId, array $payload) use ($inventory): void {
                        $inventory->save(WorkPlazaProductDTO::fromArray($payload));
                    },
                    'eligible' => static function (array $row, int $ageDays): ?string {
                        if ((string) ($row['status'] ?? '') !== 'removed') {
                            return null;
                        }
                        $stamp = (string) (($row['updatedAt'] ?? '') !== '' ? $row['updatedAt'] : ($row['removedAt'] ?? ''));
                        return $stamp !== '' ? $stamp : null;
                    },
                    'label' => static fn (array $row): string => trim((string) ($row['offeringName'] ?? '') . ' - ' . (string) ($row['productKey'] ?? ''), ' -'),
                    'anonymise' => static function (array $payload): array {
                        $clean = \TinyTickets\Archive\ArchivePayloadAnonymizer::anonymise($payload);
                        $clean['userName'] = 'Anonymised person';
                        $clean['userEmail'] = 'anonymised@redacted.invalid';
                        return $clean;
                    },
                ],
            ],
        );
    }
}
