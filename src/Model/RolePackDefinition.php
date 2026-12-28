<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Versioned app-owned role pack referencing declared capabilities and scope kinds. */
final class RolePackDefinition
{
    /** @param array<string,RoleDefinition> $roles @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $version,
        public readonly string $description = '',
        public readonly array $roles = [],
        public readonly array $metadata = [],
    ) {
        if (trim($id) === '' || trim($label) === '' || trim($version) === '') {
            throw new InvalidArgumentException('Role pack requires id, label and version.');
        }
        foreach ($roles as $role) {
            if (!$role instanceof RoleDefinition) {
                throw new InvalidArgumentException('Role pack ' . $id . ' contains an invalid role definition.');
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $roles = [];
        foreach (is_array($data['roles'] ?? null) ? $data['roles'] : [] as $key => $rawRole) {
            if ($rawRole instanceof RoleDefinition) {
                $roles[$rawRole->id] = $rawRole;
                continue;
            }
            if (!is_array($rawRole)) {
                continue;
            }
            if (!isset($rawRole['id']) && is_string($key)) {
                $rawRole['id'] = $key;
            }
            $role = RoleDefinition::fromArray($rawRole);
            $roles[$role->id] = $role;
        }
        return new self(
            id: trim((string) ($data['id'] ?? '')),
            label: trim((string) ($data['label'] ?? $data['id'] ?? '')),
            version: trim((string) ($data['version'] ?? '')),
            description: (string) ($data['description'] ?? ''),
            roles: $roles,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'version' => $this->version,
            'description' => $this->description,
            'roles' => array_map(static fn (RoleDefinition $role): array => $role->toArray(), array_values($this->roles)),
            'metadata' => $this->metadata,
        ];
    }
}
