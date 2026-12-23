<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\DataListRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DataListEntryDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Shared tenant-manageable option lists for data-driven forms and plugin/
 * built-in controlled vocabularies. Base entries are immutable; tenant data
 * administrators can add/relabel/deactivate custom entries per list according
 * to the list descriptor's contributed actions, fields and permissions.
 */
final class DataListService
{
    public const ENVIRONMENTS = 'environments';
    public const SERVICE_CATALOG = 'service_catalog';
    public const SERVICE_CATALOG_CATEGORIES = 'service_catalog_categories';

    public function __construct(
        private readonly DataListRepositoryInterface $repo,
        private readonly DataAdminRegistry $registry,
    ) {
    }

    /** @return array<string, array<string, mixed>> */
    public function descriptors(?AuthContextDTO $ctx = null): array
    {
        return $this->registry->publicOptionLists($ctx);
    }

    /** @return string[] */
    public function listKeys(?string $tenantId = null): array
    {
        return array_keys($this->registry->optionListDefinitions($tenantId));
    }

    /** @return array<string, mixed> */
    private function definition(string $listKey, ?string $tenantId = null): array
    {
        $definition = $this->registry->optionListDefinition($tenantId, $listKey);
        if ($definition === null) {
            throw HttpException::validation(['listKey' => 'Select a valid option list.']);
        }
        return $definition;
    }

