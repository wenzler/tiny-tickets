<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Support\Dates;

/** Work Plaza product/subscription inventory privacy provider (generic document adapter). */
final class WorkPlazaPrivacyProvider extends DocumentPrivacyProvider
{
    public function __construct(private readonly WorkPlazaInventoryService $inventory)
    {
        parent::__construct(
            id: 'work_plaza',
            label: 'Work Plaza product inventory',
            collections: [[
                'count_key' => 'workPlazaProducts',
                'preview_type' => 'work_plaza_product',
                'preview_label' => static fn (array $row): string => trim((string) ($row['offeringName'] ?? '') . ' - ' . (string) ($row['productKey'] ?? '')),
                'preview_fields' => static fn (array $row): array => ['status' => (string) ($row['status'] ?? '')],
                'export_section' => 'workPlaza',
                'export_key' => 'products',
                'export_count_key' => 'products',
                'identity_keys' => ['name' => 'userName', 'email' => 'userEmail'],
                'load' => fn (string $tenantId): array => array_map(static fn (WorkPlazaProductDTO $p): array => $p->toArray(), $this->inventory->allForTenant($tenantId)),
                'save' => function (array $row): void { $this->inventory->save(WorkPlazaProductDTO::fromArray($row)); },
                'match' => static function (array $row, PrivacySubject $subject): bool {
                    return strtolower((string) ($row['userEmail'] ?? '')) === $subject->email
                        || $subject->hasUserId((string) ($row['userId'] ?? ''))
                        || $subject->nameMatches((string) ($row['userName'] ?? ''))
                        || PrivacyPayload::contains($row['events'] ?? [], $subject->name, $subject->email);
                },
                'erase' => static function (array $row, PrivacySubject $subject, string $now): array {
                    PrivacyPayload::redact($row, $subject->name, $subject->email);
                    PrivacyPayload::blankIds($row, $subject->userIds);
                    $row['userName'] = 'Deleted person';
                    if (strcasecmp((string) ($row['userEmail'] ?? ''), $subject->email) === 0 || (string) ($row['userEmail'] ?? '') === '') {
                        $row['userEmail'] = PrivacyPayload::deletedEmail((string) ($row['id'] ?? ''), 'deleted-product');
                    }
                    $row['updatedAt'] = $now;
                    return $row;
                },
                'rectify' => static function (array $row, PrivacySubject $subject, array $changes, string $now): array {
                    PrivacyPayload::rectify($row, $subject->name, $subject->email, $changes);
                    if (isset($changes['name'])) {
                        $row['userName'] = $changes['name'];
                    }
                    if (isset($changes['email'])) {
                        $row['userEmail'] = strtolower($changes['email']);
                    }
                    $row['updatedAt'] = $now;
                    return $row;
                },
            ]],
        );
    }
}
