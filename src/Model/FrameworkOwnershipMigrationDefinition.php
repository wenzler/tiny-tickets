<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/**
 * Declarative offline ownership normalization for one persisted document.
 *
 * App runtime providers declare which legacy fields carry user ownership,
 * owning-team ownership and shared-with team consumption metadata so the
 * framework migration can rewrite documents to the standard ownerId /
 * ownerTeamId / sharedWith shape without app-specific migration code.
 */
final class FrameworkOwnershipMigrationDefinition
{
    public const SCOPES = ['tenant', 'platform'];
    public const FIELD_KINDS = ['user', 'team', 'shares'];

    /** @param array<string, array{sources:string[],kind:string,required:bool,hasDefault:bool,default:mixed}> $fields @param string[] $removeFields */
    public function __construct(
        public readonly string $file,
        public readonly string $appId = '',
        public readonly string $scope = 'tenant',
        public readonly string $collection = 'items',
        public readonly array $fields = [],
        public readonly array $removeFields = [],
    ) {
        if (preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $file) !== 1 || str_contains($file, '..')) {
            throw new InvalidArgumentException('Invalid framework migration document path: ' . $file);
        }
        if ($appId !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $appId) !== 1) {
            throw new InvalidArgumentException('Invalid framework migration app id: ' . $appId);
        }
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('Invalid framework migration scope: ' . $scope);
        }
        if (preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/', $collection) !== 1) {
            throw new InvalidArgumentException('Invalid framework migration collection path: ' . $collection);
        }
        if ($fields === []) {
            throw new InvalidArgumentException('Ownership migration document ' . $file . ' requires at least one field mapping.');
        }
        foreach ($fields as $field => $spec) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $field) !== 1) {
                throw new InvalidArgumentException('Invalid ownership field name: ' . (string) $field);
            }
            if (!in_array($spec['kind'] ?? null, self::FIELD_KINDS, true)) {
                throw new InvalidArgumentException('Invalid ownership field kind for ' . $file . '#' . $field);
            }
            if (($spec['sources'] ?? []) === []) {
                throw new InvalidArgumentException('Ownership field ' . $file . '#' . $field . ' requires at least one source field.');
            }
            foreach ($spec['sources'] as $source) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $source) !== 1) {
                    throw new InvalidArgumentException('Invalid ownership source field for ' . $file . '#' . $field . ': ' . (string) $source);
                }
            }
        }
        foreach ($removeFields as $removeField) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $removeField) !== 1) {
                throw new InvalidArgumentException('Invalid legacy field to remove for ' . $file . ': ' . (string) $removeField);
            }
        }
    }

    /** @return self */
    public static function fromArray(array $data): self
    {
        $file = trim((string) ($data['file'] ?? ''));
        $fields = [];
        foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $field => $raw) {
            if (!is_string($field) || trim($field) === '') {
                throw new InvalidArgumentException('Ownership migration field names must be strings in ' . $file);
            }
            $raw = is_array($raw) ? $raw : [];
            $sources = $raw['from'] ?? $raw['sources'] ?? [$field];
            if (is_string($sources)) {
                $sources = [$sources];
            }
            $cleanSources = [];
            foreach (is_array($sources) ? $sources : [] as $source) {
                if (is_string($source) && trim($source) !== '') {
                    $cleanSources[] = trim($source);
                }
            }
            $hasDefault = array_key_exists('default', $raw);
            $fields[trim($field)] = [
                'sources' => array_values(array_unique($cleanSources)),
                'kind' => strtolower(trim((string) ($raw['kind'] ?? $raw['type'] ?? 'user'))),
                'required' => (bool) ($raw['required'] ?? false),
                'hasDefault' => $hasDefault,
                'default' => $hasDefault ? $raw['default'] : null,
            ];
        }
        $remove = [];
        foreach (is_array($data['removeFields'] ?? $data['remove'] ?? null) ? ($data['removeFields'] ?? $data['remove']) : [] as $field) {
            if (is_string($field) && trim($field) !== '') {
                $remove[] = trim($field);
            }
        }
        return new self(
            file: $file,
            appId: trim((string) ($data['appId'] ?? '')),
            scope: strtolower(trim((string) ($data['scope'] ?? 'tenant'))),
            collection: trim((string) ($data['collection'] ?? 'items')) ?: 'items',
            fields: $fields,
            removeFields: array_values(array_unique($remove)),
        );
    }
}
