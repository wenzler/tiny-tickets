<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Dto\AuthorizationDecisionDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Normalized registry of core authorization policies. Existing configured
 * roles and permission bundles are seeded as the baseline capability layer;
 * modules/apps contribute object policies through
 * AuthorizationPolicyContributorInterface without modifying this service.
 */
final class AuthorizationPolicyRegistry
{
    public const SCHEMA = 'tiny-tickets-security-catalog-v1';
    public const SCHEMA_VERSION = 1;

    /** @var array<string, array{permissions:string[]}> */
    private array $roles = [];
    /** @var array<string, true> */
    private array $permissions = [];
    /** @var array<string, array<string, mixed>> */
    private array $objectTypes = [];
    /** @var array<string, string> */
    private array $sources = [];
    private ?string $snapshotVersionCache = null;

    public function __construct(private readonly ItsmConfig $config)
    {
        $all = $config->all();
        $configured = is_array($all['permissions'] ?? null) ? $all['permissions'] : [];
        $roleIds = $config->roleIds();
        foreach (array_keys($configured) as $roleId) {
            if (is_string($roleId) && $roleId !== '') {
                $roleIds[] = $roleId;
            }
        }
        foreach (array_values(array_unique($roleIds)) as $roleId) {
            $roleId = Roles::canonical((string) $roleId);
            if ($roleId === '') {
                continue;
            }
            $rolePerms = $configured[$roleId] ?? $config->permissionsForRole($roleId);
            $clean = [];
            foreach (is_array($rolePerms) ? $rolePerms : [] as $permission) {
                if (is_string($permission) && trim($permission) !== '' && !in_array(trim($permission), $clean, true)) {
                    $clean[] = trim($permission);
                }
            }
            $definition = $config->role($roleId) ?? [];
            $landingRoutes = [];
            foreach (is_array($definition['landingRoutes'] ?? null) ? $definition['landingRoutes'] : [] as $appId => $route) {
                if (is_string($appId) && trim($appId) !== '' && is_string($route) && str_starts_with(trim($route), '/')) {
                    $landingRoutes[trim($appId)] = trim($route);
                }
            }
            $this->roles[$roleId] = [
                'id' => $roleId,
                'label' => (string) ($definition['label'] ?? $roleId),
                'description' => (string) ($definition['description'] ?? ''),
                'rank' => (int) ($definition['rank'] ?? 0),
                'color' => (string) ($definition['color'] ?? 'secondary'),
                'platformScoped' => (bool) ($definition['platformScoped'] ?? false),
                'landingRoutes' => $landingRoutes,
                'permissions' => $clean,
            ];
            foreach ($clean as $permission) {
                $this->permissions[$permission] = true;
            }
        }
        $this->permissions['*'] = true;
        ksort($this->permissions);
    }

    /** @param string[] $permissions Register additional valid permission/capability ids (e.g. AppModel capabilities). */
    public function registerPermissions(array $permissions): void
    {
        $this->snapshotVersionCache = null;
        foreach ($permissions as $permission) {
            if (!is_string($permission) || trim($permission) === '') {
                continue;
            }
            $this->permissions[trim($permission)] = true;
        }
        $this->permissions['*'] = true;
        ksort($this->permissions);
    }

