<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Settings\AppSettingsDefinition;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;

/** Generic typed app-settings service with sanitized summaries and audit. */
final class AppSettingsService
{
    /** @var array<string, AppSettingsDefinition> */
    private array $definitions = [];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly UserRepositoryInterface $users,
        private readonly AuthorizationService $authorization,
        private readonly ?DomainAuditService $audit = null,
        private readonly bool $readOnly = false,
    ) {
    }

    public function register(AppSettingsDefinition $definition): void
    {
        if (isset($this->definitions[$definition->id])) {
            throw new \RuntimeException('Duplicate app settings definition: ' . $definition->id);
        }
        $this->definitions[$definition->id] = $definition;
    }

    public function definition(string $id): AppSettingsDefinition
    {
        $definition = $this->definitions[$id] ?? null;
        if ($definition === null) {
            throw new \RuntimeException('Unknown app settings definition: ' . $id);
        }
        return $definition;
    }

    /** @return string[] */
    public function ids(): array
    {
        $ids = array_keys($this->definitions);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @return array<string,mixed> public settings (secrets/write-only omitted) */
    public function read(string $tenantId, string $id): array
    {
        $definition = $this->definition($id);
        $doc = $this->store->readTenant($tenantId, $definition->file, $this->defaultDoc($definition));
        return $this->publicSummary($definition, $doc);
    }

    /** @return array{settings:array<string,mixed>,access:array<string,bool>,permissions:array<string,bool>} */
    public function get(AuthContextDTO $ctx, string $id): array
    {
        $definition = $this->definition($id);
        $canRead = $this->allows($definition, $ctx, 'read');
        if (!$canRead) {
            throw HttpException::forbidden('You do not have permission to view these settings.');
        }
        $canManage = $this->allows($definition, $ctx, 'manage');
        return [
            'settings' => $this->read($ctx->tenant->id, $id),
            'access' => ['read' => true, 'manage' => $canManage],
            'permissions' => ['canManage' => $canManage],
        ];
    }

    /** @return array{settings:array<string,mixed>,access:array<string,bool>,permissions:array<string,bool>} */
    public function save(AuthContextDTO $ctx, string $id, array $input): array
    {
        $definition = $this->definition($id);
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Settings cannot be changed.', 'read_only');
        }
        if (!$this->allows($definition, $ctx, 'manage')) {
            throw HttpException::forbidden('You do not have permission to manage these settings.');
        }
        $tenantId = $ctx->tenant->id;
        $current = $this->store->readTenant($tenantId, $definition->file, $this->defaultDoc($definition));
        $beforePublic = $this->publicSummary($definition, $current);
        $errors = [];
        $doc = $current;
        $doc['version'] = (int) ($doc['version'] ?? 1) ?: 1;
        $secret = $this->users->appSecret();
        foreach ($definition->fields as $name => $spec) {
            if (!array_key_exists($name, $input)) {
                if (!array_key_exists($name, $doc) && array_key_exists('default', $spec)) {
                    $doc[$name] = $spec['default'];
                }
                continue;
            }
            $raw = $input[$name];
            $type = (string) ($spec['type'] ?? 'string');
            $storageKey = (string) ($spec['storage_key'] ?? $name);
            if (!empty($spec['encrypted']) || !empty($spec['write_only'])) {
                if (!empty($spec['encrypted'])) {
                    if ($raw === null || $raw === '') {
                        $doc[$storageKey] = null;
                        continue;
                    }
                    if (!is_string($raw)) {
                        $errors[$name] = 'Value must be a string.';
                        continue;
                    }
                    $doc[$storageKey] = Crypto::encrypt($raw, $secret);
                    continue;
                }
                // Plain write-only field: store but never expose in summaries.
                if (!is_scalar($raw) && $raw !== null) {
                    $errors[$name] = 'Value must be scalar.';
                    continue;
                }
                $doc[$storageKey] = $raw;
                continue;
            }
            $value = $raw;
            if ($type === 'string') {
                if (!is_scalar($value) && $value !== null) {
                    $errors[$name] = 'Value must be a string.';
                    continue;
                }
                $value = $value === null ? '' : trim((string) $value);
                if (!empty($spec['required']) && $value === '') {
                    $errors[$name] = 'This field is required.';
                    continue;
                }
                if (isset($spec['min']) && mb_strlen($value) < (int) $spec['min']) {
                    $errors[$name] = 'Value is too short.';
                    continue;
                }
                if (isset($spec['max']) && mb_strlen($value) > (int) $spec['max']) {
                    $errors[$name] = 'Value is too long.';
                    continue;
                }
            } elseif ($type === 'bool') {
                if (!is_bool($value) && !is_int($value) && !is_string($value)) {
                    $errors[$name] = 'Value must be true or false.';
                    continue;
                }
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    $errors[$name] = 'Value must be true or false.';
                    continue;
                }
            } elseif ($type === 'int') {
                if (!is_numeric($value) || (string) (int) $value !== trim((string) $value)) {
                    $errors[$name] = 'Value must be a whole number.';
                    continue;
                }
                $value = (int) $value;
                if (isset($spec['min']) && $value < (int) $spec['min']) {
                    $errors[$name] = 'Value is below the minimum.';
                    continue;
                }
                if (isset($spec['max']) && $value > (int) $spec['max']) {
                    $errors[$name] = 'Value is above the maximum.';
                    continue;
                }
            } elseif ($type === 'float') {
                if (!is_numeric($value)) {
                    $errors[$name] = 'Value must be numeric.';
                    continue;
                }
                $value = (float) $value;
            } elseif ($type === 'string_list') {
                if (is_string($value)) {
                    $value = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $value) ?: []), static fn (string $v): bool => $v !== ''));
                }
                if (!is_array($value)) {
                    $errors[$name] = 'Value must be a list of strings.';
                    continue;
                }
                $clean = [];
                foreach ($value as $item) {
                    if (!is_scalar($item)) {
                        $errors[$name] = 'List entries must be strings.';
                        continue 2;
                    }
                    $text = trim((string) $item);
                    if ($text !== '' && !in_array($text, $clean, true)) {
                        $clean[] = $text;
                    }
                }
                $value = $clean;
            } elseif ($type === 'enum') {
                if (!is_scalar($value) || !in_array((string) $value, array_map('strval', $spec['options'] ?? []), true)) {
                    $errors[$name] = 'Select a valid option.';
                    continue;
                }
                $value = (string) $value;
            } elseif ($type === 'object') {
                if (!is_array($value)) {
                    $errors[$name] = 'Value must be an object.';
                    continue;
                }
            }
            if (isset($spec['validate']) && is_callable($spec['validate'])) {
                $result = ($spec['validate'])($value, $input, $ctx, $current);
                if (is_string($result) && $result !== '') {
                    $errors[$name] = $result;
                    continue;
                }
            }
            $doc[$storageKey] = $value;
        }
        if ($definition->customValidator !== null) {
            $custom = ($definition->customValidator)($doc, $input, $ctx, $current);
            if (is_array($custom) && $custom !== []) {
                $errors = array_merge($errors, $custom);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($definition->writeTimestamps) {
            $doc['updatedAt'] = Dates::now();
            $doc['updatedBy'] = $ctx->actorId();
            $doc['updatedByName'] = $ctx->actorName();
        }
        $definition->file;
        $this->store->mutateTenant($tenantId, $definition->file, static function (array &$stored) use ($doc): void {
            $stored = $doc;
        }, $this->defaultDoc($definition));
        $afterPublic = $this->publicSummary($definition, $doc);
        $changed = [];
        foreach ($definition->fieldNames() as $field) {
            if (($beforePublic[$field] ?? null) !== ($afterPublic[$field] ?? null)) {
                $changed[] = $field;
            }
        }
        if ($definition->audit) {
            $entry = [
                'action' => 'settings.updated',
                'outcome' => 'success',
                'actorId' => $ctx->actorId(),
                'actorName' => $ctx->actorName(),
                'actorType' => $ctx->actorKind(),
                'targetType' => 'app_settings',
                'targetId' => $definition->id,
                'targetLabel' => $definition->appId . ' ' . $definition->defaultDocumentLabel,
                'summary' => 'Updated ' . $definition->id . ' settings.',
                'details' => ['appId' => $definition->appId, 'changed' => $changed, 'values' => array_intersect_key($afterPublic, array_flip($changed))],
            ];
            $this->audit?->record($tenantId, $entry, 'settings:' . $definition->id . ':' . ($doc['updatedAt'] ?? Dates::now()));
            if ($definition->auditSink !== null) {
                ($definition->auditSink)($ctx, $tenantId, $beforePublic, $afterPublic, $changed);
            }
        }
        $canManage = $this->allows($definition, $ctx, 'manage');
        return [
            'settings' => $afterPublic,
            'access' => ['read' => true, 'manage' => $canManage],
            'permissions' => ['canManage' => $canManage],
        ];
    }

    /** @return array<string,mixed> */
    public function export(string $tenantId, string $id): array
    {
        $definition = $this->definition($id);
        $names = $definition->exportableFieldNames();
        if ($names === []) {
            return [];
        }
        $summary = $this->read($tenantId, $id);
        $export = array_intersect_key($summary, array_flip($names));
        if ($definition->writeTimestamps) {
            foreach (['updatedAt', 'updatedByName'] as $key) {
                if (array_key_exists($key, $summary)) {
                    $export[$key] = $summary[$key];
                }
            }
        }
        return $export;
    }

    /** @return int number of imported field values */
    public function import(string $tenantId, string $id, array $data, bool $dry = false, string $updatedByName = 'Tenant import'): int
    {
        $definition = $this->definition($id);
        $names = $definition->exportableFieldNames();
        $clean = [];
        foreach ($names as $name) {
            if (array_key_exists($name, $data)) {
                $clean[$name] = $data[$name];
            }
        }
        if ($clean === []) {
            return 0;
        }
        if ($dry) {
            return count($clean);
        }
        $doc = $this->store->readTenant($tenantId, $definition->file, $this->defaultDoc($definition));
        $doc['version'] = (int) ($doc['version'] ?? 1) ?: 1;
        foreach ($clean as $name => $value) {
            $storageKey = (string) ($definition->fields[$name]['storage_key'] ?? $name);
            $doc[$storageKey] = $value;
        }
        if ($definition->writeTimestamps) {
            $doc['updatedAt'] = Dates::now();
            $doc['updatedBy'] = 'import';
            $doc['updatedByName'] = $updatedByName;
        }
        $this->store->mutateTenant($tenantId, $definition->file, static function (array &$stored) use ($doc): void {
            $stored = $doc;
        }, $this->defaultDoc($definition));
        return count($clean);
    }

    /** @return array<string,mixed> */
    public function formMetadata(string $id): array
    {
        $definition = $this->definition($id);
        return [
            'id' => $definition->id,
            'appId' => $definition->appId,
            'fields' => $definition->fields,
            'formFields' => $definition->formFields,
            'metadata' => $definition->metadata,
            'exportPolicy' => $definition->exportPolicy,
        ];
    }

    /** @param array<string,mixed> $doc @return array<string,mixed> */
    private function publicSummary(AppSettingsDefinition $definition, array $doc): array
    {
        $out = [];
        foreach ($definition->fields as $name => $spec) {
            $storageKey = (string) ($spec['storage_key'] ?? $name);
            if (!empty($spec['encrypted']) || !empty($spec['write_only'])) {
                $out['has' . ucfirst($name)] = isset($doc[$storageKey]) && $doc[$storageKey] !== '' && $doc[$storageKey] !== null;
                continue;
            }
            $out[$name] = $doc[$storageKey] ?? ($spec['default'] ?? null);
        }
        if ($definition->writeTimestamps) {
            $out['updatedAt'] = $doc['updatedAt'] ?? null;
            $out['updatedByName'] = $doc['updatedByName'] ?? null;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function defaultDoc(AppSettingsDefinition $definition): array
    {
        return array_replace(['version' => 1], $definition->defaults());
    }

    private function allows(AppSettingsDefinition $definition, AuthContextDTO $ctx, string $operation): bool
    {
        if ($definition->authorize !== null) {
            return (bool) ($definition->authorize)($ctx, $operation, $this);
        }
        $permission = $definition->permissionFor($operation);
        if ($permission === null) {
            return $ctx->isMasterAdmin();
        }
        return $ctx->can($permission) || $this->authorization->allowsCapability($ctx, $permission);
    }
}
