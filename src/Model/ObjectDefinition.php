<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Declarative object type in an AppModel object tree. */
final class ObjectDefinition
{
    public const OWNER_FIELD = 'ownerId';
    public const OWNER_TEAM_FIELD = 'ownerTeamId';
    public const SHARED_WITH_FIELD = 'sharedWith';

    /**
     * Universal ownership metadata convention: declared object fields may
     * include these names and list them in ownershipFields; values follow
     * ResourceOwnership (ownerId, ownerTeamId, sharedWith with optional
     * capability ceilings).
     *
     * @return string[]
     */
    public static function standardOwnershipFields(): array
    {
        return [self::OWNER_FIELD, self::OWNER_TEAM_FIELD, self::SHARED_WITH_FIELD];
    }

    /** @param array<string,FieldDefinition> $fields @param string[] $children @param string[] $ownershipFields @param array<string,string> $forms @param array<string,mixed> $navigation @param array<string,mixed> $lifecycle @param array<string,MethodDefinition> $methods @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $description = '',
        public readonly string $icon = 'bi-square',
        public readonly ?string $parent = null,
        public readonly array $children = [],
        public readonly string $scope = 'tenant',
        public readonly array $fields = [],
        public readonly array $ownershipFields = [],
        public readonly array $forms = [],
        public readonly ?string $storage = null,
        public readonly array $lifecycle = [],
        public readonly array $navigation = [],
        public readonly array $methods = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '') {
            throw new InvalidArgumentException('AppModel object requires an id.');
        }
        if (trim($label) === '') {
            throw new InvalidArgumentException('AppModel object ' . $id . ' requires a label.');
        }
        if (!in_array($scope, ['tenant', 'platform'], true)) {
            throw new InvalidArgumentException('Invalid AppModel object scope for ' . $id . ': ' . $scope);
        }
        foreach ($fields as $field) {
            if (!$field instanceof FieldDefinition) {
                throw new InvalidArgumentException('Object ' . $id . ' contains an invalid field descriptor.');
            }
        }
        foreach ($methods as $method) {
            if (!$method instanceof MethodDefinition) {
                throw new InvalidArgumentException('Object ' . $id . ' contains an invalid method descriptor.');
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $id = trim((string) ($data['id'] ?? ''));
        $fields = [];
        foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $key => $fieldData) {
            if (is_string($fieldData)) {
                $fields[$fieldData] = FieldDefinition::fromArray($fieldData, []);
            } elseif (is_array($fieldData) && isset($fieldData['name']) && is_string($fieldData['name'])) {
                $fields[$fieldData['name']] = FieldDefinition::fromArray($fieldData['name'], $fieldData);
            } elseif (is_string($key) && $key !== '') {
                $fields[$key] = FieldDefinition::fromArray($key, $fieldData);
            }
        }
        $forms = [];
        if (is_array($data['forms'] ?? null)) {
            foreach ($data['forms'] as $kind => $form) {
                if (is_string($kind) && is_string($form) && trim($form) !== '') {
                    $forms[$kind] = trim($form);
                }
            }
        }
        if (isset($data['form']) && is_string($data['form']) && trim($data['form']) !== '') {
            $forms['create'] ??= trim($data['form']);
        }
        $ownership = [];
        foreach (is_array($data['ownershipFields'] ?? null) ? $data['ownershipFields'] : [] as $field) {
            if (is_string($field) && trim($field) !== '') {
                $ownership[] = trim($field);
            }
        }
        $children = [];
        foreach (is_array($data['children'] ?? null) ? $data['children'] : [] as $child) {
            if (is_string($child) && trim($child) !== '') {
                $children[] = trim($child);
            }
        }
        $methods = [];
        foreach (is_array($data['methods'] ?? null) ? $data['methods'] : [] as $key => $rawMethod) {
            if ($rawMethod instanceof MethodDefinition) {
                $methods[$rawMethod->operation] = $rawMethod;
                continue;
            }
            if (!is_array($rawMethod)) {
                continue;
            }
            if (!isset($rawMethod['operation']) && is_string($key)) {
                $rawMethod['operation'] = $key;
            }
            $method = MethodDefinition::fromArray($rawMethod);
            if (isset($methods[$method->operation])) {
                throw new InvalidArgumentException('Duplicate method operation on object ' . $id . ': ' . $method->operation);
            }
            $methods[$method->operation] = $method;
        }
        return new self(
            id: $id,
            label: trim((string) ($data['label'] ?? $id)),
            description: (string) ($data['description'] ?? ''),
            icon: trim((string) ($data['icon'] ?? 'bi-square')) ?: 'bi-square',
            parent: isset($data['parent']) && is_string($data['parent']) && trim($data['parent']) !== '' ? trim($data['parent']) : null,
            children: array_values(array_unique($children)),
            scope: (string) ($data['scope'] ?? 'tenant'),
            fields: $fields,
            ownershipFields: array_values(array_unique($ownership)),
            forms: $forms,
            storage: isset($data['storage']) && is_string($data['storage']) && trim($data['storage']) !== '' ? trim($data['storage']) : null,
            lifecycle: is_array($data['lifecycle'] ?? null) ? $data['lifecycle'] : [],
            navigation: is_array($data['navigation'] ?? null) ? $data['navigation'] : [],
            methods: $methods,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'icon' => $this->icon,
            'parent' => $this->parent,
            'children' => $this->children,
            'scope' => $this->scope,
            'fields' => array_map(static fn (FieldDefinition $field): array => $field->toArray(), array_values($this->fields)),
            'ownershipFields' => $this->ownershipFields,
            'forms' => $this->forms,
            'storage' => $this->storage,
            'lifecycle' => $this->lifecycle,
            'navigation' => $this->navigation,
            'methods' => array_map(static fn (MethodDefinition $m): array => $m->toArray(), array_values($this->methods)),
            'metadata' => $this->metadata,
        ];
    }
}