    /** @param array<string,mixed> $definition App-owned role-pack role metadata/policy definition. */
    public function registerRole(array $definition): void
    {
        $this->snapshotVersionCache = null;
        $roleId = Roles::canonical((string) ($definition['id'] ?? ''));
        if ($roleId === '' || isset($this->roles[$roleId])) {
            return;
        }
        $permissions = [];
        foreach (is_array($definition['permissions'] ?? null) ? $definition['permissions'] : [] as $permission) {
            if (is_string($permission) && trim($permission) !== '') {
                $permissions[] = trim($permission);
                $this->permissions[trim($permission)] = true;
            }
        }
        $landingRoutes = [];
        foreach (is_array($definition['landingRoutes'] ?? null) ? $definition['landingRoutes'] : [] as $appId => $route) {
            if (is_string($appId) && trim($appId) !== '' && is_string($route) && str_starts_with(trim($route), '/')) {
                $landingRoutes[trim($appId)] = trim($route);
            }
        }
        $this->roles[$roleId] = [
            'id' => $roleId,
            'label' => (string) ($definition['label'] ?? $roleId),
            'description' => (string) ($definition['description'] ?? ''),
            'rank' => (int) ($definition['rank'] ?? 0),
            'color' => (string) ($definition['color'] ?? 'secondary'),
            'platformScoped' => (bool) ($definition['platformScoped'] ?? false),
            'landingRoutes' => $landingRoutes,
            'permissions' => array_values(array_unique($permissions)),
        ];
        $this->permissions['*'] = true;
        ksort($this->permissions);
    }

    /** @return array<string, array<string, mixed>> shared role definitions keyed by canonical role id */
    public function roleDefinitions(): array
    {
        return $this->roles;
    }

    public function hasOperation(string $objectType, string $operation): bool
    {
        $policy = $this->objectTypes[strtolower(trim($objectType))] ?? null;
        return $policy !== null && isset($policy['operations'][strtolower(trim($operation))]);
    }

    public function registerContributor(AuthorizationPolicyContributorInterface $contributor, ?string $defaultAppId = null): void
    {
        $this->registerDescriptor($contributor->authorizationPolicy(), get_class($contributor), $defaultAppId);
    }

