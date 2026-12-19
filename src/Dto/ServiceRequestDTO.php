<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class ServiceRequestDTO
{
    /** @param string[] $assetIds @param TimelineEventDTO[] $events @param array<string, mixed> $formData @param array<string, mixed> $approvalPolicy */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $reference,
        public string $title,
        public string $description,
        public string $catalogItem,
        public string $category,
        public string $status,
        public string $priority,
        public string $requesterName,
        public string $requesterEmail,
        public string $requestedById,
        public ?string $supportGroupId,
        public ?string $assigneeId,
        public array $assetIds,
        public string $decisionNote,
        public string $fulfillmentNotes,
        public ?string $fulfilledAt,
        public ?string $cancelledAt,
        public array $events,
        public string $createdAt,
        public string $updatedAt,
        public ?string $requesterPhone = null,
        public ?string $requesterLocation = null,
        public ?string $requesterJobTitle = null,
        public bool $archived = false,
        public ?string $customerOrganisationId = null,
        public ?string $customerContactId = null,
        public ?string $siteId = null,
        public ?string $contractId = null,
        public ?string $catalogueItemId = null,
        public ?int $catalogueItemVersion = null,
        public ?string $catalogueItemName = null,
        public array $formData = [],
        public ?float $estimatedCost = null,
        public ?string $currency = null,
        public array $approvalPolicy = [],
        public ?SlaDTO $sla = null,
        public array $pricing = [],
        public string $billingModel = 'one_time',
        public int $quantity = 1,
        public ?string $productKey = null,
        public ?string $productId = null,
        public string $productAction = 'add',
    ) {
    }

    public static function fromArray(array $d): self
    {
        $ev = [];
        foreach (($d['events'] ?? []) as $e) {
            if (is_array($e)) {
                $ev[] = TimelineEventDTO::fromArray($e);
            }
        }
        $n = static fn ($k) => isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : null;
        $a = [];
        foreach (($d['assetIds'] ?? []) as $v) {
            if (is_string($v) && $v !== '' && !in_array($v, $a, true)) {
                $a[] = $v;
            }
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['reference'] ?? ''),
            (string) ($d['title'] ?? ''),
            (string) ($d['description'] ?? ''),
            (string) ($d['catalogItem'] ?? 'other'),
            (string) ($d['category'] ?? 'other'),
            (string) ($d['status'] ?? 'new'),
            (string) ($d['priority'] ?? 'medium'),
            (string) ($d['requesterName'] ?? ''),
            (string) ($d['requesterEmail'] ?? ''),
            (string) ($d['requestedById'] ?? ''),
            $n('supportGroupId'),
            $n('assigneeId'),
            $a,
            (string) ($d['decisionNote'] ?? ''),
            (string) ($d['fulfillmentNotes'] ?? ''),
            $n('fulfilledAt'),
            $n('cancelledAt'),
            $ev,
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            isset($d['requesterPhone']) && $d['requesterPhone'] !== '' ? (string) $d['requesterPhone'] : null,
            isset($d['requesterLocation']) && $d['requesterLocation'] !== '' ? (string) $d['requesterLocation'] : null,
            isset($d['requesterJobTitle']) && $d['requesterJobTitle'] !== '' ? (string) $d['requesterJobTitle'] : null,
            (bool) ($d['archived'] ?? false),
            isset($d['customerOrganisationId']) && $d['customerOrganisationId'] !== '' ? (string) $d['customerOrganisationId'] : null,
            isset($d['customerContactId']) && $d['customerContactId'] !== '' ? (string) $d['customerContactId'] : null,
            isset($d['siteId']) && $d['siteId'] !== '' ? (string) $d['siteId'] : null,
            isset($d['contractId']) && $d['contractId'] !== '' ? (string) $d['contractId'] : null,
            $n('catalogueItemId'),
            isset($d['catalogueItemVersion']) && $d['catalogueItemVersion'] !== '' ? (int) $d['catalogueItemVersion'] : null,
            $n('catalogueItemName'),
            is_array($d['formData'] ?? null) ? $d['formData'] : [],
            isset($d['estimatedCost']) && $d['estimatedCost'] !== '' ? (float) $d['estimatedCost'] : null,
            $n('currency'),
            is_array($d['approvalPolicy'] ?? null) ? $d['approvalPolicy'] : [],
            is_array($d['sla'] ?? null) ? SlaDTO::fromArray($d['sla']) : null,
            is_array($d['pricing'] ?? null) ? $d['pricing'] : [],
            in_array(($d['billingModel'] ?? 'one_time'), ['one_time', 'subscription'], true) ? (string) $d['billingModel'] : 'one_time',
            max(1, (int) ($d['quantity'] ?? 1)),
            $n('productKey'),
            $n('productId'),
            in_array(($d['productAction'] ?? 'add'), ['add', 'change', 'remove'], true) ? (string) $d['productAction'] : 'add',
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'reference' => $this->reference,
            'title' => $this->title, 'description' => $this->description, 'catalogItem' => $this->catalogItem,
            'category' => $this->category, 'status' => $this->status, 'priority' => $this->priority,
            'requesterName' => $this->requesterName, 'requesterEmail' => $this->requesterEmail,
            'requestedById' => $this->requestedById, 'supportGroupId' => $this->supportGroupId,
            'assigneeId' => $this->assigneeId, 'assetIds' => array_values($this->assetIds),
            'decisionNote' => $this->decisionNote, 'fulfillmentNotes' => $this->fulfillmentNotes,
            'fulfilledAt' => $this->fulfilledAt, 'cancelledAt' => $this->cancelledAt,
            'events' => array_map(fn ($e) => $e->toArray(), $this->events),
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
            'requesterPhone' => $this->requesterPhone, 'requesterLocation' => $this->requesterLocation,
            'requesterJobTitle' => $this->requesterJobTitle, 'archived' => $this->archived,
            'customerOrganisationId' => $this->customerOrganisationId, 'customerContactId' => $this->customerContactId,
            'siteId' => $this->siteId, 'contractId' => $this->contractId,
            'catalogueItemId' => $this->catalogueItemId, 'catalogueItemVersion' => $this->catalogueItemVersion,
            'catalogueItemName' => $this->catalogueItemName, 'formData' => $this->formData,
            'estimatedCost' => $this->estimatedCost, 'currency' => $this->currency, 'approvalPolicy' => $this->approvalPolicy,
            'sla' => $this->sla?->toArray(),
            'pricing' => $this->pricing, 'billingModel' => $this->billingModel, 'quantity' => $this->quantity,
            'productKey' => $this->productKey, 'productId' => $this->productId, 'productAction' => $this->productAction,
        ];
    }
}
