<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use InvalidArgumentException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Roles;

/**
 * Shared core catalogue of tenant data-administration resources and option
 * lists. Modules/apps contribute descriptors; this registry drives metadata,
 * generic option-list CRUD, maker-checker staging/audit routing and plugin
 * extensibility without hard-coding Tiny Tickets endpoints.
 */
final class DataAdminRegistry
{
    public const OPTION_LIST_ACTIONS = ['create', 'update', 'deactivate'];
    public const OPTION_LIST_FIELDS = ['label', 'description', 'icon', 'color', 'sortOrder', 'active'];

    /** @var array<string, array<string, mixed>> */
    private array $optionLists = [];
    /** @var array<string, array<string, mixed>> */
    private array $resources = [];

    public function __construct(
        private readonly WorkspacePluginService $plugins,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @param array<string, mixed> $resource @return array<string, mixed> */
    private function resourceObject(AuthContextDTO $ctx, array $resource): array
    {
        return CorePolicies::dataAdminResourceObject($ctx->tenant->id, $resource);
    }

    /** @param array<string, mixed> $definition @return array<string, mixed> */
    private function optionObject(AuthContextDTO $ctx, array $definition): array
    {
        return CorePolicies::dataAdminOptionListObject($ctx->tenant->id, $definition);
    }

    /** @param array<int, array<string, mixed>>|null $resources @param array<string, array<string, mixed>>|null $optionLists @return array<string, mixed> */
    private function catalogObject(AuthContextDTO $ctx, ?array $resources = null, ?array $optionLists = null): array
    {
        $tenantId = $ctx->tenant->id;
        return [
            'id' => 'catalog',
            'tenantId' => $tenantId,
            'resources' => array_values($resources ?? $this->resources($tenantId)),
            'optionLists' => array_values($optionLists ?? $this->optionListDefinitions($tenantId)),
        ];
    }

    private function matchesAppScope(array $entry, ?string $appId, bool $includeShared): bool
    {
        if ($appId === null || $appId === '') {
            return true;
        }
        $app = isset($entry['app']) && is_string($entry['app']) && $entry['app'] !== '' ? $entry['app'] : null;
        if ($app === 'core') {
            $app = null;
        }
        if ($app === $appId) {
            return true;
        }
        return $includeShared && $app === null;
    }

    /**
     * Register a module contribution. Duplicate ids/keys are rejected so two
     * built-ins/plugins cannot silently shadow each other's admin surface.
     *
     * @param array<string, mixed> $contribution
     */
    public function registerContribution(string $moduleId, ?string $appId, array $contribution): void
    {
        $moduleId = trim($moduleId);
        if ($moduleId === '') {
            throw new InvalidArgumentException('Data-admin contributor module id must not be empty.');
        }
        $rawLists = $contribution['optionLists'] ?? [];
        if (is_array($rawLists)) {
            foreach ($rawLists as $rawKey => $rawDefinition) {
                if (!is_array($rawDefinition)) {
                    continue;
                }
                $key = trim((string) ($rawDefinition['key'] ?? (is_string($rawKey) ? $rawKey : '')));
                if ($key === '') {
                    continue;
                }
                if (isset($this->optionLists[$key])) {
                    throw new InvalidArgumentException('Duplicate data-admin option list key: ' . $key);
                }
                $this->optionLists[$key] = $this->normalizeOptionList($key, $rawDefinition, $moduleId, $appId);
            }
        }
        $rawResources = $contribution['resources'] ?? [];
        if (is_array($rawResources)) {
            foreach ($rawResources as $rawKey => $rawDefinition) {
                if (!is_array($rawDefinition)) {
                    continue;
                }
                $id = trim((string) ($rawDefinition['id'] ?? (is_string($rawKey) ? $rawKey : '')));
                if ($id === '') {
                    continue;
                }
                if (isset($this->resources[$id])) {
                    throw new InvalidArgumentException('Duplicate data-admin resource id: ' . $id);
                }
                $this->resources[$id] = $this->normalizeResource($id, $rawDefinition, $moduleId, $appId);
            }
        }
    }

    /** @param array<string, mixed> $raw */
    private function normalizeOptionList(string $key, array $raw, string $moduleId, ?string $appId): array
    {
        $actions = self::OPTION_LIST_ACTIONS;
        if (array_key_exists('actions', $raw)) {
            $actions = [];
            foreach ((array) $raw['actions'] as $action) {
                $name = trim((string) $action);
                if ($name === '') {
                    continue;
                }
                if (!in_array($name, self::OPTION_LIST_ACTIONS, true)) {
                    throw new InvalidArgumentException('Unsupported option-list action ' . $name . ' on list ' . $key . '.');
                }
                if (!in_array($name, $actions, true)) {
                    $actions[] = $name;
                }
            }
        }
        $fields = self::OPTION_LIST_FIELDS;
        if (array_key_exists('fields', $raw)) {
            $fields = [];
            foreach ((array) $raw['fields'] as $field) {
                $name = trim((string) $field);
                if ($name !== '' && in_array($name, self::OPTION_LIST_FIELDS, true) && !in_array($name, $fields, true)) {
                    $fields[] = $name;
                }
            }
        }
        $base = [];
        foreach ((array) ($raw['base'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = trim((string) ($entry['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $base[] = [
                'id' => $id,
                'label' => (string) ($entry['label'] ?? $id),
                'description' => (string) ($entry['description'] ?? ''),
                'icon' => (string) ($entry['icon'] ?? ''),
                'color' => (string) ($entry['color'] ?? ''),
                'sortOrder' => max(0, (int) ($entry['sortOrder'] ?? 100)),
            ];
        }
        $manageDefaults = ['core:data.manage', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'];
        return [
            'key' => $key,
            'id' => $key,
            'kind' => 'option_list',
            'label' => (string) ($raw['label'] ?? $key),
            'description' => (string) ($raw['description'] ?? ''),
            'group' => trim((string) ($raw['group'] ?? '')) ?: ($this->appGroup($appId)),
            'app' => $appId,
            'module' => $moduleId,
            'actions' => array_values($actions),
            'fields' => array_values($fields),
            'base' => $base,
            'managePermissions' => $this->permissionList($raw['managePermissions'] ?? null, $manageDefaults),
            'viewPermissions' => $this->permissionList($raw['viewPermissions'] ?? null, array_values(array_unique(array_merge($manageDefaults, ['core:data.approve'])))),
            'approvePermissions' => $this->permissionList($raw['approvePermissions'] ?? null, ['core:data.approve', 'app:tiny_tickets:data.approve']),
        ];
    }

    /** @param array<string, mixed> $raw */
    private function normalizeResource(string $id, array $raw, string $moduleId, ?string $appId): array
    {
        $actions = [];
        foreach ((array) ($raw['actions'] ?? []) as $actionKey => $spec) {
            if (is_int($actionKey) && is_string($spec)) {
                $name = trim($spec);
                $spec = [];
            } else {
                $name = trim((string) $actionKey);
            }
            if ($name === '') {
                continue;
            }
            $spec = is_array($spec) ? $spec : [];
            $method = strtoupper(trim((string) ($spec['method'] ?? '')));
            $path = trim((string) ($spec['path'] ?? ''));
            $actions[$name] = ['method' => $method, 'path' => $path];
        }
        $pathPrefixes = [];
        foreach ((array) ($raw['pathPrefixes'] ?? []) as $prefix) {
            $prefix = rtrim(trim((string) $prefix), '/');
            if ($prefix !== '') {
                $pathPrefixes[] = $prefix;
            }
        }
        if ($pathPrefixes === []) {
            foreach ($actions as $spec) {
                $path = (string) ($spec['path'] ?? '');
                if ($path === '') {
                    continue;
                }
                $prefix = rtrim((string) preg_replace('#(?:/\{[^/}]+\})+$#', '', $path), '/');
                if ($prefix !== '' && !in_array($prefix, $pathPrefixes, true)) {
                    $pathPrefixes[] = $prefix;
                }
            }
        }
        usort($pathPrefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $excludePaths = [];
        foreach ((array) ($raw['excludePaths'] ?? []) as $path) {
            $path = trim((string) $path);
            if ($path !== '') {
                $excludePaths[] = $path;
            }
        }
        $areaPrefixes = [];
        foreach ((array) ($raw['areaPrefixes'] ?? []) as $prefix => $area) {
            $prefix = trim((string) $prefix);
            $area = trim((string) $area);
            if ($prefix !== '' && $area !== '') {
                $areaPrefixes[$prefix] = $area;
            }
        }
        uksort($areaPrefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $manageDefaults = ['core:data.manage', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'];
        $submitDefault = ['core:data.manage', 'app:tiny_tickets:data.manage'];
        return [
            'id' => $id,
            'label' => (string) ($raw['label'] ?? $id),
            'description' => (string) ($raw['description'] ?? ''),
            'kind' => (string) ($raw['kind'] ?? 'resource'),
            'group' => trim((string) ($raw['group'] ?? '')) ?: $this->appGroup($appId),
            'app' => $appId,
            'module' => $moduleId,
            'actions' => $actions,
            'pathPrefixes' => $pathPrefixes,
            'excludePaths' => $excludePaths,
            'area' => (string) ($raw['area'] ?? $id),
            'areaPrefixes' => $areaPrefixes,
            'approval' => (bool) ($raw['approval'] ?? true),
            'auditOnly' => (bool) ($raw['auditOnly'] ?? false),
            'route' => trim((string) ($raw['route'] ?? '')),
            'managePermissions' => $this->permissionList($raw['managePermissions'] ?? null, $manageDefaults),
            'submitPermissions' => $this->permissionList($raw['submitPermissions'] ?? null, $submitDefault),
            'viewPermissions' => $this->permissionList($raw['viewPermissions'] ?? null, array_values(array_unique(array_merge($manageDefaults, ['core:data.approve'])))),
            'approvePermissions' => $this->permissionList($raw['approvePermissions'] ?? null, ['core:data.approve', 'app:tiny_tickets:data.approve']),
        ];
    }

    private function appGroup(?string $appId): string
    {
        return match ($appId) {
            null, '' => 'Core',
            'tiny_tickets' => 'Tiny Tickets',
            'governance' => 'Governance',
            'scope_crepe' => 'Scope Crepe',
            'doc_drawer' => 'Doc Drawer',
            'sale_sail' => 'Sale Sail',
            'work_plaza' => 'Work Plaza',
            default => ucfirst(str_replace('_', ' ', $appId)),
        };
    }

    /** @return string[] */
    private function permissionList(mixed $value, array $default): array
    {
        if (!is_array($value)) {
            return array_values(array_unique($default));
        }
        $out = [];
        foreach ($value as $permission) {
            $permission = trim((string) $permission);
            if ($permission !== '' && !in_array($permission, $out, true)) {
                $out[] = $permission;
            }
        }
        return $out;
    }

    private function appEnabled(?string $tenantId, ?string $appId): bool
    {
        if ($appId === null || $appId === '' || $appId === 'core' || $tenantId === null) {
            return true;
        }
        return $this->plugins->isEnabled($tenantId, $appId);
    }

    /** @return array<string, array<string, mixed>> */
    public function optionListDefinitions(?string $tenantId = null, ?string $appId = null, bool $includeShared = false): array
    {
        $out = [];
        foreach ($this->optionLists as $key => $definition) {
            if ($this->appEnabled($tenantId, $definition['app'] ?? null) && $this->matchesAppScope($definition, $appId, $includeShared)) {
                $out[$key] = $definition;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function optionListDefinition(?string $tenantId, string $key): ?array
    {
        $definition = $this->optionLists[$key] ?? null;
        if ($definition === null || !$this->appEnabled($tenantId, $definition['app'] ?? null)) {
            return null;
        }
        return $definition;
    }

    /**
     * Public option-list descriptors for metadata/API consumers. With a context,
     * app-disabled lists are omitted and per-list allowed actions are evaluated.
     *
     * @return array<string, array<string, mixed>>
     */
    public function publicOptionLists(?AuthContextDTO $ctx = null, ?string $appId = null, bool $includeShared = false): array
    {
        $tenantId = $ctx?->tenant->id;
        $out = [];
        foreach ($this->optionListDefinitions($tenantId, $appId, $includeShared) as $key => $definition) {
            if ($ctx !== null && !$this->canViewOptionList($ctx, $definition)) {
                continue;
            }
            $row = [
                'id' => $key,
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'group' => $definition['group'],
                'app' => $definition['app'],
                'module' => $definition['module'],
                'actions' => $definition['actions'],
                'fields' => $definition['fields'],
                'baseCount' => count($definition['base']),
            ];
            if ($ctx !== null) {
                $row['allowedActions'] = $this->allowedOptionListActions($ctx, $definition);
                $row['access'] = $this->authorization !== null
                    ? $this->authorization->accessMap($ctx, 'data_admin_option_list', $this->optionObject($ctx, $definition))
                    : ['read' => true, 'manage' => $row['allowedActions'] !== []];
            }
            $out[$key] = $row;
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function resources(?string $tenantId = null, ?string $appId = null, bool $includeShared = false): array
    {
        $out = [];
        foreach ($this->resources as $resource) {
            if ($this->appEnabled($tenantId, $resource['app'] ?? null) && $this->matchesAppScope($resource, $appId, $includeShared)) {
                $out[] = $resource;
            }
        }
        return $out;
    }

    /** @return string[] enabled app ids that currently contribute at least one option list or resource */
    public function appIdsWithContributions(?string $tenantId = null): array
    {
        $ids = [];
        foreach ($this->optionListDefinitions($tenantId) as $definition) {
            $app = $definition['app'] ?? null;
            if (is_string($app) && $app !== '') {
                $ids[$app] = true;
            }
        }
        foreach ($this->resources($tenantId) as $resource) {
            $app = $resource['app'] ?? null;
            if (is_string($app) && $app !== '') {
                $ids[$app] = true;
            }
        }
        $out = array_keys($ids);
        sort($out, SORT_STRING);
        return $out;
    }

    /** True when any registered contribution (even disabled) belongs to this app id. */
    public function hasAppContributions(string $appId): bool
    {
        foreach ($this->resources as $resource) {
            if (($resource['app'] ?? null) === $appId) {
                return true;
            }
        }
        foreach ($this->optionLists as $definition) {
            if (($definition['app'] ?? null) === $appId) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    public function resource(string $id): ?array
    {
        return $this->resources[$id] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function resourceForPath(?string $tenantId, string $path): ?array
    {
        $best = null;
        $bestLength = -1;
        foreach ($this->resources($tenantId) as $resource) {
            if ($this->isExcludedPath($resource, $path)) {
                continue;
            }
            foreach ($resource['pathPrefixes'] as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    $length = strlen($prefix);
                    if ($length > $bestLength) {
                        $best = $resource;
                        $bestLength = $length;
                    }
                }
            }
        }
        return $best;
    }

    /**
     * Match a concrete API request against contributed resource actions.
     *
     * @return array{resource: array<string, mixed>, action: string, params: array<string, string>, pathPrefix: string}|null
     */
    public function matchAction(?string $tenantId, string $path, string $method): ?array
    {
        $method = strtoupper($method);
        $best = null;
        $bestScore = -1;
        foreach ($this->resources($tenantId) as $resource) {
            if ($this->isExcludedPath($resource, $path)) {
                continue;
            }
            foreach ($resource['actions'] as $action => $spec) {
                $actionMethod = (string) ($spec['method'] ?? '');
                if ($actionMethod !== '' && $actionMethod !== $method) {
                    continue;
                }
                $pattern = (string) ($spec['path'] ?? '');
                if ($pattern === '') {
                    continue;
                }
                $regex = $this->pathPatternRegex($pattern);
                if (preg_match($regex, $path, $matches) !== 1) {
                    continue;
                }
                $params = [];
                foreach ($matches as $name => $value) {
                    if (is_string($name)) {
                        $params[$name] = rawurldecode((string) $value);
                    }
                }
                $score = strlen($pattern);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = [
                        'resource' => $resource,
                        'action' => (string) $action,
                        'params' => $params,
                        'pathPrefix' => (string) preg_replace('#(?:/\{[^/}]+\})+$#', '', $pattern),
                    ];
                }
            }
        }
        return $best;
    }

    private function pathPatternRegex(string $pattern): string
    {
        $parts = preg_split('/(\{[A-Za-z0-9_]+\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '#^';
        foreach (is_array($parts) ? $parts : [$pattern] as $part) {
            if (preg_match('/^\{([A-Za-z0-9_]+)\}$/', $part, $match) === 1) {
                $regex .= '(?P<' . $match[1] . '>[^/]+)';
            } else {
                $regex .= preg_quote($part, '#');
            }
        }
        return $regex . '$#';
    }

    /** @param array<string, mixed> $resource */
    private function isExcludedPath(array $resource, string $path): bool
    {
        foreach ((array) ($resource['excludePaths'] ?? []) as $excluded) {
            $excluded = (string) $excluded;
            if ($path === $excluded || str_starts_with($path, $excluded . '/')) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $resource */
    public function areaFor(array $resource, string $path): string
    {
        foreach ((array) ($resource['areaPrefixes'] ?? []) as $prefix => $area) {
            $prefix = (string) $prefix;
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return (string) $area;
            }
        }
        return (string) ($resource['area'] ?? $resource['id'] ?? 'other');
    }

    /** @param array<string, mixed> $resource */
    public function publicResource(array $resource, AuthContextDTO $ctx): array
    {
        $actionNames = array_keys((array) $resource['actions']);
        return [
            'id' => (string) $resource['id'],
            'label' => (string) $resource['label'],
            'description' => (string) $resource['description'],
            'kind' => (string) $resource['kind'],
            'group' => (string) $resource['group'],
            'app' => $resource['app'],
            'module' => (string) $resource['module'],
            'actions' => $resource['actions'],
            'actionNames' => $actionNames,
            'approval' => (bool) $resource['approval'],
            'auditOnly' => (bool) $resource['auditOnly'],
            'route' => (string) ($resource['route'] ?? ''),
            'permissions' => [
                'canManage' => $this->canManageResource($ctx, $resource),
                'canSubmit' => $this->canSubmitResource($ctx, $resource),
                'canApprove' => $this->canApproveResource($ctx, $resource),
            ],
            'access' => $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'data_admin_resource', $this->resourceObject($ctx, $resource), ['read', 'manage', 'submit', 'approve'])
                : [
                    'read' => $this->canViewResource($ctx, $resource),
                    'manage' => $this->canManageResource($ctx, $resource),
                    'submit' => $this->canSubmitResource($ctx, $resource),
                    'approve' => $this->canApproveResource($ctx, $resource),
                ],
        ];
    }

    public function catalogForContext(AuthContextDTO $ctx, ?string $appId = null, bool $includeShared = false): array
    {
        $tenantId = $ctx->tenant->id;
        $appId = $appId !== null && trim($appId) !== '' ? trim($appId) : null;
        $rawResources = $this->resources($tenantId, $appId, $includeShared);
        $rawOptionLists = $this->optionListDefinitions($tenantId, $appId, $includeShared);
        $resources = [];
        foreach ($rawResources as $resource) {
            if ($this->canViewResource($ctx, $resource)) {
                $resources[] = $this->publicResource($resource, $ctx);
            }
        }
        $optionLists = [];
        foreach ($this->publicOptionLists($ctx, $appId, $includeShared) as $key => $row) {
            $optionLists[] = $row;
        }
        $catalogObject = $this->catalogObject($ctx, $rawResources, $rawOptionLists);
        $access = $this->authorization !== null
            ? $this->authorization->accessMap($ctx, 'data_admin_catalog', $catalogObject)
            : [
                'read' => $resources !== [] || $optionLists !== [],
                'manage' => $this->subsetCanSubmit($ctx, $rawResources, $rawOptionLists),
                'approve' => $this->subsetCanApprove($ctx, $rawResources),
            ];
        return [
            'app' => $appId,
            'includeShared' => $appId !== null ? $includeShared : false,
            'resources' => $resources,
            'optionLists' => $optionLists,
            'permissions' => [
                'canView' => (bool) ($access['read'] ?? false),
                'canManage' => (bool) ($access['manage'] ?? false),
                'canApprove' => (bool) ($access['approve'] ?? false),
            ],
            'access' => $access,
        ];
    }

    /** @param array<int, array<string, mixed>> $resources @param array<string, array<string, mixed>> $optionLists */
    private function subsetCanSubmit(AuthContextDTO $ctx, array $resources, array $optionLists): bool
    {
        foreach ($resources as $resource) {
            if ($this->canSubmitResource($ctx, $resource)) {
                return true;
            }
        }
        foreach ($optionLists as $definition) {
            if ($this->canManageOptionList($ctx, $definition)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, array<string, mixed>> $resources */
    private function subsetCanApprove(AuthContextDTO $ctx, array $resources): bool
    {
        foreach ($resources as $resource) {
            if ($this->canApproveResource($ctx, $resource)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $definition */
    public function canManageOptionList(AuthContextDTO $ctx, array $definition): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_option_list', 'manage', $this->optionObject($ctx, $definition));
        }
        return $ctx->isMasterAdmin() || $ctx->canAny((array) ($definition['managePermissions'] ?? []));
    }

    /** @param array<string, mixed> $definition */
    public function canViewOptionList(AuthContextDTO $ctx, array $definition): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_option_list', 'read', $this->optionObject($ctx, $definition));
        }
        return $ctx->isMasterAdmin()
            || $ctx->canAny((array) ($definition['viewPermissions'] ?? []))
            || $ctx->canAny((array) ($definition['managePermissions'] ?? []));
    }

    /** @param array<string, mixed> $definition */
    public function canOptionListAction(AuthContextDTO $ctx, array $definition, string $action): bool
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['create', 'update', 'deactivate'], true) || !in_array($action, (array) ($definition['actions'] ?? []), true)) {
            return false;
        }
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_option_list', $action, $this->optionObject($ctx, $definition));
        }
        return $this->canManageOptionList($ctx, $definition);
    }

    /** @param array<string, mixed> $definition @return string[] */
    public function allowedOptionListActions(AuthContextDTO $ctx, array $definition): array
    {
        $out = [];
        foreach ((array) ($definition['actions'] ?? []) as $action) {
            if (is_string($action) && $this->canOptionListAction($ctx, $definition, $action)) {
                $out[] = $action;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $resource */
    public function canManageResource(AuthContextDTO $ctx, array $resource): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_resource', 'manage', $this->resourceObject($ctx, $resource));
        }
        return $ctx->isMasterAdmin() || $ctx->canAny((array) ($resource['managePermissions'] ?? []));
    }

    /** @param array<string, mixed> $resource */
    public function canSubmitResource(AuthContextDTO $ctx, array $resource): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_resource', 'submit', $this->resourceObject($ctx, $resource));
        }
        return $this->canApproveResource($ctx, $resource)
            || $ctx->isMasterAdmin()
            || $ctx->canAny((array) ($resource['submitPermissions'] ?? $resource['managePermissions'] ?? []));
    }

    /** @param array<string, mixed> $resource */
    public function canApproveResource(AuthContextDTO $ctx, array $resource): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_resource', 'approve', $this->resourceObject($ctx, $resource));
        }
        return $ctx->isMasterAdmin()
            || $ctx->hasRole(Roles::DATA_MANAGER)
            || $ctx->canAny((array) ($resource['approvePermissions'] ?? ['core:data.approve', 'app:tiny_tickets:data.approve']));
    }

    /** @param array<string, mixed> $resource */
    public function canViewResource(AuthContextDTO $ctx, array $resource): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_resource', 'read', $this->resourceObject($ctx, $resource));
        }
        return $ctx->isMasterAdmin()
            || $ctx->canAny((array) ($resource['viewPermissions'] ?? []))
            || $ctx->canAny((array) ($resource['managePermissions'] ?? []));
    }

    public function canViewCatalog(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_catalog', 'read', $this->catalogObject($ctx));
        }
        if ($ctx->isMasterAdmin()) {
            return true;
        }
        $tenantId = $ctx->tenant->id;
        foreach ($this->optionListDefinitions($tenantId) as $definition) {
            if ($this->canViewOptionList($ctx, $definition)) {
                return true;
            }
        }
        foreach ($this->resources($tenantId) as $resource) {
            if ($this->canViewResource($ctx, $resource)) {
                return true;
            }
        }
        return false;
    }

    public function canManageCatalog(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_catalog', 'manage', $this->catalogObject($ctx));
        }
        if ($ctx->isMasterAdmin()) {
            return true;
        }
        $tenantId = $ctx->tenant->id;
        foreach ($this->resources($tenantId) as $resource) {
            if ($this->canSubmitResource($ctx, $resource)) {
                return true;
            }
        }
        foreach ($this->optionListDefinitions($tenantId) as $definition) {
            if ($this->canManageOptionList($ctx, $definition)) {
                return true;
            }
        }
        return false;
    }

    public function canApproveCatalog(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_catalog', 'approve', $this->catalogObject($ctx));
        }
        return $ctx->isMasterAdmin()
            || $ctx->hasRole(Roles::DATA_MANAGER)
            || $ctx->canAny(['core:data.approve', 'app:tiny_tickets:data.approve']);
    }

}