    /** @return DataListEntryDTO[] */
    public function baseEntries(string $listKey): array
    {
        $definition = $this->definition($listKey);
        $out = [];
        foreach (($definition['base'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $id = (string) ($raw['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $icon = (string) ($raw['icon'] ?? ($listKey === self::SERVICE_CATALOG_CATEGORIES ? 'bi-tag' : ''));
            $color = (string) ($raw['color'] ?? ($listKey === self::SERVICE_CATALOG_CATEGORIES ? 'primary' : ''));
            $out[] = new DataListEntryDTO(
                $id,
                '',
                $listKey,
                (string) ($raw['label'] ?? $id),
                (string) ($raw['description'] ?? ''),
                true,
                true,
                '',
                '',
                $icon,
                $color,
                max(0, (int) ($raw['sortOrder'] ?? 100))
            );
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function listFor(AuthContextDTO $ctx, string $listKey, bool $includeInactive = false): array
    {
        $this->definition($listKey, $ctx->tenant->id);
        $rows = [];
        foreach ($this->baseEntries($listKey) as $base) {
            $rows[] = $base->toPublicArray();
        }
        foreach ($this->repo->forTenant($ctx->tenant->id) as $entry) {
            if ($entry->listKey !== $listKey || (!$includeInactive && !$entry->active)) {
                continue;
            }
            $rows[] = $entry->toPublicArray();
        }
        return $rows;
    }

    /** @return array<int,array{id:string,label:string,description:string,icon:string,color:string,sortOrder:int}> */
    public function optionsFor(string $tenantId, string $listKey): array
    {
        $definition = $this->registry->optionListDefinition($tenantId, $listKey);
        if ($definition === null) {
            return [];
        }
        $row = static fn (DataListEntryDTO $e): array => [
            'id' => $e->id,
            'label' => $e->label,
            'description' => $e->description,
            'icon' => $e->icon,
            'color' => $e->color,
            'sortOrder' => $e->sortOrder,
        ];
        $options = [];
        foreach ($this->baseEntries($listKey) as $base) {
            $options[$base->id] = $row($base);
        }
        foreach ($this->repo->forTenant($tenantId) as $entry) {
            if ($entry->listKey === $listKey && $entry->active) {
                $options[$entry->id] = $row($entry);
            }
        }
        return array_values($options);
    }

    /** @return array<string,array<int,array{id:string,label:string,description:string}>> */
    public function optionsAll(string $tenantId): array
    {
        $out = [];
        foreach ($this->listKeys($tenantId) as $key) {
            $out[$key] = $this->optionsFor($tenantId, $key);
        }
        return $out;
    }

    public function isValid(string $tenantId, string $listKey, string $id): bool
    {
        if ($this->registry->optionListDefinition($tenantId, $listKey) === null) {
            return false;
        }
        foreach ($this->optionsFor($tenantId, $listKey) as $opt) {
            if ($opt['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    public function labelFor(string $tenantId, string $listKey, string $id): string
    {
        foreach ($this->optionsFor($tenantId, $listKey) as $opt) {
            if ($opt['id'] === $id) {
                return $opt['label'];
            }
        }
        foreach ($this->baseEntries($listKey) as $base) {
            if ($base->id === $id) {
                return $base->label;
            }
        }
        return $id;
    }

    /** @param array<string, mixed> $definition */
    private function requireAction(AuthContextDTO $ctx, array $definition, string $action): void
    {
        if (!in_array($action, (array) ($definition['actions'] ?? []), true)) {
            throw HttpException::forbidden('This option list does not allow the ' . $action . ' action.');
        }
        if (!$this->registry->canOptionListAction($ctx, $definition, $action)) {
            throw HttpException::forbidden('You do not have permission to manage option lists.');
        }
    }

    /** @param array<string, mixed> $definition */
    private function allowsField(array $definition, string $field): bool
    {
        return in_array($field, (array) ($definition['fields'] ?? []), true);
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     * @return array{0:string,1:string,2:int}
     */
    private function appearance(array $definition, string $listKey, array $input, ?DataListEntryDTO $existing, array &$errors): array
    {
        $categoryList = $listKey === self::SERVICE_CATALOG_CATEGORIES;
        $defaultIcon = $existing?->icon ?? ($categoryList ? 'bi-tag' : '');
        $defaultColor = $existing?->color ?? ($categoryList ? 'primary' : '');
        $defaultSort = $existing?->sortOrder ?? 100;
        $icon = $defaultIcon;
        if ($this->allowsField($definition, 'icon') && Input::has($input, 'icon')) {
            $icon = trim((string) ($input['icon'] ?? ''));
            if ($icon !== '' && preg_match('/^bi-[a-z0-9-]+$/', $icon) !== 1) {
                $errors['icon'] = 'Icon must be a Bootstrap Icons class such as bi-pc-display.';
            }
        }
        $color = $defaultColor;
        if ($this->allowsField($definition, 'color') && Input::has($input, 'color')) {
            $color = strtolower(trim((string) ($input['color'] ?? '')));
            if ($color !== '' && !in_array($color, ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'], true)) {
                $errors['color'] = 'Select a valid badge colour.';
            }
        }
        $sortOrder = $defaultSort;
        if ($this->allowsField($definition, 'sortOrder') && Input::has($input, 'sortOrder')) {
            $sortOrder = Input::int($input['sortOrder'], 100) ?? 100;
            if ($sortOrder < 0 || $sortOrder > 9999) {
                $errors['sortOrder'] = 'Sort order must be between 0 and 9999.';
            }
        }
        return [$icon, $color, $sortOrder];
    }

    public function create(AuthContextDTO $ctx, array $input): DataListEntryDTO
    {
        $listKey = trim(Input::str($input, 'listKey', '') ?? '');
        $definition = $this->registry->optionListDefinition($ctx->tenant->id, $listKey);
        if ($definition === null) {
            throw HttpException::validation(['listKey' => 'Select a valid option list.']);
        }
        $this->requireAction($ctx, $definition, 'create');
        $now = Dates::now();
        $errors = [];
        $label = trim(Input::str($input, 'label', '') ?? '');
        if ($this->allowsField($definition, 'label') && (mb_strlen($label) < 1 || mb_strlen($label) > 100)) {
            $errors['label'] = 'Label must be between 1 and 100 characters.';
        }
        $rawId = trim(Input::str($input, 'id', '') ?? '');
        $id = $rawId !== '' ? Input::slugify($rawId) : Input::slugify($label);
        if ($id === '') {
            $id = 'item_' . bin2hex(random_bytes(3));
        }
        foreach ($this->baseEntries($listKey) as $base) {
            if ($base->id === $id) {
                $errors['id'] = 'This id is reserved by the immutable base list.';
            }
        }
        foreach ($this->repo->forTenant($ctx->tenant->id) as $entry) {
            if ($entry->listKey === $listKey && $entry->id === $id) {
                $errors['id'] = 'A custom entry with this id already exists for this list.';
            }
        }
        [$icon, $color, $sortOrder] = $this->appearance($definition, $listKey, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $description = $this->allowsField($definition, 'description') ? trim(Input::str($input, 'description', '') ?? '') : '';
        $entry = new DataListEntryDTO($id, $ctx->tenant->id, $listKey, $label, $description, true, false, $now, $now, $icon, $color, $sortOrder);
        $this->repo->save($entry);
        return $entry;
    }

    public function update(AuthContextDTO $ctx, string $listKey, string $id, array $input): DataListEntryDTO
    {
        $definition = $this->registry->optionListDefinition($ctx->tenant->id, $listKey);
        if ($definition === null) {
            throw HttpException::validation(['listKey' => 'Select a valid option list.']);
        }
        $requestedDeactivate = array_key_exists('active', $input) && !Input::bool($input['active'], true);
        $this->requireAction($ctx, $definition, $requestedDeactivate ? 'deactivate' : 'update');
        $entry = $this->repo->find($ctx->tenant->id, $listKey, $id);
        if ($entry === null) {
            throw HttpException::notFound('List entry not found or belongs to the immutable base list.', 'list_entry_not_found');
        }
        $errors = [];
        if ($this->allowsField($definition, 'label') && Input::has($input, 'label')) {
            $label = trim(Input::str($input, 'label', '') ?? '');
            if (mb_strlen($label) < 1 || mb_strlen($label) > 100) {
                $errors['label'] = 'Label must be between 1 and 100 characters.';
            } else {
                $entry->label = $label;
            }
        }
        if ($this->allowsField($definition, 'description') && Input::has($input, 'description')) {
            $entry->description = trim(Input::str($input, 'description', '') ?? '');
        }
        if ($this->allowsField($definition, 'active') && Input::has($input, 'active')) {
            $entry->active = Input::bool($input['active'], $entry->active);
        }
        [$entry->icon, $entry->color, $entry->sortOrder] = $this->appearance($definition, $listKey, $input, $entry, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $entry->updatedAt = Dates::now();
        $this->repo->save($entry);
        return $entry;
    }

    public function deactivate(AuthContextDTO $ctx, string $listKey, string $id): DataListEntryDTO
    {
        return $this->update($ctx, $listKey, $id, ['active' => false]);
    }
}