    /**
     * Register and validate one policy descriptor. All object types in the
     * descriptor are validated before any of them are committed.
     *
     * @param array<string, mixed> $descriptor
     */
    public function registerDescriptor(array $descriptor, string $source = 'descriptor', ?string $defaultAppId = null): void
    {
        $this->snapshotVersionCache = null;
        $appId = trim((string) ($descriptor['appId'] ?? $defaultAppId ?? 'core'));
        if ($appId === '') {
            $appId = 'core';
        }
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $appId) !== 1) {
            throw new RuntimeException(sprintf('Invalid authorization policy appId "%s" from %s.', $appId, $source));
        }
        $objectTypes = $descriptor['objectTypes'] ?? [];
        if (!is_array($objectTypes)) {
            throw new RuntimeException(sprintf('Authorization policy objectTypes must be an array in %s.', $source));
        }
        $normalized = [];
        $normalizedSources = [];
        if (array_is_list($objectTypes)) {
            foreach ($objectTypes as $definition) {
                if (!is_array($definition) || trim((string) ($definition['id'] ?? '')) === '') {
                    throw new RuntimeException(sprintf('Authorization policy list object types require an id in %s.', $source));
                }
                $id = $this->normalizeName((string) $definition['id'], 'object type', $source);
                if (isset($normalized[$id])) {
                    throw new RuntimeException(sprintf('Duplicate authorization object type "%s" in %s.', $id, $source));
                }
                $normalized[$id] = $this->normalizeObjectType($id, $definition, $appId, $source);
                $normalizedSources[$id] = $source;
            }
        } else {
            foreach ($objectTypes as $rawId => $definition) {
                if (!is_string($rawId) || trim($rawId) === '' || !is_array($definition)) {
                    throw new RuntimeException(sprintf('Invalid authorization object type declaration in %s.', $source));
                }
                $id = $this->normalizeName($rawId, 'object type', $source);
                if (isset($normalized[$id])) {
                    throw new RuntimeException(sprintf('Duplicate authorization object type "%s" in %s.', $id, $source));
                }
                $normalized[$id] = $this->normalizeObjectType($id, $definition, $appId, $source);
                $normalizedSources[$id] = $source;
            }
        }
        foreach (array_keys($normalized) as $id) {
            if (isset($this->objectTypes[$id])) {
                throw new RuntimeException(sprintf(
                    'Duplicate authorization object type "%s" declared by %s and %s.',
                    $id,
                    $this->sources[$id] ?? 'unknown source',
                    $source
                ));
            }
        }
        foreach ($normalized as $id => $policy) {
            $this->objectTypes[$id] = $policy;
            $this->sources[$id] = $normalizedSources[$id];
        }
    }

    /** @param array<string, mixed> $definition @return array<string, mixed> */
    private function normalizeObjectType(string $id, array $definition, string $appId, string $source): array
    {
        $label = trim((string) ($definition['label'] ?? $id));
        if ($label === '') {
            $label = $id;
        }
        $objectScopes = $this->normalizeScopeTypes($definition['scopeTypes'] ?? [RoleAssignmentDTO::SCOPE_TENANT], $source, $id);
        $rawOperations = $definition['operations'] ?? null;
        if (!is_array($rawOperations) || $rawOperations === []) {
            throw new RuntimeException(sprintf('Authorization object type "%s" in %s must declare at least one operation.', $id, $source));
        }
        $operations = [];
        if (array_is_list($rawOperations)) {
            foreach ($rawOperations as $entry) {
                $config = [];
                $rawName = $entry;
                if (is_array($entry)) {
                    $rawName = $entry['id'] ?? $entry['name'] ?? null;
                    $config = $entry;
                }
                if (!is_string($rawName) || trim($rawName) === '') {
                    throw new RuntimeException(sprintf('Invalid operation declaration for "%s" in %s.', $id, $source));
                }
                $name = $this->normalizeName($rawName, 'operation', $source);
                if (isset($operations[$name])) {
                    throw new RuntimeException(sprintf('Duplicate authorization operation "%s" on object type "%s" in %s.', $name, $id, $source));
                }
                $operations[$name] = ['name' => $name, 'permissions' => [], 'tenantPermissions' => null, 'skipTokenCheck' => false, 'capabilityOnly' => false, 'appScopes' => [], 'scopeTypes' => $objectScopes, 'overrideRoles' => [], 'scopeFields' => []];
                $operations[$name] = $this->applyOperationConfig($operations[$name], $config, $objectScopes, $source, $id);
            }
        } else {
            foreach ($rawOperations as $rawName => $config) {
                if (!is_string($rawName) || trim($rawName) === '') {
                    throw new RuntimeException(sprintf('Invalid operation name for "%s" in %s.', $id, $source));
                }
                $name = $this->normalizeName($rawName, 'operation', $source);
                if (isset($operations[$name])) {
                    throw new RuntimeException(sprintf('Duplicate authorization operation "%s" on object type "%s" in %s.', $name, $id, $source));
                }
                $operations[$name] = ['name' => $name, 'permissions' => [], 'tenantPermissions' => null, 'skipTokenCheck' => false, 'capabilityOnly' => false, 'appScopes' => [], 'scopeTypes' => $objectScopes, 'overrideRoles' => [], 'scopeFields' => []];
                if (is_string($config)) {
                    $config = ['permission' => $config];
                } elseif ($config === null) {
                    $config = [];
                } elseif (!is_array($config)) {
                    throw new RuntimeException(sprintf('Invalid operation config for "%s.%s" in %s.', $id, $name, $source));
                }
                $operations[$name] = $this->applyOperationConfig($operations[$name], $config, $objectScopes, $source, $id);
            }
        }

        $objectOverrides = $this->normalizeOverrideRoles($definition, $source, $id);
        foreach ($operations as $name => $operation) {
            $operations[$name]['overrideRoles'] = array_values(array_unique(array_merge($objectOverrides, $operation['overrideRoles'])));
            $operations[$name]['scopeTypes'] = $this->normalizeScopeTypes($operation['scopeTypes'], $source, $id . '.' . $name);
        }

        $permissionGrants = $definition['permissionGrants'] ?? [];
        if (!is_array($permissionGrants)) {
            throw new RuntimeException(sprintf('permissionGrants must be an array for "%s" in %s.', $id, $source));
        }
        foreach ($permissionGrants as $opName => $permissions) {
            $targetOps = (string) $opName === '*' ? array_keys($operations) : [$this->normalizeName((string) $opName, 'operation', $source)];
            foreach ($targetOps as $opNameNormalized) {
                if (!isset($operations[$opNameNormalized])) {
                    throw new RuntimeException(sprintf('Unknown operation "%s" in permissionGrants for "%s" in %s.', $opNameNormalized, $id, $source));
                }
                $permissions = $this->normalizePermissionList($permissions, $source, $id . '.' . $opNameNormalized);
                $operations[$opNameNormalized]['permissions'] = array_values(array_unique(array_merge($operations[$opNameNormalized]['permissions'], $permissions)));
            }
        }

        $appScopes = $definition['appScopes'] ?? [];
        if (!is_array($appScopes)) {
            throw new RuntimeException(sprintf('appScopes must be an array for "%s" in %s.', $id, $source));
        }
        foreach ($appScopes as $opName => $scopes) {
            $targetOps = (string) $opName === '*' ? array_keys($operations) : [$this->normalizeName((string) $opName, 'operation', $source)];
            foreach ($targetOps as $opNameNormalized) {
                if (!isset($operations[$opNameNormalized])) {
                    throw new RuntimeException(sprintf('Unknown operation "%s" in appScopes for "%s" in %s.', $opNameNormalized, $id, $source));
                }
                $scopes = $this->normalizeStringList(is_array($scopes) ? $scopes : [$scopes], 'app scope', $source, false);
                $operations[$opNameNormalized]['appScopes'] = array_values(array_unique(array_merge($operations[$opNameNormalized]['appScopes'], $scopes)));
            }
        }

        $roleGrants = $definition['roleGrants'] ?? [];
        if (!is_array($roleGrants)) {
            throw new RuntimeException(sprintf('roleGrants must be an array for "%s" in %s.', $id, $source));
        }
        $normalizedRoleGrants = [];
        foreach ($roleGrants as $roleId => $grantOps) {
            $roleId = Roles::canonical((string) $roleId);
            if ($roleId === '' || !isset($this->roles[$roleId])) {
                throw new RuntimeException(sprintf('Unknown role "%s" in roleGrants for "%s" in %s.', $roleId, $id, $source));
            }
            $grantOps = is_array($grantOps) ? $grantOps : [$grantOps];
            $clean = [];
            foreach ($grantOps as $opName) {
                if (!is_string($opName) || trim($opName) === '') {
                    throw new RuntimeException(sprintf('Invalid operation in roleGrants for "%s" in %s.', $roleId, $source));
                }
                $opName = $this->normalizeName($opName, 'operation', $source);
                if ($opName === '*') {
                    $clean = array_merge($clean, array_keys($operations));
                    continue;
                }
                if (!isset($operations[$opName])) {
                    throw new RuntimeException(sprintf('Unknown operation "%s" in roleGrants for "%s" in %s.', $opName, $id, $source));
                }
                $clean[] = $opName;
            }
            $normalizedRoleGrants[$roleId] = array_values(array_unique($clean));
        }

        $ownershipHooks = $this->normalizeHookList($definition['ownership'] ?? $definition['ownershipHooks'] ?? [], array_keys($operations), $source, 'ownership', ['matches', 'callback', 'check'], true);
        $aclHooks = $this->normalizeHookList($definition['acl'] ?? $definition['aclHooks'] ?? [], array_keys($operations), $source, 'acl', ['grants', 'allows', 'check', 'callback'], false);
        $constraintHooks = $this->normalizeHookList($definition['constraints'] ?? $definition['constraintHooks'] ?? [], array_keys($operations), $source, 'constraint', ['check', 'callback'], false);
        $visibilityHooks = $this->normalizeVisibilityHooks($definition['visibility'] ?? $definition['visibilityHooks'] ?? [], $source, $id);

        return [
            'id' => $id,
            'appId' => $appId,
            'label' => $label,
            'scopeTypes' => $objectScopes,
            'operations' => $operations,
            'roleGrants' => $normalizedRoleGrants,
            'overrideRoles' => $objectOverrides,
            'ownershipHooks' => $ownershipHooks,
            'aclHooks' => $aclHooks,
            'constraintHooks' => $constraintHooks,
            'visibilityHooks' => $visibilityHooks,
        ];
    }

    /** @param array<string, mixed> $operation @param array<string, mixed> $config @param string[] $objectScopes @return array<string, mixed> */
    private function applyOperationConfig(array $operation, array $config, array $objectScopes, string $source, string $typeId): array
    {
        $permissions = $config['permissions'] ?? ($config['permission'] ?? []);
        if (is_string($permissions)) {
            $permissions = [$permissions];
        }
        if (!is_array($permissions) || $permissions === []) {
            $permissions = [];
        } elseif (!array_is_list($permissions)) {
            throw new RuntimeException(sprintf('Operation permissions must be a list for "%s.%s" in %s.', $typeId, $operation['name'], $source));
        }
        $operation['permissions'] = $this->normalizePermissionList($permissions, $source, $typeId . '.' . $operation['name']);
        if (array_key_exists('tenantPermissions', $config)) {
            $tenantPermissions = $config['tenantPermissions'];
            if (is_string($tenantPermissions)) {
                $tenantPermissions = [$tenantPermissions];
            }
            if (!is_array($tenantPermissions)) {
                throw new RuntimeException(sprintf('Operation tenantPermissions must be a list for "%s.%s" in %s.', $typeId, $operation['name'], $source));
            }
            $operation['tenantPermissions'] = $this->normalizePermissionList($tenantPermissions, $source, $typeId . '.' . $operation['name']);
        }
        $operation['skipTokenCheck'] = !empty($config['skipTokenCheck']);
        $operation['capabilityOnly'] = !empty($config['capabilityOnly']);
        if (array_key_exists('scopeTypes', $config)) {
            $operation['scopeTypes'] = $this->normalizeScopeTypes($config['scopeTypes'], $source, $typeId . '.' . $operation['name']);
        } else {
            $operation['scopeTypes'] = $objectScopes;
        }
        if (array_key_exists('appScopes', $config)) {
            $scopes = is_array($config['appScopes']) ? $config['appScopes'] : [$config['appScopes']];
            $operation['appScopes'] = $this->normalizeStringList($scopes, 'app scope', $source, false);
        }
        $operation['overrideRoles'] = $this->normalizeOverrideRoles($config, $source, $typeId . '.' . $operation['name']);
        $operation['scopeFields'] = $this->normalizeScopeFields($config['scopeFields'] ?? [], $source, $typeId . '.' . $operation['name']);
        return $operation;
    }

    /** @param array<string, mixed> $definition @return string[] */
    private function normalizeOverrideRoles(array $definition, string $source, string $context): array
    {
        $roles = [];
        if (isset($definition['overrideRoles'])) {
            $raw = is_array($definition['overrideRoles']) ? $definition['overrideRoles'] : [$definition['overrideRoles']];
            foreach ($raw as $roleId) {
                $roleId = Roles::canonical((string) $roleId);
                if ($roleId === '' || !isset($this->roles[$roleId])) {
                    throw new RuntimeException(sprintf('Unknown override role "%s" for "%s" in %s.', $roleId, $context, $source));
                }
                $roles[] = $roleId;
            }
        }
        if (!empty($definition['allowMasterOverride']) || !empty($definition['masterOverride'])) {
            $roles[] = Roles::MASTER;
        }
        if (!empty($definition['allowAdminOverride']) || !empty($definition['tenantAdminOverride'])) {
            $roles[] = Roles::TENANT_ADMIN;
        }
        foreach ($roles as $roleId) {
            if (!isset($this->roles[$roleId])) {
                throw new RuntimeException(sprintf('Unknown override role "%s" for "%s" in %s.', $roleId, $context, $source));
            }
        }
        return array_values(array_unique($roles));
    }

    /** @return string[] */
    private function normalizeScopeTypes(mixed $scopeTypes, string $source, string $context): array
    {
        if (is_string($scopeTypes)) {
            $scopeTypes = [$scopeTypes];
        }
        if (!is_array($scopeTypes) || $scopeTypes === []) {
            $scopeTypes = [RoleAssignmentDTO::SCOPE_TENANT];
        }
        $clean = [];
        foreach ($scopeTypes as $scopeType) {
            $scopeType = strtolower(trim((string) $scopeType));
            if (!in_array($scopeType, RoleAssignmentDTO::SCOPE_TYPES, true)) {
                throw new RuntimeException(sprintf('Unknown scope type "%s" for "%s" in %s.', $scopeType, $context, $source));
            }
            if (!in_array($scopeType, $clean, true)) {
                $clean[] = $scopeType;
            }
        }
        return $clean;
    }

    /** @return array<string, string[]> */
    private function normalizeScopeFields(mixed $scopeFields, string $source, string $context): array
    {
        if (!is_array($scopeFields)) {
            return [];
        }
        $out = [];
        foreach ($scopeFields as $scopeType => $fields) {
            $scopeType = strtolower(trim((string) $scopeType));
            if (!in_array($scopeType, RoleAssignmentDTO::SCOPE_TYPES, true)) {
                throw new RuntimeException(sprintf('Unknown scope type "%s" in scopeFields for "%s" in %s.', $scopeType, $context, $source));
            }
            $fields = is_array($fields) ? $fields : [$fields];
            $clean = [];
            foreach ($fields as $field) {
                if (is_string($field) && trim($field) !== '' && !in_array(trim($field), $clean, true)) {
                    $clean[] = trim($field);
                }
            }
            if ($clean !== []) {
                $out[$scopeType] = $clean;
            }
        }
        return $out;
    }

    /** @return string[] */
    private function normalizePermissionList(mixed $permissions, string $source, string $context): array
    {
        $permissions = is_string($permissions) ? [$permissions] : $permissions;
        if (!is_array($permissions)) {
            throw new RuntimeException(sprintf('Authorization permissions must be an array for "%s" in %s.', $context, $source));
        }
        $clean = [];
        foreach ($permissions as $permission) {
            if (!is_string($permission) || trim($permission) === '') {
                throw new RuntimeException(sprintf('Invalid permission reference for "%s" in %s.', $context, $source));
            }
            $permission = trim($permission);
            if (!array_key_exists($permission, $this->permissions)) {
                throw new RuntimeException(sprintf('Unknown permission "%s" referenced by "%s" in %s.', $permission, $context, $source));
            }
            if (!in_array($permission, $clean, true)) {
                $clean[] = $permission;
            }
        }
        return $clean;
    }

    /** @return string[] */
    private function normalizeStringList(mixed $values, string $label, string $source, bool $allowWildcard = true): array
    {
        $values = is_string($values) ? [$values] : $values;
        if (!is_array($values)) {
            throw new RuntimeException(sprintf('Invalid %s list in %s.', $label, $source));
        }
        $clean = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new RuntimeException(sprintf('Invalid %s value in %s.', $label, $source));
            }
            $value = trim($value);
            if (!$allowWildcard && $value === '*') {
                throw new RuntimeException(sprintf('Wildcard %s is not allowed in %s.', $label, $source));
            }
            if (!in_array($value, $clean, true)) {
                $clean[] = $value;
            }
        }
        return $clean;
    }

    private function normalizeName(string $name, string $kind, string $source): string
    {
        $name = strtolower(trim($name));
        if (preg_match('/^[a-z][a-z0-9_.-]{0,127}$/', $name) !== 1) {
            throw new RuntimeException(sprintf('Invalid authorization %s name "%s" in %s.', $kind, $name, $source));
        }
        return $name;
    }

    /**
     * @param string[] $operations
     * @param string[] $callbackKeys
     * @return array<int, array{operations:string[], callback:callable}>
     */
    private function normalizeHookList(mixed $input, array $operations, string $source, string $kind, array $callbackKeys, bool $supportsOwnerFields): array
    {
        if ($input === null || $input === []) {
            return [];
        }
        $entries = (is_callable($input) || (is_array($input) && (isset($input['operations']) || isset($input['fields']) || isset($input['field'])))) ? [$input] : $input;
        if (!is_array($entries)) {
            throw new RuntimeException(sprintf('Authorization %s hooks must be a callable or list in %s.', $kind, $source));
        }
        $out = [];
        foreach ($entries as $entry) {
            if (is_callable($entry)) {
                $entry = ['callback' => $entry];
            }
            if (!is_array($entry)) {
                throw new RuntimeException(sprintf('Invalid authorization %s hook in %s.', $kind, $source));
            }
            $hookOps = ['*'];
            if (isset($entry['operations'])) {
                $rawOps = is_array($entry['operations']) ? $entry['operations'] : [$entry['operations']];
                $hookOps = [];
                foreach ($rawOps as $op) {
                    if (!is_string($op) || trim($op) === '') {
                        throw new RuntimeException(sprintf('Invalid %s hook operation in %s.', $kind, $source));
                    }
                    $op = $this->normalizeName($op, 'operation', $source);
                    if ($op === '*') {
                        $hookOps = ['*'];
                        break;
                    }
                    if (!in_array($op, $operations, true)) {
                        throw new RuntimeException(sprintf('Unknown %s hook operation "%s" in %s.', $kind, $op, $source));
                    }
                    if (!in_array($op, $hookOps, true)) {
                        $hookOps[] = $op;
                    }
                }
                if ($hookOps === []) {
                    throw new RuntimeException(sprintf('%s hook operations cannot be empty in %s.', ucfirst($kind), $source));
                }
            }
            $callback = null;
            foreach ($callbackKeys as $key) {
                if (isset($entry[$key]) && is_callable($entry[$key])) {
                    $callback = $entry[$key];
                    break;
                }
            }
            if ($callback === null && $supportsOwnerFields) {
                $fields = $entry['fields'] ?? ($entry['field'] ?? []);
                $fields = is_array($fields) ? $fields : [$fields];
                $fields = array_values(array_filter(array_map(static fn ($v): string => is_string($v) ? trim($v) : '', $fields)));
                if ($fields !== []) {
                    $callback = static function ($ctx, $objectOrId, $operation = '', $context = []) use ($fields): bool {
                        $user = $ctx->user ?? null;
                        if ($user === null) {
                            return false;
                        }
                        $principals = array_values(array_filter([
                            (string) ($user->id ?? ''),
                            strtolower((string) ($user->email ?? '')),
                        ], static fn (string $v): bool => $v !== ''));
                        foreach ($fields as $field) {
                            $value = null;
                            if (is_array($objectOrId)) {
                                $value = $objectOrId[$field] ?? null;
                            } elseif (is_object($objectOrId)) {
                                if (isset($objectOrId->{$field})) {
                                    $value = $objectOrId->{$field};
                                } elseif (method_exists($objectOrId, 'get' . ucfirst($field))) {
                                    $value = $objectOrId->{'get' . ucfirst($field)}();
                                }
                            }
                            $values = is_array($value) ? $value : [$value];
                            foreach ($values as $candidate) {
                                if (is_string($candidate) || is_int($candidate)) {
                                    $candidate = (string) $candidate;
                                    if ($candidate !== '' && in_array(strtolower($candidate), $principals, true)) {
                                        return true;
                                    }
                                }
                            }
                        }
                        return false;
                    };
                }
            }
            if (!is_callable($callback)) {
                throw new RuntimeException(sprintf('Authorization %s hook in %s requires a callable.', $kind, $source));
            }
            $out[] = ['operations' => $hookOps, 'callback' => $callback];
        }
        return $out;
    }

    /** @return callable[] */
    private function normalizeVisibilityHooks(mixed $input, string $source, string $context): array
    {
        if ($input === null || $input === []) {
            return [];
        }
        $entries = is_callable($input) ? [$input] : $input;
        if (!is_array($entries)) {
            throw new RuntimeException(sprintf('Visibility hooks for "%s" must be callable in %s.', $context, $source));
        }
        $out = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['check']) && is_callable($entry['check'])) {
                $entry = $entry['check'];
            }
            if (!is_callable($entry)) {
                throw new RuntimeException(sprintf('Visibility hook for "%s" must be callable in %s.', $context, $source));
            }
            $out[] = $entry;
        }
        return $out;
    }

    public function hasObjectType(string $objectType): bool
    {
        return isset($this->objectTypes[strtolower(trim($objectType))]);
    }

    /** @return array<string, mixed>|null */
    public function objectType(string $objectType): ?array
    {
        return $this->objectTypes[strtolower(trim($objectType))] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function objectTypes(): array
    {
        return $this->objectTypes;
    }

    /** @return string[] */
    public function scopeTypes(): array
    {
        return RoleAssignmentDTO::SCOPE_TYPES;
    }

    /** @return string[] */
    public function permissions(): array
    {
        return array_keys($this->permissions);
    }

    /** @return string[] */
    public function permissionsForRole(string $roleId): array
    {
        return $this->roles[Roles::canonical($roleId)]['permissions'] ?? [];
    }

    /** @return array<string, array{permissions:string[]}> */
    public function roles(): array
    {
        return $this->roles;
    }

    /** @return array<string, mixed> */
    public function snapshotVersion(): string
    {
        if ($this->snapshotVersionCache !== null) {
            return $this->snapshotVersionCache;
        }
        return $this->snapshotVersionCache = hash('sha256', (string) json_encode($this->catalogMetadata(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function catalogMetadata(): array
    {
        $objectTypes = [];
        foreach ($this->objectTypes as $id => $policy) {
            $operations = [];
            $operationPolicies = [];
            foreach ($policy['operations'] as $name => $operation) {
                $operations[] = $name;
                $operationPolicies[$name] = [
                    'permissions' => $operation['permissions'],
                    'tenantPermissions' => $operation['tenantPermissions'],
                    'skipTokenCheck' => $operation['skipTokenCheck'],
                    'capabilityOnly' => $operation['capabilityOnly'],
                    'appScopes' => $operation['appScopes'],
                    'scopeTypes' => $operation['scopeTypes'],
                    'overrideRoles' => $operation['overrideRoles'],
                ];
            }
            $objectTypes[$id] = [
                'appId' => $policy['appId'],
                'label' => $policy['label'],
                'operations' => $operations,
                'operationPolicies' => $operationPolicies,
                'scopeTypes' => $policy['scopeTypes'],
                'roleGrants' => $policy['roleGrants'],
                'overrideRoles' => $policy['overrideRoles'],
                'hooks' => [
                    'ownership' => count($policy['ownershipHooks']) > 0,
                    'acl' => count($policy['aclHooks']) > 0,
                    'constraints' => count($policy['constraintHooks']) > 0,
                    'visibility' => count($policy['visibilityHooks']) > 0,
                ],
            ];
        }
        return [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'scopeTypes' => RoleAssignmentDTO::SCOPE_TYPES,
            'permissions' => array_keys($this->permissions),
            'roles' => $this->roles,
            'reasonCodes' => AuthorizationDecisionDTO::REASON_CODES,
            'objectTypes' => $objectTypes,
        ];
    }
}
