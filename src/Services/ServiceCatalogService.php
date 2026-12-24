<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ServiceCatalogRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Tenant-configurable service catalogue: item lifecycle, per-item request form
 * schemas, eligibility evaluation, approval policy metadata and fulfilment
 * metadata. Mutations are staged through the shared data approval workflow
 * for non-approvers (HTTP middleware).
 */
final class ServiceCatalogService
{
    private const VISIBILITIES = ['public', 'internal', 'hidden'];
    private const FIELD_TYPES = ['text', 'textarea', 'email', 'tel', 'number', 'select', 'checkbox', 'checkbox-group', 'date', 'datetime-local', 'url', 'hidden', 'ci-select', 'ci-multiselect'];
    private const APPROVER_TYPES = ['none', 'manager', 'owner', 'service_request_manager'];
    private const SUPPORTED_LOCALES = ['en', 'de', 'ru'];

    public function __construct(
        private readonly ServiceCatalogRepositoryInterface $repo,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ?CustomerContactRepositoryInterface $contacts = null,
        private readonly ?ContractRepositoryInterface $contracts = null,
        private readonly ?ItsmConfig $config = null,
        private readonly ?DataListService $lists = null,
        private readonly ?AssetRepositoryInterface $assets = null,
    ) {
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
    public function referenceableCis(AuthContextDTO $ctx, array $params = []): array
    {
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        $type = strtolower(trim((string) ($params['type'] ?? '')));
        $types = [];
        if (isset($params['types']) && is_array($params['types'])) {
            foreach ($params['types'] as $candidate) {
                if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                    $types[] = strtolower(trim((string) $candidate));
                }
            }
        } elseif (isset($params['types']) && is_string($params['types'])) {
            foreach (explode(',', $params['types']) as $candidate) {
                if (trim($candidate) !== '') {
                    $types[] = strtolower(trim($candidate));
                }
            }
        }
        $rows = [];
        foreach (($this->assets?->forTenant($ctx->tenant->id) ?? []) as $asset) {
            if ($asset->isDecommissioned() || $asset->lifecycleStatus !== 'active') {
                continue;
            }
            $typeId = strtolower($asset->type);
            if ($type !== '' && $typeId !== $type) {
                continue;
            }
            if ($types !== [] && !in_array($typeId, $types, true)) {
                continue;
            }
            $typeLabel = $this->config !== null ? $this->config->assetTypeLabel($asset->type) : $asset->type;
            $label = $asset->ciNumber . ' - ' . $asset->name;
            if ($search !== '' && !str_contains(mb_strtolower($label . ' ' . $asset->name . ' ' . $typeLabel), $search)) {
                continue;
            }
            $rows[] = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name, 'type' => $asset->type];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a['ciNumber'], (string) $b['ciNumber']));
        $total = count($rows);
        $limit = isset($params['limit']) && $params['limit'] !== '' ? (int) $params['limit'] : 50;
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) ($params['offset'] ?? 0));
        return ['items' => array_slice($rows, $offset, $limit), 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    private function referenceableAsset(string $tenantId, string $id, array $field): ?AssetDTO
    {
        $asset = $this->assets?->find($tenantId, $id);
        if ($asset === null || $asset->isDecommissioned() || $asset->lifecycleStatus !== 'active') {
            return null;
        }
        $allowedTypes = [];
        foreach ((is_array($field['ciTypes'] ?? null) ? $field['ciTypes'] : []) as $type) {
            if (is_scalar($type) && trim((string) $type) !== '') {
                $allowedTypes[] = strtolower(trim((string) $type));
            }
        }
        if ($allowedTypes !== [] && !in_array(strtolower($asset->type), $allowedTypes, true)) {
            return null;
        }
        return $asset;
    }

    /** @return array{id:string,ciNumber:string,name:string,type:string} */
    private function ciSnapshot(AssetDTO $asset): array
    {
        return ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name, 'type' => $asset->type];
    }

    /** @return array<int, array<string, mixed>> */
    public function categories(AuthContextDTO $ctx): array
    {
        $rows = $this->lists !== null
            ? $this->lists->listFor($ctx, DataListService::SERVICE_CATALOG_CATEGORIES)
            : $this->config?->get('optionLists', [])['service_catalog_categories']['base'] ?? [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['active'] ?? true) === false) {
                continue;
            }
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'label' => (string) ($row['label'] ?? $row['id'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'icon' => (string) ($row['icon'] ?? 'bi-tag'),
                'color' => (string) ($row['color'] ?? 'primary'),
                'sortOrder' => max(0, (int) ($row['sortOrder'] ?? 100)),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['sortOrder'], mb_strtolower($a['label'])] <=> [$b['sortOrder'], mb_strtolower($b['label'])]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?ServiceCatalogItemDTO
    {
        return $this->repo->find($tenantId, $id);
    }

    public function canManage(AuthContextDTO $ctx): bool
    {
        return $ctx->isMasterAdmin() || $ctx->can('app:tiny_tickets:service_catalog.manage');
    }

    public function canManageOwn(AuthContextDTO $ctx): bool
    {
        return $ctx->can('app:tiny_tickets:service_catalog.manageOwn');
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->canManage($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage the service catalogue.');
        }
    }

    private function requireManageCreate(AuthContextDTO $ctx): void
    {
        if (!$this->canManage($ctx) && !$this->canManageOwn($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage the service catalogue.');
        }
    }

    private function requireEdit(AuthContextDTO $ctx, ServiceCatalogItemDTO $existing): void
    {
        if ($this->canManage($ctx)) {
            return;
        }
        if ($this->canManageOwn($ctx) && $existing->ownerId === $ctx->user->id) {
            return;
        }
        throw HttpException::forbidden('You do not have permission to manage this service catalogue item.');
    }

    /** @return array<int, array<string, mixed>> */
    public function listAll(AuthContextDTO $ctx): array
    {
        $this->requireManage($ctx);
        return array_map(static fn (ServiceCatalogItemDTO $i): array => $i->toArray(), $this->repo->forTenant($ctx->tenant->id));
    }

    /** @return array<int, array<string, mixed>> */
    public function listOwned(AuthContextDTO $ctx): array
    {
        if (!$this->canManageOwn($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage catalogue offerings you own.');
        }
        $rows = [];
        foreach ($this->repo->forTenant($ctx->tenant->id) as $item) {
            if ($item->ownerId === $ctx->user->id) {
                $rows[] = $item->toArray();
            }
        }
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    public function pricingFor(ServiceCatalogItemDTO $item): array
    {
        if ($item->pricing !== []) {
            return $item->pricing;
        }
        if ($item->cost !== null) {
            return [[
                'unit' => 'currency', 'amount' => (float) $item->cost,
                'cadence' => $item->billingModel === 'subscription' ? 'monthly' : 'one_time',
                'perSeat' => false, 'currency' => $item->currency,
            ]];
        }
        return [];
    }

    /** @return array<int, array<string, mixed>> */
    public function listForRequester(AuthContextDTO $ctx, array $context = []): array
    {
        $items = [];
        foreach ($this->repo->forTenant($ctx->tenant->id) as $item) {
            if (!$this->visibleFor($ctx, $item)) {
                continue;
            }
            if (!$this->eligibleFor($ctx, $item, $context)) {
                continue;
            }
            $items[] = $item->toArray();
        }
        return $items;
    }

    private function visibleFor(AuthContextDTO $ctx, ServiceCatalogItemDTO $item): bool
    {
        if (!$item->active) {
            return false;
        }
        if ($item->visibility === 'public') {
            return true;
        }
        $staff = $ctx->canAny(['app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:service_catalog.manage']);
        if ($item->visibility === 'internal') {
            return $staff;
        }
        return false;
    }

    /**
     * Evaluate per-item eligibility rules. All non-empty rule groups must match
     * by default (`mode: all`); `mode: any` requires at least one matching group.
     * Within a rule group, any listed value may match. Empty rules are ignored.
     *
     * @param array<string, mixed> $context requesterLocation, customerOrganisationId, contractId, assetIds
     */
    public function eligibleFor(AuthContextDTO $ctx, ServiceCatalogItemDTO $item, array $context = []): bool
    {
        $rules = $item->eligibility;
        if ($rules === []) {
            return true;
        }
        if ($ctx->isActorless()) {
            // Actorless provider principals have no user/group/contact profile; eligibility-scoped offerings stay deny-by-default.
            return false;
        }
        $groups = ['roles', 'groups', 'organisations', 'contracts', 'locations', 'ciIds'];
        $results = [];
        $location = strtolower(trim((string) ($context['requesterLocation'] ?? $ctx->user->location ?? '')));
        $contact = null;
        if ($this->contacts !== null) {
            $contact = $this->contacts->findByEmail($ctx->tenant->id, strtolower($ctx->user->email));
            if ($contact === null) {
                foreach ($this->contacts->forTenant($ctx->tenant->id) as $candidate) {
                    if ($candidate->userId === $ctx->user->id) { $contact = $candidate; break; }
                }
            }
        }
        $orgId = $context['customerOrganisationId'] ?? $contact?->organisationId;
        $contractIds = [];
        if (isset($context['contractId']) && $context['contractId'] !== '') {
            $contractIds[] = (string) $context['contractId'];
        }
        if ($orgId !== null && $orgId !== '' && $this->contracts !== null) {
            foreach ($this->contracts->forTenant($ctx->tenant->id) as $contract) {
                if ($contract->organisationId === $orgId) {
                    $contractIds[] = $contract->id;
                }
            }
        }
        $assetIds = array_map('strval', is_array($context['assetIds'] ?? null) ? $context['assetIds'] : []);
        foreach ($groups as $key) {
            $values = is_array($rules[$key] ?? null) ? array_values(array_filter($rules[$key], static fn ($v): bool => is_scalar($v) && trim((string) $v) !== '')) : [];
            if ($values === []) {
                continue;
            }
            $values = array_map(static fn ($v): string => (string) $v, $values);
            $results[] = match ($key) {
                'roles' => array_intersect($ctx->user->roles, $values) !== [],
                'groups' => array_intersect($ctx->user->groupIds, $values) !== [],
                'organisations' => $orgId !== null && in_array((string) $orgId, $values, true),
                'contracts' => array_intersect($contractIds, $values) !== [],
                'locations' => $location !== '' && in_array($location, array_map('strtolower', $values), true),
                'ciIds' => array_intersect($assetIds, $values) !== [],
                default => false,
            };
        }
        if ($results === []) {
            return true;
        }
        $mode = ($rules['mode'] ?? 'all') === 'any' ? 'any' : 'all';
        return $mode === 'any' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    public function create(AuthContextDTO $ctx, array $input): ServiceCatalogItemDTO
    {
        $this->requireManageCreate($ctx);
        if (!$this->canManage($ctx)) {
            $input['ownerId'] = $ctx->user->id;
        }
        $errors = [];
        $now = Dates::now();
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $item = new ServiceCatalogItemDTO(
            id: Ids::new('cat'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'], code: $clean['code'], description: $clean['description'], category: $clean['category'],
            icon: $clean['icon'], color: $clean['color'], visibility: $clean['visibility'], sortOrder: $clean['sortOrder'],
            active: $clean['active'], ownerId: $clean['ownerId'], supportGroupId: $clean['supportGroupId'],
            defaultPriority: $clean['defaultPriority'], version: 1, formFields: $clean['formFields'], eligibility: $clean['eligibility'],
            entitlement: $clean['entitlement'], cost: $clean['cost'], currency: $clean['currency'],
            approvalRequired: $clean['approvalRequired'], approverType: $clean['approverType'], approvalThresholdCost: $clean['approvalThresholdCost'],
            fulfilmentChecklist: $clean['fulfilmentChecklist'], linkedChangeTemplateId: $clean['linkedChangeTemplateId'],
            referenceKnowledgeArticleId: $clean['referenceKnowledgeArticleId'], fulfilmentDurationMinutes: $clean['fulfilmentDurationMinutes'],
            billingModel: $clean['billingModel'], pricing: $clean['pricing'], quantityField: $clean['quantityField'],
            productKey: $clean['productKey'], removalCatalogItemId: $clean['removalCatalogItemId'], hooks: $clean['hooks'],
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->save($item);
        return $item;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ServiceCatalogItemDTO
    {
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Catalogue item not found.', 'service_catalog_item_not_found');
        }
        $this->requireEdit($ctx, $existing);
        if (!$this->canManage($ctx)) {
            $input['ownerId'] = $existing->ownerId;
        }
        $errors = [];
        $clean = $this->validate($ctx, array_merge($existing->toArray(), $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $item = new ServiceCatalogItemDTO(
            id: $existing->id, tenantId: $existing->tenantId,
            name: $clean['name'], code: $clean['code'], description: $clean['description'], category: $clean['category'],
            icon: $clean['icon'], color: $clean['color'], visibility: $clean['visibility'], sortOrder: $clean['sortOrder'],
            active: $clean['active'], ownerId: $clean['ownerId'], supportGroupId: $clean['supportGroupId'],
            defaultPriority: $clean['defaultPriority'], version: $existing->version + 1,
            formFields: $clean['formFields'], eligibility: $clean['eligibility'], entitlement: $clean['entitlement'],
            cost: $clean['cost'], currency: $clean['currency'], approvalRequired: $clean['approvalRequired'],
            approverType: $clean['approverType'], approvalThresholdCost: $clean['approvalThresholdCost'],
            fulfilmentChecklist: $clean['fulfilmentChecklist'], linkedChangeTemplateId: $clean['linkedChangeTemplateId'],
            referenceKnowledgeArticleId: $clean['referenceKnowledgeArticleId'], fulfilmentDurationMinutes: $clean['fulfilmentDurationMinutes'],
            billingModel: $clean['billingModel'], pricing: $clean['pricing'], quantityField: $clean['quantityField'],
            productKey: $clean['productKey'], removalCatalogItemId: $clean['removalCatalogItemId'], hooks: $clean['hooks'],
            createdAt: $existing->createdAt, updatedAt: Dates::now(),
        );
        $this->repo->save($item);
        return $item;
    }

    public function deactivate(AuthContextDTO $ctx, string $id): ServiceCatalogItemDTO
    {
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Catalogue item not found.', 'service_catalog_item_not_found');
        }
        $this->requireEdit($ctx, $existing);
        $existing->active = false;
        $existing->version++;
        $existing->updatedAt = Dates::now();
        $this->repo->save($existing);
        return $existing;
    }

    /**
     * Validate and sanitise per-item form data strictly from the item's schema.
     *
     * @return array{values: array<string, mixed>, errors: array<string, string>}
     */
    public function validateFormData(ServiceCatalogItemDTO $item, mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $values = [];
        $errors = [];
        foreach ($item->formFields as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            $label = $this->localizedFormTextEnglish($field['label'] ?? $name, $name);
            $required = (bool) ($field['required'] ?? false);
            $has = array_key_exists($name, $input);
            $raw = $has ? $input[$name] : ($field['default'] ?? null);
            if ($type === 'checkbox') {
                $value = $has ? Input::bool($raw, false) : (bool) ($field['default'] ?? false);
                if ($required && !$value) {
                    $errors[$name] = $label . ' must be ticked.';
                }
                $values[$name] = $value;
                continue;
            }
            if ($type === 'checkbox-group') {
                $allowed = $this->fieldOptionValues($field);
                $selected = is_array($raw) ? array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => in_array($v, $allowed, true))) : [];
                if ($required && $selected === []) {
                    $errors[$name] = 'Select at least one ' . strtolower($label) . '.';
                }
                $values[$name] = $selected;
                continue;
            }
            if ($type === 'ci-select' || $type === 'ci-multiselect') {
                if ($type === 'ci-multiselect') {
                    $rawIds = is_array($raw) ? $raw : ($raw === null || $raw === '' ? [] : [$raw]);
                    $ids = [];
                    foreach ($rawIds as $candidate) {
                        if (is_scalar($candidate) && trim((string) $candidate) !== '' && !in_array(trim((string) $candidate), $ids, true)) {
                            $ids[] = trim((string) $candidate);
                        }
                    }
                    if ($required && $ids === []) {
                        $errors[$name] = $label . ' is required.';
                        $values[$name] = [];
                        continue;
                    }
                    if (count($ids) > 25) {
                        $errors[$name] = 'Select at most 25 configuration items.';
                        $values[$name] = [];
                        continue;
                    }
                    $picked = [];
                    $invalid = false;
                    foreach ($ids as $ciId) {
                        $asset = $this->referenceableAsset($item->tenantId, $ciId, $field);
                        if ($asset === null) { $invalid = true; break; }
                        $picked[] = $this->ciSnapshot($asset);
                    }
                    if ($invalid) {
                        $errors[$name] = 'Select valid referenceable configuration items.';
                        $values[$name] = [];
                        continue;
                    }
                    $values[$name] = $picked;
                    continue;
                }
                $ciId = is_scalar($raw) ? trim((string) $raw) : '';
                if ($ciId === '') {
                    if ($required) {
                        $errors[$name] = $label . ' is required.';
                    }
                    $values[$name] = null;
                    continue;
                }
                $asset = $this->referenceableAsset($item->tenantId, $ciId, $field);
                if ($asset === null) {
                    $errors[$name] = 'Select a valid referenceable configuration item.';
                    $values[$name] = null;
                    continue;
                }
                $values[$name] = $this->ciSnapshot($asset);
                continue;
            }
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            if ($value === '') {
                if ($required) {
                    $errors[$name] = $label . ' is required.';
                }
                $values[$name] = $field['type'] === 'number' ? null : '';
                continue;
            }
            if ($type === 'number') {
                if (!is_numeric($value)) {
                    $errors[$name] = $label . ' must be a number.';
                    $values[$name] = null;
                    continue;
                }
                $num = $value + 0;
                if (isset($field['min']) && is_numeric($field['min']) && $num < (float) $field['min']) {
                    $errors[$name] = $label . ' must be at least ' . $field['min'] . '.';
                }
                if (isset($field['max']) && is_numeric($field['max']) && $num > (float) $field['max']) {
                    $errors[$name] = $label . ' must be at most ' . $field['max'] . '.';
                }
                $values[$name] = $num;
                continue;
            }
            if ($type === 'select') {
                $allowed = $this->fieldOptionValues($field);
                if ($allowed !== [] && !in_array($value, $allowed, true)) {
                    $errors[$name] = 'Select a valid ' . strtolower($label) . '.';
                    continue;
                }
            }
            if ($type === 'email' && !Input::isEmail($value)) {
                $errors[$name] = 'Enter a valid email address for ' . $label . '.';
            }
            if ($type === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
                $errors[$name] = $label . ' must be a valid URL.';
            }
            if ($type === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                $errors[$name] = $label . ' must be a valid date.';
            }
            if (isset($field['minLength']) && is_numeric($field['minLength']) && mb_strlen($value) < (int) $field['minLength']) {
                $errors[$name] = $label . ' must be at least ' . (int) $field['minLength'] . ' characters.';
            }
            if (isset($field['maxLength']) && is_numeric($field['maxLength']) && mb_strlen($value) > (int) $field['maxLength']) {
                $errors[$name] = $label . ' must be ' . (int) $field['maxLength'] . ' characters or fewer.';
            }
            $values[$name] = $value;
        }
        return ['values' => $values, 'errors' => $errors];
    }

    /** @param array<string, mixed> $field @return string[] */
    private function fieldOptionValues(array $field): array
    {
        $options = $field['options'] ?? [];
        if (!is_array($options)) {
            return [];
        }
        $out = [];
        foreach ($options as $option) {
            if (is_array($option)) {
                $value = $option['value'] ?? $option['id'] ?? null;
                if ($value !== null && is_scalar($value)) {
                    $out[] = (string) $value;
                }
            } elseif (is_scalar($option)) {
                $out[] = (string) $option;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ServiceCatalogItemDTO $existing, array &$errors): array
    {
        $tenantId = $ctx->tenant->id;
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Name must be between 2 and 120 characters.';
        }
        $code = strtolower(trim((string) ($input['code'] ?? '')));
        if ($code === '' && $name !== '') {
            $code = Input::slugify($name);
        }
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $code) !== 1) {
            $errors['code'] = 'Code must be 2-61 lowercase letters, numbers or hyphens.';
        } else {
            $dup = $this->repo->findByCode($tenantId, $code);
            if ($dup !== null && ($existing === null || $dup->id !== $existing->id)) {
                $errors['code'] = 'This catalogue code is already in use.';
            }
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 5000) {
            $errors['description'] = 'Description must be 5000 characters or fewer.';
        }
        $category = trim((string) ($input['category'] ?? 'other')) ?: 'other';
        if ($this->lists !== null) {
            if (!$this->lists->isValid($tenantId, DataListService::SERVICE_CATALOG_CATEGORIES, $category)) {
                $errors['category'] = 'Select a valid service catalogue category.';
            }
        } elseif (mb_strlen($category) > 64) {
            $errors['category'] = 'Category must be 64 characters or fewer.';
        }
        $visibility = strtolower(trim((string) ($input['visibility'] ?? 'public')));
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            $errors['visibility'] = 'Select public, internal or hidden visibility.';
            $visibility = 'public';
        }
        $sortOrder = Input::int($input['sortOrder'] ?? 100, 100) ?? 100;
        $active = array_key_exists('active', $input) ? Input::bool($input['active'], true) : true;
        $ownerId = trim((string) ($input['ownerId'] ?? ''));
        if ($ownerId !== '') {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $tenantId) {
                $errors['ownerId'] = 'Select an owner from this tenant.';
                $ownerId = '';
            }
        }
        $supportGroupId = trim((string) ($input['supportGroupId'] ?? ''));
        if ($supportGroupId === '') {
            $errors['supportGroupId'] = 'Select the support queue that owns this catalogue item.';
        } elseif ($this->groups->find($tenantId, $supportGroupId) === null) {
            $errors['supportGroupId'] = 'Select a support group from this tenant.';
            $supportGroupId = '';
        }
        $priority = trim((string) ($input['defaultPriority'] ?? 'medium')) ?: 'medium';
        if ($this->config !== null && $this->config->priority($priority) === null) {
            $errors['defaultPriority'] = 'Select a valid default priority.';
            $priority = 'medium';
        }
        $formFields = $this->validateFormFields($input['formFields'] ?? [], $errors);
        $eligibility = $this->validateEligibility($ctx, $input['eligibility'] ?? [], $errors);
        $entitlement = is_array($input['entitlement'] ?? null) ? $input['entitlement'] : [];
        foreach (['slaResponseMinutes', 'slaResolutionMinutes'] as $k) {
            if (isset($entitlement[$k]) && $entitlement[$k] !== '' && (!is_numeric($entitlement[$k]) || (int) $entitlement[$k] < 0)) {
                $errors[$k] = 'Enter a positive number of minutes.';
            }
        }
        $cost = $input['cost'] ?? null;
        if ($cost !== null && $cost !== '') {
            if (!is_numeric($cost) || (float) $cost < 0) {
                $errors['cost'] = 'Cost must be zero or greater.';
                $cost = null;
            } else {
                $cost = (float) $cost;
            }
        } else {
            $cost = null;
        }
        $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
        if ($currency !== '' && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = 'Enter a 3-letter currency code (e.g. GBP).';
        }
        $approvalRequired = Input::bool($input['approvalRequired'] ?? false, false);
        $approverType = strtolower(trim((string) ($input['approverType'] ?? 'none')));
        if (!in_array($approverType, self::APPROVER_TYPES, true)) {
            $errors['approverType'] = 'Select a valid approver type.';
            $approverType = 'none';
        }
        $threshold = $input['approvalThresholdCost'] ?? null;
        if ($threshold !== null && $threshold !== '') {
            if (!is_numeric($threshold) || (float) $threshold < 0) {
                $errors['approvalThresholdCost'] = 'Approval threshold must be zero or greater.';
                $threshold = null;
            } else {
                $threshold = (float) $threshold;
            }
        } else {
            $threshold = null;
        }
        $checklist = [];
        $rawChecklist = $input['fulfilmentChecklist'] ?? [];
        if (is_string($rawChecklist)) {
            $rawChecklist = preg_split('/\r?\n/', $rawChecklist) ?: [];
        }
        if (is_array($rawChecklist)) {
            foreach ($rawChecklist as $line) {
                if (is_scalar($line) && trim((string) $line) !== '') {
                    $checklist[] = mb_substr(trim((string) $line), 0, 200);
                }
            }
        }
        $duration = $input['fulfilmentDurationMinutes'] ?? null;
        if ($duration !== null && $duration !== '') {
            if (!is_numeric($duration) || (int) $duration < 0) {
                $errors['fulfilmentDurationMinutes'] = 'Fulfilment duration must be zero or greater minutes.';
                $duration = null;
            } else {
                $duration = (int) $duration;
            }
        } else {
            $duration = null;
        }
        $billingModel = strtolower(trim((string) ($input['billingModel'] ?? 'one_time'))) ?: 'one_time';
        if (!in_array($billingModel, ['one_time', 'subscription'], true)) {
            $errors['billingModel'] = 'Select one-time or subscription billing.';
            $billingModel = 'one_time';
        }
        $pricing = $this->validatePricing($input['pricing'] ?? [], $errors);
        $quantityField = trim((string) ($input['quantityField'] ?? ''));
        if ($quantityField !== '') {
            $fieldByName = null;
            foreach ($formFields as $field) {
                if (($field['name'] ?? '') === $quantityField) {
                    $fieldByName = $field;
                    break;
                }
            }
            if ($fieldByName === null || ($fieldByName['type'] ?? '') !== 'number') {
                $errors['quantityField'] = 'Quantity field must reference a numeric request form field.';
                $quantityField = '';
            }
        }
        $productKey = strtolower(trim((string) ($input['productKey'] ?? '')));
        if ($productKey !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $productKey) !== 1) {
            $errors['productKey'] = 'Product key must use lowercase letters, numbers, hyphens or underscores.';
            $productKey = '';
        }
        if ($billingModel === 'subscription' && $productKey === '' && $code !== '') {
            $productKey = $code;
        }
        $removalCatalogItemId = trim((string) ($input['removalCatalogItemId'] ?? ''));
        if ($removalCatalogItemId !== '' && $this->repo->find($tenantId, $removalCatalogItemId) === null) {
            $errors['removalCatalogItemId'] = 'Select an existing removal request catalogue item.';
            $removalCatalogItemId = '';
        }
        $hooks = $this->validateHooks($input['hooks'] ?? [], $billingModel, $errors);
        return [
            'name' => $name,
            'code' => $code,
            'description' => $description,
            'category' => $category,
            'icon' => trim((string) ($input['icon'] ?? 'bi-box-seam')) ?: 'bi-box-seam',
            'color' => trim((string) ($input['color'] ?? 'primary')) ?: 'primary',
            'visibility' => $visibility,
            'sortOrder' => $sortOrder,
            'active' => $active,
            'ownerId' => $ownerId !== '' ? $ownerId : null,
            'supportGroupId' => $supportGroupId !== '' ? $supportGroupId : null,
            'defaultPriority' => $priority,
            'formFields' => $formFields,
            'eligibility' => $eligibility,
            'entitlement' => $entitlement,
            'cost' => $cost,
            'currency' => $currency !== '' ? $currency : null,
            'approvalRequired' => $approvalRequired,
            'approverType' => $approverType,
            'approvalThresholdCost' => $threshold,
            'fulfilmentChecklist' => $checklist,
            'linkedChangeTemplateId' => trim((string) ($input['linkedChangeTemplateId'] ?? '')) ?: null,
            'referenceKnowledgeArticleId' => trim((string) ($input['referenceKnowledgeArticleId'] ?? '')) ?: null,
            'fulfilmentDurationMinutes' => $duration,
            'billingModel' => $billingModel,
            'pricing' => $pricing,
            'quantityField' => $quantityField !== '' ? $quantityField : null,
            'productKey' => $productKey !== '' ? $productKey : null,
            'removalCatalogItemId' => $removalCatalogItemId !== '' ? $removalCatalogItemId : null,
            'hooks' => $hooks,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function validatePricing(mixed $raw, array &$errors): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') {
                return [];
            }
            try {
                $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $errors['pricing'] = 'Pricing lines must be valid JSON.';
                return [];
            }
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_array($raw)) {
            $errors['pricing'] = 'Pricing lines must be a list.';
            return [];
        }
        $out = [];
        $seen = [];
        foreach (array_values($raw) as $index => $line) {
            if (!is_array($line)) {
                $errors['pricing'] = 'Pricing line ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $unit = strtolower(trim((string) ($line['unit'] ?? 'currency')));
            if (!in_array($unit, ['token', 'currency'], true)) {
                $errors['pricing'] = 'Pricing line ' . ($index + 1) . ' must use token or currency.';
                continue;
            }
            $cadence = strtolower(trim((string) ($line['cadence'] ?? 'one_time')));
            if (!in_array($cadence, ['one_time', 'monthly'], true)) {
                $errors['pricing'] = 'Pricing line ' . ($index + 1) . ' must be one_time or monthly.';
                continue;
            }
            $amountRaw = $line['amount'] ?? null;
            if (!is_numeric($amountRaw) || (float) $amountRaw < 0 || (float) $amountRaw > 1000000000) {
                $errors['pricing'] = 'Pricing line ' . ($index + 1) . ' needs an amount of zero or greater.';
                continue;
            }
            $currency = strtoupper(trim((string) ($line['currency'] ?? '')));
            if ($unit === 'currency' && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $errors['pricing'] = 'Currency pricing line ' . ($index + 1) . ' needs a 3-letter currency code.';
                continue;
            }
            $key = $unit . '|' . $cadence;
            if (isset($seen[$key])) {
                $errors['pricing'] = 'Only one pricing line per unit and cadence is allowed.';
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'unit' => $unit,
                'amount' => (float) $amountRaw,
                'cadence' => $cadence,
                'perSeat' => Input::bool($line['perSeat'] ?? false, false),
                'currency' => $unit === 'currency' ? $currency : null,
            ];
            if (count($out) >= 8) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    private function validateHooks(mixed $raw, string $billingModel, array &$errors): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') {
                $raw = [];
            } else {
                try {
                    $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
                } catch (\Throwable) {
                    $errors['hooks'] = 'Fulfilment hooks must be valid JSON.';
                    return [];
                }
            }
        }
        if ($raw === null || $raw === '') {
            $raw = [];
        }
        if (!is_array($raw)) {
            $errors['hooks'] = 'Fulfilment hooks must be an object.';
            return [];
        }
        $allowedKeys = ['activate', 'change', 'deactivate'];
        $allowedHooks = ['work_plaza_inventory'];
        $out = [];
        foreach ($allowedKeys as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = trim((string) (is_scalar($raw[$key]) ? $raw[$key] : ''));
            if ($value === '') {
                continue;
            }
            if (!in_array($value, $allowedHooks, true)) {
                $errors['hooks'] = 'Unknown fulfilment hook for ' . $key . '.';
                continue;
            }
            $out[$key] = $value;
        }
        if ($billingModel === 'subscription') {
            foreach (['activate', 'change'] as $key) {
                if (!array_key_exists($key, $raw)) {
                    $out[$key] = 'work_plaza_inventory';
                }
            }
        }
        return $out;
    }

    /**
     * Normalize a form text value: plain strings stay literal strings, while
     * localized blocks keep non-empty en/de/ru entries. Returns null for
     * invalid/empty values so callers can report a validation error.
     *
     * @return string|array<string, string>|null
     */
    private function cleanLocalizedFormText(mixed $value): string|array|null
    {
        if (is_string($value)) {
            $text = trim($value);
            return $text !== '' ? $text : null;
        }
        if (!is_array($value) || array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach (self::SUPPORTED_LOCALES as $locale) {
            if (!array_key_exists($locale, $value)) {
                continue;
            }
            if (!is_string($value[$locale])) {
                return null;
            }
            $text = trim($value[$locale]);
            if ($text === '') {
                if ($locale === 'en') {
                    return null;
                }
                continue;
            }
            $out[$locale] = $text;
        }
        if (!isset($out['en']) || $out['en'] === '') {
            return null;
        }
        return count($out) === 1 ? $out['en'] : $out;
    }

    /** English source text used in server-side validation messages. */
    private function localizedFormTextEnglish(mixed $value, string $fallback = ''): string
    {
        if (is_array($value)) {
            if (isset($value['en']) && is_string($value['en']) && trim($value['en']) !== '') {
                return trim($value['en']);
            }
            foreach ($value as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return trim($candidate);
                }
            }
            return $fallback;
        }
        if (is_scalar($value)) {
            $text = trim((string) $value);
            return $text !== '' ? $text : $fallback;
        }
        return $fallback;
    }

    /** @return array<int, array<string, mixed>> */
    private function validateFormFields(mixed $raw, array &$errors): array
    {
        if (is_string($raw)) {
            try {
                $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $errors['formFields'] = 'Form fields must be valid JSON.';
                return [];
            }
        }
        if (!is_array($raw)) {
            $errors['formFields'] = 'Form fields must be a list of field definitions.';
            return [];
        }
        $out = [];
        $names = [];
        foreach (array_values($raw) as $index => $field) {
            if (!is_array($field)) {
                $errors['formFields'] = 'Field ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $name = trim((string) ($field['name'] ?? ''));
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) !== 1) {
                $errors['formFields'] = 'Field ' . ($index + 1) . ' needs a valid name (letters, numbers, underscore).';
                continue;
            }
            if (isset($names[$name])) {
                $errors['formFields'] = 'Duplicate form field name: ' . $name;
                continue;
            }
            $type = strtolower(trim((string) ($field['type'] ?? 'text')));
            if (!in_array($type, self::FIELD_TYPES, true)) {
                $errors['formFields'] = 'Field ' . $name . ' has an unsupported type.';
                continue;
            }
            $label = $this->cleanLocalizedFormText($field['label'] ?? null);
            if ($label === null) {
                $errors['formFields'] = 'Field ' . $name . ' needs a label.';
                continue;
            }
            $clean = [
                'name' => $name, 'label' => $label, 'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'col' => max(1, min(12, (int) ($field['col'] ?? 12))),
            ];
            foreach (['default', 'min', 'max', 'minLength', 'maxLength', 'rows'] as $key) {
                if (array_key_exists($key, $field) && is_scalar($field[$key])) {
                    $clean[$key] = $field[$key];
                }
            }
            $textValid = true;
            foreach (['placeholder', 'help', 'emptyOption'] as $key) {
                if (!array_key_exists($key, $field)) {
                    continue;
                }
                $rawText = $field[$key];
                if (is_scalar($rawText)) {
                    $clean[$key] = (string) $rawText;
                    continue;
                }
                $normalized = $this->cleanLocalizedFormText($rawText);
                if ($normalized === null) {
                    $errors['formFields'] = 'Field ' . $name . ' has an invalid ' . $key . ' translation.';
                    $textValid = false;
                    break;
                }
                $clean[$key] = $normalized;
            }
            if (!$textValid) {
                continue;
            }
            if (in_array($type, ['select', 'checkbox-group'], true)) {
                $options = [];
                $seenOptions = [];
                foreach ((is_array($field['options'] ?? null) ? $field['options'] : []) as $option) {
                    if (is_array($option)) {
                        $value = $option['value'] ?? $option['id'] ?? null;
                        if ($value !== null && is_scalar($value) && trim((string) $value) !== '') {
                            $optionValue = (string) $value;
                            if (isset($seenOptions[$optionValue])) {
                                $errors['formFields'] = 'Field ' . $name . ' has duplicate option value: ' . $optionValue . '.';
                                continue;
                            }
                            $seenOptions[$optionValue] = true;
                            $optionLabelRaw = $option['label'] ?? $option['name'] ?? $optionValue;
                            if (is_array($optionLabelRaw)) {
                                $optionLabel = $this->cleanLocalizedFormText($optionLabelRaw);
                                if ($optionLabel === null) {
                                    $errors['formFields'] = 'Field ' . $name . ' option ' . $optionValue . ' has an invalid label translation.';
                                    continue;
                                }
                            } else {
                                $optionLabel = (string) (is_scalar($optionLabelRaw) ? $optionLabelRaw : $optionValue);
                            }
                            $options[] = ['value' => $optionValue, 'label' => $optionLabel];
                        }
                    } elseif (is_scalar($option) && trim((string) $option) !== '') {
                        $optionValue = (string) $option;
                        if (isset($seenOptions[$optionValue])) {
                            $errors['formFields'] = 'Field ' . $name . ' has duplicate option value: ' . $optionValue . '.';
                            continue;
                        }
                        $seenOptions[$optionValue] = true;
                        $options[] = ['value' => $optionValue, 'label' => $optionValue];
                    }
                }
                if ($options === []) {
                    $errors['formFields'] = 'Field ' . $name . ' needs at least one option.';
                    continue;
                }
                $clean['options'] = $options;
            }
            if (in_array($type, ['ci-select', 'ci-multiselect'], true)) {
                $ciTypes = [];
                $validTypes = $this->config !== null ? $this->config->assetTypeIds() : [];
                foreach ((is_array($field['ciTypes'] ?? null) ? $field['ciTypes'] : []) as $candidate) {
                    if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                        $candidate = strtolower(trim((string) $candidate));
                        if ($validTypes === [] || in_array($candidate, $validTypes, true)) {
                            $ciTypes[] = $candidate;
                        }
                    }
                }
                if ($ciTypes !== []) {
                    $clean['ciTypes'] = array_values(array_unique($ciTypes));
                }
            }
            $names[$name] = true;
            $out[] = $clean;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function validateEligibility(AuthContextDTO $ctx, mixed $raw, array &$errors): array
    {
        if (is_string($raw)) {
            try {
                $raw = trim($raw) === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $errors['eligibility'] = 'Eligibility rules must be valid JSON.';
                return [];
            }
        }
        if (!is_array($raw)) {
            $errors['eligibility'] = 'Eligibility rules must be an object.';
            return [];
        }
        $out = [];
        $mode = ($raw['mode'] ?? 'all') === 'any' ? 'any' : 'all';
        $out['mode'] = $mode;
        foreach (['roles', 'groups', 'organisations', 'contracts', 'locations', 'ciIds'] as $key) {
            $listRaw = $raw[$key] ?? [];
            if (is_string($listRaw)) {
                $listRaw = array_map('trim', explode(',', $listRaw));
            }
            $list = [];
            foreach ((is_array($listRaw) ? $listRaw : []) as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $list[] = trim((string) $value);
                }
            }
            $list = array_values(array_unique($list));
            if ($key === 'roles' && $this->config !== null) {
                $validRoles = $this->config->roleIds();
                $list = array_values(array_filter($list, static fn (string $r): bool => in_array($r, $validRoles, true)));
            }
            if ($key === 'groups') {
                $list = array_values(array_filter($list, fn (string $g): bool => $this->groups->find($ctx->tenant->id, $g) !== null));
            }
            if ($list !== []) {
                $out[$key] = $list;
            }
        }
        return $out;
    }
}
