<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-configurable service catalogue item with form schema, eligibility and fulfilment metadata. */
final class ServiceCatalogItemDTO
{
    /** @param array<int, array<string, mixed>> $formFields @param array<string, mixed> $eligibility */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $code,
        public string $description = '',
        public string $category = 'other',
        public string $icon = 'bi-box-seam',
        public string $color = 'primary',
        public string $visibility = 'public',
        public int $sortOrder = 100,
        public bool $active = true,
        public ?string $ownerId = null,
        public ?string $supportGroupId = null,
        public string $defaultPriority = 'medium',
        public int $version = 1,
        public array $formFields = [],
        public array $eligibility = [],
        public array $entitlement = [],
        public ?float $cost = null,
        public ?string $currency = null,
        public bool $approvalRequired = false,
        public string $approverType = 'none',
        public ?float $approvalThresholdCost = null,
        public array $fulfilmentChecklist = [],
        public ?string $linkedChangeTemplateId = null,
        public ?string $referenceKnowledgeArticleId = null,
        public ?int $fulfilmentDurationMinutes = null,
        public string $createdAt = '',
        public string $updatedAt = '',
        public string $billingModel = 'one_time',
        public array $pricing = [],
        public ?string $quantityField = null,
        public ?string $productKey = null,
        public ?string $removalCatalogItemId = null,
        public array $hooks = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $lists = static function (mixed $v): array {
            if (!is_array($v)) {
                return [];
            }
            return array_values(array_filter($v, static fn ($x): bool => is_string($x) && trim($x) !== ''));
        };
        $formFields = [];
        foreach (($data['formFields'] ?? []) as $field) {
            if (is_array($field)) {
                $formFields[] = $field;
            }
        }
        $eligibility = is_array($data['eligibility'] ?? null) ? $data['eligibility'] : [];
        // Backward-compatible list arrays inside eligibility.
        foreach (['roles', 'groups', 'organisations', 'contracts', 'locations', 'ciIds'] as $key) {
            if (isset($eligibility[$key])) {
                $eligibility[$key] = $lists($eligibility[$key]);
            }
        }
        if (isset($eligibility['mode']) && !in_array($eligibility['mode'], ['all', 'any'], true)) {
            $eligibility['mode'] = 'all';
        }
        $entitlement = is_array($data['entitlement'] ?? null) ? $data['entitlement'] : [];
        $cost = $data['cost'] ?? null;
        $threshold = $data['approvalThresholdCost'] ?? null;
        $duration = $data['fulfilmentDurationMinutes'] ?? null;
        $billingModel = in_array(($data['billingModel'] ?? 'one_time'), ['one_time', 'subscription'], true) ? (string) $data['billingModel'] : 'one_time';
        $pricing = [];
        foreach ((is_array($data['pricing'] ?? null) ? $data['pricing'] : []) as $line) {
            if (is_array($line)) {
                $pricing[] = $line;
            }
        }
        $hooks = [];
        foreach ((is_array($data['hooks'] ?? null) ? $data['hooks'] : []) as $key => $hook) {
            if (is_string($key) && is_string($hook) && trim($hook) !== '') {
                $hooks[$key] = trim($hook);
            }
        }
        $n = static fn (string $k): ?string => isset($data[$k]) && trim((string) $data[$k]) !== '' ? (string) $data[$k] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['code'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['category'] ?? 'other'),
            (string) ($data['icon'] ?? 'bi-box-seam'),
            (string) ($data['color'] ?? 'primary'),
            in_array(($data['visibility'] ?? 'public'), ['public', 'internal', 'hidden'], true) ? (string) $data['visibility'] : 'public',
            (int) ($data['sortOrder'] ?? 100),
            (bool) ($data['active'] ?? true),
            $n('ownerId'),
            $n('supportGroupId'),
            (string) ($data['defaultPriority'] ?? 'medium'),
            max(1, (int) ($data['version'] ?? 1)),
            $formFields,
            $eligibility,
            $entitlement,
            $cost === null || $cost === '' ? null : (float) $cost,
            $n('currency'),
            (bool) ($data['approvalRequired'] ?? false),
            (string) ($data['approverType'] ?? 'none'),
            $threshold === null || $threshold === '' ? null : (float) $threshold,
            array_values(array_map('strval', $lists($data['fulfilmentChecklist'] ?? []))),
            $n('linkedChangeTemplateId'),
            $n('referenceKnowledgeArticleId'),
            $duration === null || $duration === '' ? null : max(0, (int) $duration),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $billingModel,
            $pricing,
            $n('quantityField'),
            $n('productKey'),
            $n('removalCatalogItemId'),
            $hooks,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'code' => $this->code,
            'description' => $this->description,
            'category' => $this->category,
            'icon' => $this->icon,
            'color' => $this->color,
            'visibility' => $this->visibility,
            'sortOrder' => $this->sortOrder,
            'active' => $this->active,
            'ownerId' => $this->ownerId,
            'supportGroupId' => $this->supportGroupId,
            'defaultPriority' => $this->defaultPriority,
            'version' => $this->version,
            'formFields' => $this->formFields,
            'eligibility' => $this->eligibility,
            'entitlement' => $this->entitlement,
            'cost' => $this->cost,
            'currency' => $this->currency,
            'approvalRequired' => $this->approvalRequired,
            'approverType' => $this->approverType,
            'approvalThresholdCost' => $this->approvalThresholdCost,
            'fulfilmentChecklist' => $this->fulfilmentChecklist,
            'linkedChangeTemplateId' => $this->linkedChangeTemplateId,
            'referenceKnowledgeArticleId' => $this->referenceKnowledgeArticleId,
            'fulfilmentDurationMinutes' => $this->fulfilmentDurationMinutes,
            'billingModel' => $this->billingModel,
            'pricing' => $this->pricing,
            'quantityField' => $this->quantityField,
            'productKey' => $this->productKey,
            'removalCatalogItemId' => $this->removalCatalogItemId,
            'hooks' => $this->hooks,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
