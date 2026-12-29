<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/**
 * App/core offline migration metadata: legacy role and permission mappings
 * plus declarative ownership document normalization.
 */
final class FrameworkMigrationDefinition
{
    /** @param array<string,string|string[]> $roleMappings @param array<string,string> $permissionMappings @param FrameworkOwnershipMigrationDefinition[] $ownershipDocuments */
    public function __construct(
        public readonly array $roleMappings = [],
        public readonly array $permissionMappings = [],
        public readonly array $ownershipDocuments = [],
        public readonly string $source = 'descriptor',
    ) {
        foreach ($roleMappings as $legacy => $targets) {
            if (!is_string($legacy) || trim($legacy) === '') {
                throw new InvalidArgumentException('Framework role migration keys must be non-empty strings in ' . $source);
            }
            $list = is_array($targets) ? $targets : [$targets];
            if ($list === []) {
                throw new InvalidArgumentException('Framework role migration for ' . $legacy . ' requires a target role in ' . $source);
            }
            foreach ($list as $target) {
                if (!is_string($target) || trim($target) === '') {
                    throw new InvalidArgumentException('Invalid role migration target for ' . $legacy . ' in ' . $source);
                }
            }
        }
        foreach ($permissionMappings as $legacy => $target) {
            if (!is_string($legacy) || trim($legacy) === '' || !is_string($target) || trim($target) === '') {
                throw new InvalidArgumentException('Framework permission migration mappings must be non-empty strings in ' . $source);
            }
        }
        foreach ($ownershipDocuments as $document) {
            if (!$document instanceof FrameworkOwnershipMigrationDefinition) {
                throw new InvalidArgumentException('Ownership migration documents must be FrameworkOwnershipMigrationDefinition instances in ' . $source);
            }
        }
    }

    public static function fromArray(array $data, string $source = 'descriptor'): self
    {
        $roles = [];
        foreach (is_array($data['roleMappings'] ?? null) ? $data['roleMappings'] : [] as $legacy => $targets) {
            if (is_string($legacy) && trim($legacy) !== '') {
                if (is_string($targets)) {
                    $targets = trim($targets);
                } elseif (is_array($targets)) {
                    $targets = array_values(array_map(static fn (mixed $target): string => trim((string) $target), $targets));
                }
                $roles[trim($legacy)] = $targets;
            }
        }
        $permissions = [];
        foreach (is_array($data['permissionMappings'] ?? null) ? $data['permissionMappings'] : [] as $legacy => $target) {
            if (is_string($legacy) && trim($legacy) !== '' && is_string($target) && trim($target) !== '') {
                $permissions[trim($legacy)] = trim($target);
            }
        }
        $documents = [];
        foreach (is_array($data['ownershipDocuments'] ?? null) ? $data['ownershipDocuments'] : [] as $raw) {
            if (!is_array($raw)) {
                throw new InvalidArgumentException('Ownership migration documents must be objects in ' . $source);
            }
            $documents[] = FrameworkOwnershipMigrationDefinition::fromArray($raw);
        }
        return new self(
            roleMappings: $roles,
            permissionMappings: $permissions,
            ownershipDocuments: $documents,
            source: $source,
        );
    }
}
