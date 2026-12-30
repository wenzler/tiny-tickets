<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Work Plaza-owned user product/subscription inventory line. */
final class WorkPlazaProductDTO
{
    /** @param array<int, array<string, mixed>> $pricing @param array<int, array<string, mixed>> $events */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $userId,
        public string $userEmail,
        public string $userName,
        public string $offeringId,
        public string $offeringName,
        public string $productKey,
        public string $status,
        public int $quantity,
        public array $pricing,
        public string $billingModel = 'subscription',
        public string $sourceRequestId = '',
        public string $sourceRequestReference = '',
        public string $lastRequestId = '',
        public string $removalRequestId = '',
        public string $removalRequestReference = '',
        public ?string $removalCatalogItemId = null,
        public ?string $activatedAt = null,
        public string $updatedAt = '',
        public ?string $removedAt = null,
        public array $events = [],
        public ?string $ownerId = null,
        public ?string $ownerTeamId = null,
        public array $sharedWith = [],
    ) {
        if ($this->ownerId === null || trim($this->ownerId) === '') {
            $this->ownerId = $this->userId !== '' ? $this->userId : null;
        }
        $this->sharedWith = array_values($this->sharedWith);
    }

    public static function fromArray(array $d): self
    {
        $n = static fn (string $k): ?string => isset($d[$k]) && trim((string) $d[$k]) !== '' ? (string) $d[$k] : null;
        $pricing = [];
        foreach ((is_array($d['pricing'] ?? null) ? $d['pricing'] : []) as $line) {
            if (is_array($line)) {
                $pricing[] = $line;
            }
        }
        $events = [];
        foreach ((is_array($d['events'] ?? null) ? $d['events'] : []) as $event) {
            if (is_array($event)) {
                $events[] = $event;
            }
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['userId'] ?? ''),
            (string) ($d['userEmail'] ?? ''),
            (string) ($d['userName'] ?? ''),
            (string) ($d['offeringId'] ?? ''),
            (string) ($d['offeringName'] ?? ''),
            (string) ($d['productKey'] ?? ''),
            in_array(($d['status'] ?? 'active'), ['active', 'removed'], true) ? (string) $d['status'] : 'active',
            max(1, (int) ($d['quantity'] ?? 1)),
            $pricing,
            in_array(($d['billingModel'] ?? 'subscription'), ['one_time', 'subscription'], true) ? (string) $d['billingModel'] : 'subscription',
            (string) ($d['sourceRequestId'] ?? ''),
            (string) ($d['sourceRequestReference'] ?? ''),
            (string) ($d['lastRequestId'] ?? ''),
            (string) ($d['removalRequestId'] ?? ''),
            (string) ($d['removalRequestReference'] ?? ''),
            $n('removalCatalogItemId'),
            $n('activatedAt'),
            (string) ($d['updatedAt'] ?? ''),
            $n('removedAt'),
            $events,
            $n('ownerId'),
            $n('ownerTeamId'),
            is_array($d['sharedWith'] ?? null) ? array_values($d['sharedWith']) : [],
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'userId' => $this->userId,
            'userEmail' => $this->userEmail,
            'userName' => $this->userName,
            'offeringId' => $this->offeringId,
            'offeringName' => $this->offeringName,
            'productKey' => $this->productKey,
            'status' => $this->status,
            'quantity' => $this->quantity,
            'pricing' => $this->pricing,
            'billingModel' => $this->billingModel,
            'sourceRequestId' => $this->sourceRequestId,
            'sourceRequestReference' => $this->sourceRequestReference,
            'lastRequestId' => $this->lastRequestId,
            'removalRequestId' => $this->removalRequestId,
            'removalRequestReference' => $this->removalRequestReference,
            'removalCatalogItemId' => $this->removalCatalogItemId,
            'activatedAt' => $this->activatedAt,
            'updatedAt' => $this->updatedAt,
            'removedAt' => $this->removedAt,
            'events' => $this->events,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => $this->sharedWith,
        ];
    }
}
