<?php

declare(strict_types=1);

namespace TinyTickets\Settings;

/**
 * Declarative typed app-settings schema. Core owns load/save/validation,
 * encryption/write-only summaries, permissions, audit, read-only enforcement
 * and transfer export/import policy; persisted document shapes stay app-owned.
 */
final class AppSettingsDefinition
{
    /**
     * @param array<string, array{
     *   type?:string, default?:mixed, options?:string[], required?:bool,
     *   write_only?:bool, encrypted?:bool, storage_key?:string,
     *   min?:int|float, max?:int|float, validate?:callable
     * }> $fields
     * @param array<string,string> $permissions operation (read|manage) => permission
     * @param 'include'|'exclude'|string[] $exportPolicy
     * @param array<string,mixed> $formFields optional admin form metadata
     * @param array<string,mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $appId,
        public readonly string $file,
        public readonly array $fields,
        public readonly array $permissions = [],
        public readonly string $defaultDocumentLabel = 'settings',
        public readonly ?\Closure $customValidator = null,
        public readonly ?\Closure $auditSink = null,
        public readonly string|array $exportPolicy = 'include',
        public readonly bool $audit = true,
        public readonly bool $writeTimestamps = true,
        public readonly array $formFields = [],
        public readonly array $metadata = [],
        public readonly ?\Closure $authorize = null,
    ) {
        if (trim($id) === '' || trim($file) === '' || $fields === []) {
            throw new \InvalidArgumentException('App settings definition requires an id, file and fields.');
        }
        foreach ($fields as $name => $spec) {
            if (!is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new \InvalidArgumentException('Invalid app settings field name: ' . (string) $name);
            }
            $type = (string) ($spec['type'] ?? 'string');
            if (!in_array($type, ['string', 'bool', 'int', 'float', 'string_list', 'enum', 'object'], true)) {
                throw new \InvalidArgumentException('Unsupported app settings field type: ' . $type);
            }
        }
    }

    /** @return array<string,mixed> */
    public function defaults(): array
    {
        $out = [];
        foreach ($this->fields as $name => $spec) {
            if (array_key_exists('default', $spec)) {
                $out[$name] = $spec['default'];
            } else {
                $out[$name] = match ((string) ($spec['type'] ?? 'string')) {
                    'bool' => false,
                    'int' => 0,
                    'float' => 0.0,
                    'string_list' => [],
                    'object' => [],
                    default => null,
                };
            }
        }
        return $out;
    }

    /** @return string[] */
    public function fieldNames(): array
    {
        return array_keys($this->fields);
    }

    public function permissionFor(string $operation): ?string
    {
        $permission = $this->permissions[$operation] ?? null;
        return is_string($permission) && trim($permission) !== '' ? trim($permission) : null;
    }

    /** @return string[] */
    public function exportableFieldNames(): array
    {
        if ($this->exportPolicy === 'exclude') {
            return [];
        }
        $names = [];
        foreach ($this->fields as $name => $spec) {
            if (!empty($spec['write_only']) || !empty($spec['encrypted'])) {
                continue;
            }
            if (is_array($this->exportPolicy) && !in_array($name, $this->exportPolicy, true)) {
                continue;
            }
            $names[] = $name;
        }
        return $names;
    }
}
