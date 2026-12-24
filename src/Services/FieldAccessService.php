<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * Data-driven field-level permissions for sensitive API fields. Facets layer
 * on existing object/scope permissions and return explicit read/write access
 * maps for projection/redaction in services and frontend metadata.
 */
final class FieldAccessService
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<string,array<string,mixed>> */
    public function facets(): array
    {
        $cfg = $this->config->get('fieldAccess', []);
        $facets = is_array($cfg) && is_array($cfg['facets'] ?? null) ? $cfg['facets'] : [];
        return array_filter($facets, 'is_array');
    }

    /** @return string[] */
    public function facetFields(string $facet): array
    {
        $row = $this->facets()[$facet] ?? [];
        return is_array($row['fields'] ?? null) ? array_values(array_map('strval', $row['fields'])) : [];
    }

    public function canRead(AuthContextDTO $ctx, string $facet, bool $selfContext = false): bool
    {
        $definition = $this->facets()[$facet] ?? null;
        if (!is_array($definition)) {
            return true;
        }
        if ($selfContext && !empty($definition['selfReadAllowed'])) {
            return true;
        }
        return $this->anyPermission($ctx, is_array($definition['readPermissions'] ?? null) ? $definition['readPermissions'] : []);
    }

    public function canWrite(AuthContextDTO $ctx, string $facet): bool
    {
        $definition = $this->facets()[$facet] ?? null;
        if (!is_array($definition)) {
            return true;
        }
        return $this->anyPermission($ctx, is_array($definition['writePermissions'] ?? null) ? $definition['writePermissions'] : []);
    }

    /** @return array<string,bool> */
    public function accessMap(AuthContextDTO $ctx, bool $selfContext = false): array
    {
        $map = [];
        foreach (array_keys($this->facets()) as $facet) {
            $map[$facet] = [
                'read' => $this->canRead($ctx, $facet, $selfContext),
                'write' => $this->canWrite($ctx, $facet),
            ];
        }
        return $map;
    }

    /** @return array<string,mixed> */
    public function metadata(AuthContextDTO $ctx): array
    {
        $out = [];
        foreach ($this->facets() as $id => $definition) {
            $out[$id] = [
                'id' => $id,
                'label' => (string) ($definition['label'] ?? $id),
                'fields' => array_values(array_map('strval', is_array($definition['fields'] ?? null) ? $definition['fields'] : [])),
                'selfReadAllowed' => (bool) ($definition['selfReadAllowed'] ?? false),
                'access' => [
                    'read' => $this->canRead($ctx, $id),
                    'write' => $this->canWrite($ctx, $id),
                ],
                'readPermissions' => array_values(array_map('strval', is_array($definition['readPermissions'] ?? null) ? $definition['readPermissions'] : [])),
                'writePermissions' => array_values(array_map('strval', is_array($definition['writePermissions'] ?? null) ? $definition['writePermissions'] : [])),
            ];
        }
        return ['facets' => $out, 'access' => $this->accessMap($ctx)];
    }

    /**
     * Remove fields the actor cannot read and add them to redactedFields.
     *
     * @param array<string,mixed> $data
     * @param string[] $fields
     * @return array<string,mixed>
     */
    public function redact(array $data, AuthContextDTO $ctx, string $facet, array $fields, bool $selfContext = false): array
    {
        if ($this->canRead($ctx, $facet, $selfContext)) {
            return $data;
        }
        $redacted = is_array($data['redactedFields'] ?? null) ? $data['redactedFields'] : [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                unset($data[$field]);
                if (!in_array($field, $redacted, true)) {
                    $redacted[] = $field;
                }
            }
        }
        if ($redacted !== []) {
            $data['redactedFields'] = $redacted;
        }
        return $data;
    }

    public function assertCanWrite(AuthContextDTO $ctx, string $facet): void
    {
        if (!$this->canWrite($ctx, $facet)) {
            throw HttpException::forbidden('You do not have permission to change ' . strtolower((string) ($this->facets()[$facet]['label'] ?? $facet)) . '.');
        }
    }

    /** @param string[] $permissions */
    private function anyPermission(AuthContextDTO $ctx, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            $permission = (string) $permission;
            if (str_starts_with($permission, 'core:delegated.')) {
                if (CorePolicies::hasDelegatedArea($ctx, substr($permission, strlen('core:delegated.')), $permission)) {
                    return true;
                }
                continue;
            }
            if ($this->authorization !== null) {
                if ($this->authorization->allowsCapability($ctx, $permission)) {
                    return true;
                }
            } elseif ($ctx->can($permission)) {
                return true;
            }
        }
        return false;
    }
}
