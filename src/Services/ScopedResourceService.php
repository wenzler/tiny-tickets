<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TeamContextDTO;
use TinyTickets\Resources\ScopedResourceDefinition;
use TinyTickets\Resources\ScopedResourceRegistry;

/**
 * Reusable scoped resource query/policy helpers. AuthorizationService remains
 * the decision engine; this service adds declarative list filtering, sorting,
 * pagination, scope enforcement, access maps and optimistic version checks.
 */
final class ScopedResourceService
{
    private ?TeamHierarchyService $teamHierarchy = null;
    private ?OwnershipService $ownership = null;
    private ?RelationResolverService $relations = null;

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly ScopedResourceRegistry $registry,
    ) {
    }

    public function setTeamHierarchy(TeamHierarchyService $teamHierarchy): void
    {
        $this->teamHierarchy = $teamHierarchy;
    }

    public function setOwnership(OwnershipService $ownership): void
    {
        $this->ownership = $ownership;
        $this->teamHierarchy ??= $ownership->teams();
    }

    public function setRelations(RelationResolverService $relations): void
    {
        $this->relations = $relations;
    }

    public function authorization(): AuthorizationService
    {
        return $this->authorization;
    }

    /** @return array<string, bool> */
    public function accessMap(ScopedResourceDefinition $definition, AuthContextDTO $ctx, array $object, ?array $operations = null): array
    {
        $out = [];
        foreach ($operations ?? $definition->operations as $operation) {
            $out[(string) $operation] = $this->can($definition, $ctx, (string) $operation, $object);
        }
        return $out;
    }

    /** @return array<string, bool> */
    public function capabilityMap(ScopedResourceDefinition $definition, AuthContextDTO $ctx, ?array $operations = null): array
    {
        $out = [];
        foreach ($operations ?? $definition->operations as $operation) {
            $allowed = false;
            $permissions = $definition->permissionsFor((string) $operation);
            if ($permissions !== []) {
                foreach ($permissions as $permission) {
                    if ($ctx->can($permission)) {
                        $allowed = true;
                        break;
                    }
                }
            } elseif ($definition->policyType !== null && $this->authorization->hasObjectType($definition->policyType)) {
                $allowed = $this->authorization->can($ctx, $definition->policyType, (string) $operation, ['id' => '*', $definition->tenantField => $ctx->tenant->id]);
            }
            $out[(string) $operation] = $allowed;
        }
        return $out;
    }

    /** @param array<string,mixed> $object */
    public function can(ScopedResourceDefinition $definition, AuthContextDTO $ctx, string $operation, array $object = []): bool
    {
        $operation = strtolower(trim($operation));
        if (!in_array($operation, $definition->operations, true)) {
            return false;
        }
        $tenantId = (string) ($object[$definition->tenantField] ?? $ctx->tenant->id);
        if ($tenantId !== '' && $tenantId !== $ctx->tenant->id) {
            return false;
        }
        $policyAllowed = null;
        if ($definition->policyType !== null && $this->authorization->hasObjectType($definition->policyType)) {
            $policyAllowed = $this->authorization->can($ctx, $definition->policyType, $operation, $definition->objectFor($object));
            if (!$policyAllowed) {
                return false;
            }
        }
        $permissions = $definition->permissionsFor($operation);
        if ($permissions !== []) {
            $allowedPermission = false;
            foreach ($permissions as $permission) {
                if ($ctx->can($permission)) {
                    $allowedPermission = true;
                    break;
                }
            }
            if (!$allowedPermission) {
                return false;
            }
            $policyAllowed = true;
        }
        if ($policyAllowed === null) {
            return false;
        }
        return $this->scopeAllows($definition, $ctx, $operation, $object, $permissions);
    }

    /** @param array<string,mixed> $object */
    public function guard(ScopedResourceDefinition $definition, AuthContextDTO $ctx, string $operation, array $object = []): void
    {
        if ($this->can($definition, $ctx, $operation, $object)) {
            return;
        }
        $tenantId = (string) ($object[$definition->tenantField] ?? $ctx->tenant->id);
        if ($tenantId !== '' && $tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('Resource not found.', 'scoped_resource_not_found');
        }
        throw HttpException::forbidden('You do not have permission to ' . $operation . ' this ' . $definition->entityType . '.');
    }

    /**
     * @param array<string,mixed> $params
     * @param array<int,array<string,mixed>>|null $rows optional preloaded rows
     * @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int,sort:string,order:string,access:array<string,bool>}
     */
    public function list(ScopedResourceDefinition $definition, AuthContextDTO $ctx, array $params = [], ?array $rows = null): array
    {
        if (!$this->canList($definition, $ctx)) {
            throw HttpException::forbidden('You do not have permission to view ' . $definition->entityType . ' records.');
        }
        $query = $this->validateQuery($definition, $params);
        if ($rows === null) {
            $rows = $definition->loader !== null ? ($definition->loader)($ctx, $params) : [];
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tenantId = (string) ($row[$definition->tenantField] ?? $ctx->tenant->id);
            if ($tenantId !== '' && $tenantId !== $ctx->tenant->id) {
                continue;
            }
            $object = $definition->objectFor($row);
            if (!$this->can($definition, $ctx, 'read', $row)) {
                continue;
            }
            if (!$this->matchesFilters($definition, $row, $query['filters'], $ctx)) {
                continue;
            }
            $items[] = ['row' => $row, 'object' => $object];
        }
        $sort = $query['sort'];
        $descending = $query['order'] === 'desc';
        $sorter = $definition->sorts[$sort] ?? $sort;
        usort($items, static function (array $a, array $b) use ($sorter, $descending, $definition): int {
            $left = $sorter instanceof \Closure ? $sorter($a['row']) : self::path($a['row'], (string) $sorter);
            $right = $sorter instanceof \Closure ? $sorter($b['row']) : self::path($b['row'], (string) $sorter);
            if ($left === null && $right === null) {
                $cmp = 0;
            } elseif ($left === null) {
                $cmp = -1;
            } elseif ($right === null) {
                $cmp = 1;
            } elseif (is_numeric($left) && is_numeric($right)) {
                $cmp = $left <=> $right;
            } else {
                $cmp = strnatcasecmp((string) $left, (string) $right);
            }
            if ($cmp === 0) {
                $cmp = strcmp((string) ($a['row'][$definition->idField] ?? ''), (string) ($b['row'][$definition->idField] ?? ''));
            }
            return $descending ? -$cmp : $cmp;
        });
        $total = count($items);
        $slice = array_slice($items, $query['offset'], $query['limit']);
        $out = array_values(array_map(static fn (array $entry): array => $entry['row'], $slice));
        return [
            'items' => $out,
            'total' => $total,
            'limit' => $query['limit'],
            'offset' => $query['offset'],
            'sort' => $sort,
            'order' => $query['order'],
            'access' => $this->capabilityMap($definition, $ctx, $definition->operations),
        ];
    }

    /** @param array<int,array<string,mixed>> $rows */
    public function find(ScopedResourceDefinition $definition, AuthContextDTO $ctx, array $rows, string $id): array
    {
        foreach ($rows as $row) {
            if (!is_array($row) || (string) ($row[$definition->idField] ?? '') !== $id) {
                continue;
            }
            if ((string) ($row[$definition->tenantField] ?? $ctx->tenant->id) !== $ctx->tenant->id) {
                throw HttpException::notFound('Resource not found.', 'scoped_resource_not_found');
            }
            $this->guard($definition, $ctx, 'read', $row);
            return $row;
        }
        throw HttpException::notFound('Resource not found.', 'scoped_resource_not_found');
    }

    /** @param array<string,mixed> $object */
    public function checkVersion(ScopedResourceDefinition $definition, array $object, mixed $expectedVersion): void
    {
        if ($expectedVersion === null || $expectedVersion === '') {
            return;
        }
        $actual = $object[$definition->versionField] ?? null;
        if ($actual === null) {
            return;
        }
        if (is_numeric($expectedVersion) && (int) $expectedVersion !== (int) $actual) {
            throw new HttpException(409, 'version_conflict', 'This record was changed by someone else. Reload it and try again.', [
                'currentVersion' => (int) $actual,
            ]);
        }
    }

    /**
     * Validate an optimistic-locked update and whitelist mutable fields.
     *
     * @param array<string,mixed> $object
     * @param array<string,mixed> $input
     * @param string[] $fields
     * @return array<string,mixed>
     */
    public function prepareUpdate(ScopedResourceDefinition $definition, AuthContextDTO $ctx, array $object, array $input, array $fields): array
    {
        $this->guard($definition, $ctx, 'update', $object);
        if (array_key_exists('version', $input)) {
            $this->checkVersion($definition, $object, $input['version']);
        }
        $clean = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $input)) {
                $clean[$field] = $input[$field];
            }
        }
        return $clean;
    }

    public function definition(string $id): ScopedResourceDefinition
    {
        return $this->registry->require($id);
    }

    public function registry(): ScopedResourceRegistry
    {
        return $this->registry;
    }

    private function canList(ScopedResourceDefinition $definition, AuthContextDTO $ctx): bool
    {
        $permissions = $definition->permissionsFor('read');
        if ($permissions !== []) {
            foreach ($permissions as $permission) {
                if ($ctx->can($permission)) {
                    return true;
                }
            }
            return false;
        }
        if ($definition->policyType !== null && $this->authorization->hasObjectType($definition->policyType)) {
            return $this->authorization->can($ctx, $definition->policyType, 'read', ['id' => 'list', $definition->tenantField => $ctx->tenant->id]);
        }
        return false;
    }

    /** @param array<string,mixed> $params @return array{filters:array<string,mixed>,limit:int,offset:int,sort:string,order:string} */
    private function validateQuery(ScopedResourceDefinition $definition, array $params): array
    {
        $errors = [];
        $limit = $definition->defaultLimit;
        if (array_key_exists('limit', $params) && $params['limit'] !== '' && $params['limit'] !== null) {
            $raw = filter_var($params['limit'], FILTER_VALIDATE_INT);
            if ($raw === false || (int) $raw < 1 || (int) $raw > $definition->maxLimit) {
                $errors['limit'] = 'Limit must be a whole number between 1 and ' . $definition->maxLimit . '.';
            } else {
                $limit = (int) $raw;
            }
        }
        $offset = 0;
        if (array_key_exists('offset', $params) && $params['offset'] !== '' && $params['offset'] !== null) {
            $raw = filter_var($params['offset'], FILTER_VALIDATE_INT);
            if ($raw === false || (int) $raw < 0) {
                $errors['offset'] = 'Offset must be zero or a positive whole number.';
            } else {
                $offset = (int) $raw;
            }
        }
        $allowedSorts = $definition->sorts !== [] ? array_keys($definition->sorts) : ['updatedAt', 'createdAt', $definition->idField];
        if (!in_array($definition->defaultSort, $allowedSorts, true)) {
            $allowedSorts[] = $definition->defaultSort;
        }
        $sort = $definition->defaultSort;
        if (array_key_exists('sort', $params) && $params['sort'] !== '' && $params['sort'] !== null) {
            $candidate = trim((string) $params['sort']);
            if (!in_array($candidate, $allowedSorts, true)) {
                $errors['sort'] = 'Sort must be one of: ' . implode(', ', $allowedSorts) . '.';
            } else {
                $sort = $candidate;
            }
        }
        $order = $definition->defaultOrder;
        if (array_key_exists('order', $params) && $params['order'] !== '' && $params['order'] !== null) {
            $candidate = strtolower(trim((string) $params['order']));
            if (!in_array($candidate, ['asc', 'desc'], true)) {
                $errors['order'] = 'Order must be asc or desc.';
            } else {
                $order = $candidate;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $filters = [];
        foreach ($definition->allowedFilters() as $name => $rule) {
            if (array_key_exists($name, $params) && $params[$name] !== '' && $params[$name] !== null) {
                $filters[$name] = $params[$name];
            }
        }
        return ['filters' => $filters, 'limit' => $limit, 'offset' => $offset, 'sort' => $sort, 'order' => $order];
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $filters */
    private function matchesFilters(ScopedResourceDefinition $definition, array $row, array $filters, AuthContextDTO $ctx): bool
    {
        foreach ($filters as $name => $value) {
            $rule = $definition->allowedFilters()[$name] ?? null;
            if ($name === 'search') {
                if (is_array($value)) {
                    continue;
                }
                $needle = mb_strtolower(trim((string) $value));
                if ($needle === '') {
                    continue;
                }
                $found = false;
                foreach ($definition->searchFields as $field) {
                    $candidate = self::path($row, $field);
                    if (is_scalar($candidate) && str_contains(mb_strtolower((string) $candidate), $needle)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    return false;
                }
                continue;
            }
            if (is_callable($rule)) {
                if (!$rule($row, $value, $ctx)) {
                    return false;
                }
                continue;
            }
            $actual = self::path($row, is_string($rule) ? $rule : $name);
            if (is_array($actual)) {
                if (!in_array((string) $value, array_map('strval', $actual), true)) {
                    return false;
                }
            } elseif (is_bool($actual)) {
                if ((bool) $value !== $actual) {
                    return false;
                }
            } elseif (is_scalar($actual)) {
                if (strcasecmp((string) $actual, trim((string) $value)) !== 0) {
                    return false;
                }
            } else {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $row */
    private static function path(array $row, string $path): mixed
    {
        if ($path === '') {
            return null;
        }
        $current = $row;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return $current;
    }

    /** @param array<string,mixed> $object @param string[] $permissions */
    private function scopeAllows(ScopedResourceDefinition $definition, AuthContextDTO $ctx, string $operation, array $object, array $permissions): bool
    {
        $tenantId = (string) ($object[$definition->tenantField] ?? $ctx->tenant->id);
        if ($tenantId !== '' && $tenantId !== $ctx->tenant->id) {
            return false;
        }
        if ($definition->scopeKinds === ['tenant']) {
            return true;
        }
        if ($permissions !== []) {
            foreach ($permissions as $permission) {
                if ($ctx->tenantCan($permission)) {
                    return true;
                }
            }
        }
        $userId = (string) ($ctx->user?->id ?? '');
        $tc = $this->teamHierarchy?->contextFor($ctx);
        $consumeOperation = $this->ownership !== null
            ? $this->ownership->isConsumeOperation($operation)
            : in_array(strtolower(trim($operation)), OwnershipService::CONSUME_OPERATIONS, true);
        $capability = $permissions[0] ?? $operation;

        foreach ($definition->scopeKinds as $kind) {
            if ($kind === 'tenant') {
                continue;
            }
            if ($kind === 'platform') {
                if ($ctx->isPlatformAdmin()) {
                    return true;
                }
                continue;
            }
            if ($kind === 'owner') {
                if ($this->ownership !== null && $tc !== null) {
                    $allowed = $consumeOperation
                        ? $this->ownership->canConsume($ctx, $object, $capability, $tc)
                        : $this->ownership->canManage($ctx, $object, $tc, in_array('team_subtree', $definition->scopeKinds, true));
                    if ($allowed) {
                        return true;
                    }
                }
                foreach ($definition->fieldsForScope('owner') as $field) {
                    $value = $object[$field] ?? null;
                    $values = is_array($value) ? array_map('strval', $value) : [$value];
                    if ($userId !== '' && in_array($userId, array_map('strval', $values), true)) {
                        return true;
                    }
                }
                continue;
            }
            if ($kind === 'team' || $kind === 'team_subtree') {
                $objectIds = $this->scopeIds($object, $definition->fieldsForScope($kind));
                if ($objectIds !== [] && $tc !== null) {
                    if ($kind === 'team') {
                        $allowed = $consumeOperation
                            ? array_intersect($objectIds, $tc->teamIds) !== []
                            : array_intersect($objectIds, $tc->managedTeamIds) !== [];
                    } else {
                        $allowed = $consumeOperation
                            ? array_intersect($objectIds, $tc->teamSubtreeIds) !== []
                            : array_intersect($objectIds, $tc->managedSubtreeIds) !== [];
                    }
                    if ($allowed) {
                        return true;
                    }
                }
                if ($kind === 'team_subtree') {
                    continue;
                }
                $scopeType = $this->legacyScopeType($kind);
                if ($scopeType !== null && $objectIds !== [] && $this->legacyAssignmentAllows($ctx, $permissions, $scopeType, $objectIds)) {
                    return true;
                }
                continue;
            }
            if ($kind === 'consuming_team') {
                if ($consumeOperation && $this->ownership !== null && $tc !== null) {
                    if ($this->ownership->canConsume($ctx, $object, $capability, $tc)) {
                        return true;
                    }
                }
                continue;
            }
            $relation = $definition->relationForScope($kind);
            if ($relation !== null && $this->relations !== null) {
                $resolved = $this->relations->resolve($ctx->tenant->id, $relation, $object);
                if ($resolved !== []) {
                    $actorTargets = [$userId];
                    if ($tc !== null) {
                        $actorTargets = array_merge($actorTargets, $tc->teamIds, $tc->teamSubtreeIds, $tc->managedSubtreeIds);
                    }
                    $actorTargets = array_values(array_unique(array_filter(array_map('strval', $actorTargets), static fn (string $v): bool => $v !== '')));
                    if (array_intersect($resolved, $actorTargets) !== []) {
                        return true;
                    }
                    $scopeType = $this->legacyScopeType($kind);
                    if ($scopeType !== null && $this->legacyAssignmentAllows($ctx, $permissions, $scopeType, $resolved)) {
                        return true;
                    }
                }
                continue;
            }
            $scopeType = $this->legacyScopeType($kind);
            if ($scopeType === null) {
                continue;
            }
            $objectIds = $this->scopeIds($object, $definition->fieldsForScope($kind));
            if ($objectIds !== [] && $this->legacyAssignmentAllows($ctx, $permissions, $scopeType, $objectIds)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $object @param string[] $fields @return string[] */
    private function scopeIds(array $object, array $fields): array
    {
        $ids = [];
        foreach ($fields as $field) {
            $value = $object[$field] ?? null;
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_scalar($item) && trim((string) $item) !== '') {
                        $ids[] = trim((string) $item);
                    }
                }
            } elseif (is_scalar($value) && trim((string) $value) !== '') {
                $ids[] = trim((string) $value);
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param string[] $permissions @param string[] $objectIds */
    private function legacyAssignmentAllows(AuthContextDTO $ctx, array $permissions, string $scopeType, array $objectIds): bool
    {
        if ($objectIds === []) {
            return false;
        }
        if ($permissions !== []) {
            foreach ($permissions as $permission) {
                if ($ctx->allowsScoped($permission, $scopeType, $objectIds)) {
                    return true;
                }
            }
            return false;
        }
        foreach ($objectIds as $objectId) {
            foreach (($ctx->user?->assignments ?? []) as $assignment) {
                if ($assignment->scopeType === $scopeType && $assignment->scopeId === $objectId) {
                    return true;
                }
            }
        }
        return false;
    }

    private function legacyScopeType(string $kind): ?string
    {
        return match ($kind) {
            'queue' => RoleAssignmentDTO::SCOPE_QUEUE,
            'ci' => RoleAssignmentDTO::SCOPE_CI,
            'project' => RoleAssignmentDTO::SCOPE_PROJECT,
            'drawer' => RoleAssignmentDTO::SCOPE_DRAWER,
            'team' => RoleAssignmentDTO::SCOPE_TEAM,
            default => null,
        };
    }
}
