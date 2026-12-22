<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\WorkPlazaProductDTO;
use TinyTickets\Services\WorkPlazaInventoryService;
use TinyTickets\Support\Dates;

/** Work Plaza product/subscription inventory privacy provider. */
final class WorkPlazaPrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(private readonly WorkPlazaInventoryService $inventory)
    {
    }

    public function id(): string
    {
        return 'work_plaza';
    }

    public function label(): string
    {
        return 'Work Plaza product inventory';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matched = $this->matches($subject);
        return [
            'counts' => ['workPlazaProducts' => count($matched)],
            'items' => array_map(static fn (WorkPlazaProductDTO $row): array => [
                'type' => 'work_plaza_product', 'id' => $row->id,
                'label' => trim($row->offeringName . ' · ' . $row->productKey), 'status' => $row->status,
            ], $matched),
            'holds' => [],
            'links' => [],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $matched = $this->matches($subject);
        $rows = array_map(static fn (WorkPlazaProductDTO $row): array => $row->toArray(), $matched);
        return [
            'counts' => ['workPlazaProducts' => count($rows)],
            'summary' => ['workPlazaProducts' => count($rows)],
            'sections' => ['workPlaza' => ['products' => $rows, 'counts' => ['products' => count($rows)]]],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $now = Dates::now();
        $count = 0;
        foreach ($this->matches($subject) as $product) {
            $payload = $product->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = WorkPlazaProductDTO::fromArray($payload);
            $rebuilt->userName = 'Deleted person';
            if (strcasecmp($rebuilt->userEmail, $subject->email) === 0 || $rebuilt->userEmail === '') {
                $rebuilt->userEmail = PrivacyPayload::deletedEmail($product->id, 'deleted-product');
            }
            $rebuilt->updatedAt = $now;
            $this->inventory->save($rebuilt);
            $count++;
        }
        return ['counts' => ['workPlazaProducts' => $count]];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $now = Dates::now();
        $count = 0;
        $before = [];
        $after = [];
        foreach ($this->matches($subject) as $product) {
            $before = $before ?: ['name' => $product->userName, 'email' => $product->userEmail];
            $payload = $product->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = WorkPlazaProductDTO::fromArray($payload);
            if (isset($changes['name'])) { $rebuilt->userName = $changes['name']; }
            if (isset($changes['email'])) { $rebuilt->userEmail = strtolower($changes['email']); }
            $rebuilt->updatedAt = $now;
            $this->inventory->save($rebuilt);
            $after = $after ?: ['name' => $rebuilt->userName, 'email' => $rebuilt->userEmail];
            $count++;
        }
        return ['counts' => ['workPlazaProducts' => $count], 'before' => $before, 'after' => $after];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    /** @return WorkPlazaProductDTO[] */
    private function matches(PrivacySubject $subject): array
    {
        $out = [];
        foreach ($this->inventory->allForTenant($subject->tenantId) as $product) {
            if (strtolower($product->userEmail) === $subject->email
                || $subject->hasUserId($product->userId)
                || $subject->nameMatches($product->userName)
                || PrivacyPayload::contains($product->events, $subject->name, $subject->email)) {
                $out[] = $product;
            }
        }
        return $out;
    }
}
