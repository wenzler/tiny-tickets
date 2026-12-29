<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Core\HttpException;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\AttributeDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\FieldDefinition;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;
use TinyTickets\Model\PolicyCondition;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Model\QueryContractDefinition;
use TinyTickets\Support\ResourceOwnership;

/**
 * Validates AppModel query contracts and compiles scope/ownership, declarative
 * condition and relation predicates into a single pushdown plan applied to
 * candidate rows before count/sort/pagination/export. No per-row policy
 * evaluation or post-count filtering is used for list/count/export.
 */
final class AppModelQueryCompiler
{
    public function __construct(
        private readonly AttributeRegistry $attributes,
        private readonly AppModelRegistry $models,
        private readonly ?TeamHierarchyService $teams = null,
        private readonly ?RelationResolverService $relations = null,
        private readonly ?AccessCacheService $cache = null,
    ) {
    }

    /**
     * Validate scope query parameters before context resolution.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed> context additions for EvaluationContextRequestDTO
     */
    public function scopeContext(ObjectDefinition $object, MethodDefinition $method, array $params): array
    {
        unset($object);
        $type = $this->scopeTypeParam($params);
        $id = $this->scopeIdParam($params);
        if ($type === '' && $id === null) {
            return [];
        }
        $allowedScopes = $this->allowedScopes($method);
        if ($type === '' && $id !== null) {
            throw HttpException::validation(['scopeType' => 'Specify scopeType when scopeId is provided.']);
        }
        if (!in_array($type, $allowedScopes, true)) {
            throw HttpException::validation(['scopeType' => 'Scope type is not allowed by this method/query contract.']);
        }
        if (!in_array($type, ['tenant', 'platform', 'global', 'owner'], true) && ($id === null || $id === '')) {
            throw HttpException::validation(['scopeId' => 'This query scope requires a scopeId.']);
        }
        $context = ['scopeType' => $type];
        if ($id !== null && $id !== '') {
            $context['scopeId'] = $id;
        }
        return $context;
    }

    /**
     * @param array<string,mixed> $params
     * @param array<int,array<string,mixed>> $rows
     * @return array{items:array<int,array<string,mixed>>,all:array<int,array<string,mixed>>,total:int,limit:int,offset:int,sort:string,order:string,filters:array<int,array<string,mixed>>,query:array<string,mixed>}
     */
    public function apply(
        ObjectDefinition $object,
        MethodDefinition $method,
        EvaluationContext $context,
        PolicyDecisionResult $decision,
        array $params,
        array $rows,
        bool $export = false,
    ): array {
        $plan = $this->compileQuery($object, $method, $context, $params);
        $assignmentScopeType = isset($decision->metadata['assignmentScopeType']) && is_string($decision->metadata['assignmentScopeType'])
            ? $decision->metadata['assignmentScopeType'] : '';
        $assignmentScopeId = isset($decision->metadata['assignmentScopeId']) && is_string($decision->metadata['assignmentScopeId'])
            ? $decision->metadata['assignmentScopeId'] : null;
        $assignmentConcrete = $assignmentScopeType !== '' && !in_array($assignmentScopeType, ['tenant', 'all_tenants', 'global'], true);
        $requestedScopeType = strtolower(trim((string) ($plan['scope']['type'] ?? '')));
        $requestedScopeId = $plan['scope']['id'] ?? null;
        $scopePredicateBuilder = function (array $candidateRows) use ($object, $method, $context, $decision, $plan, $assignmentConcrete, $assignmentScopeType, $assignmentScopeId, $requestedScopeType, $requestedScopeId): array {
            $relationIndexes = $this->buildRelationIndexes($method, $context, $candidateRows);
            $predicates = [];
            $predicates[] = static function (array $row) use ($context): bool {
                return !isset($row['tenantId']) || $row['tenantId'] === '' || $row['tenantId'] === $context->tenantId;
            };
            if ($assignmentConcrete) {
                $predicates[] = $this->compileScopePredicate($object, $context, $assignmentScopeType, $assignmentScopeId, $method->capability);
            }
            if ($requestedScopeType !== '' && $requestedScopeType !== 'tenant') {
                if ($assignmentConcrete
                    && $requestedScopeType === strtolower(trim($assignmentScopeType))
                    && !in_array($requestedScopeType, ['tenant', 'platform', 'global', 'all_tenants'], true)
                    && trim((string) $requestedScopeId) !== trim((string) $assignmentScopeId)
                ) {
                    $predicates[] = static fn (array $row): bool => false;
                }
                $predicates[] = $this->compileScopePredicate(
                    $object,
                    $context,
                    $requestedScopeType,
                    $requestedScopeId,
                    $method->capability
                );
            }
            foreach ($method->conditions as $condition) {
                $predicates[] = $this->compileCondition($condition, $object, $context, $relationIndexes);
            }
            $visibleIds = [];
            foreach ($candidateRows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ok = true;
                foreach ($predicates as $predicate) {
                    if (!$predicate($row)) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $id = isset($row['id']) && is_scalar($row['id']) ? trim((string) $row['id']) : '';
                    if ($id === '') {
                        return ['__uncacheable' => true, 'ids' => []];
                    }
                    $visibleIds[$id] = true;
                }
            }
            $ids = array_keys($visibleIds);
            sort($ids, SORT_STRING);
            return ['__uncacheable' => false, 'ids' => $ids];
        };
        $scopedRows = [];
        if ($this->cache !== null) {
            $dependencies = $this->cache->contextDependencyKeys($context);
            $dependencies[] = 'query:' . $object->id;
            $dependencies[] = 'method:' . $object->id . ':' . $method->operation;
            $dependencies[] = 'acl:' . $object->id . ':*';
            if ($context->objectId() !== null) {
                $dependencies[] = 'object:' . $object->id . ':' . $context->objectId();
                $dependencies[] = 'acl:' . $object->id . ':' . $context->objectId();
            }
            foreach ($method->dependencies as $dependency) {
                $dependencies[] = $dependency->type . ':' . $dependency->key;
            }
            foreach ($decision->dependencies as $dependency) {
                if ($dependency->type !== 'context') {
                    $dependencies[] = $dependency->type . ':' . $dependency->key;
                }
            }
            $dependencies = array_values(array_unique($dependencies));
            sort($dependencies, SORT_STRING);
            $key = hash('sha256', (string) json_encode($this->canonicalize([
                'object' => $object->id,
                'operation' => $method->operation,
                'capability' => $method->capability,
                'context' => $context->cacheFingerprint(),
                'decision' => [
                    'allowed' => $decision->allowed,
                    'reason' => $decision->reason,
                    'assignmentScopeType' => $assignmentScopeType,
                    'assignmentScopeId' => $assignmentScopeId,
                    'policyVersion' => $decision->policyVersion,
                    'rolePackVersion' => $decision->rolePackVersion,
                ],
                'scope' => $plan['scope'],
            ]), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $entry = $this->cache->remember(
                $context->tenantId,
                'query_scope',
                $key,
                $dependencies,
                fn (): array => $scopePredicateBuilder($rows),
            );
            $scoped = is_array($entry['value']) ? $entry['value'] : ['__uncacheable' => true, 'ids' => []];
            if (($scoped['__uncacheable'] ?? false) === true) {
                $scopedIds = $scopePredicateBuilder($rows)['ids'];
            } else {
                $scopedIds = is_array($scoped['ids'] ?? null) ? $scoped['ids'] : [];
            }
            $allowed = [];
            foreach ($scopedIds as $id) {
                if (is_scalar($id) && trim((string) $id) !== '') {
                    $allowed[trim((string) $id)] = true;
                }
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = isset($row['id']) && is_scalar($row['id']) ? trim((string) $row['id']) : '';
                if ($id !== '' && isset($allowed[$id])) {
                    $scopedRows[] = $row;
                }
            }
        } else {
            $scoped = $scopePredicateBuilder($rows);
            $allowed = [];
            foreach ($scoped['ids'] as $id) {
                $allowed[$id] = true;
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = isset($row['id']) && is_scalar($row['id']) ? trim((string) $row['id']) : '';
                if ($id !== '' && isset($allowed[$id])) {
                    $scopedRows[] = $row;
                }
            }
        }
        $predicates = [];
        foreach ($plan['filters'] as $filter) {
            $predicates[] = $this->compileFilterPredicate($filter, $object);
        }
        if ($plan['search'] !== '' && $method->query !== null) {
            $predicates[] = $this->compileSearchPredicate($plan['search'], $method->query->search);
        }
        $filtered = [];
        foreach ($scopedRows as $row) {
            $ok = true;
            foreach ($predicates as $predicate) {
                if (!$predicate($row)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $filtered[] = $row;
            }
        }
        $sort = $plan['sort'];
        $order = $plan['order'];
        $descending = $order === 'desc';
        usort($filtered, static function (array $a, array $b) use ($sort, $descending): int {
            $left = self::path($a, $sort);
            $right = self::path($b, $sort);
            if ($left === null && $right === null) {
                $cmp = 0;
            } elseif ($left === null) {
                $cmp = -1;
            } elseif ($right === null) {
                $cmp = 1;
            } elseif (is_numeric($left) && is_numeric($right)) {
                $cmp = (float) $left <=> (float) $right;
            } else {
                $cmp = strnatcasecmp((string) $left, (string) $right);
            }
            if ($cmp === 0) {
                $cmp = strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
            }
            return $descending ? -$cmp : $cmp;
        });
        $total = count($filtered);
        $items = $export ? $filtered : array_slice($filtered, $plan['offset'], $plan['limit']);
        return [
            'items' => array_values($items),
            'all' => array_values($filtered),
            'total' => $total,
            'limit' => $plan['limit'],
            'offset' => $plan['offset'],
            'sort' => $sort,
            'order' => $order,
            'filters' => $plan['filters'],
            'query' => $plan,
        ];
    }

    /** @param array<mixed> $value @return array<mixed> */
    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => is_array($item) ? $this->canonicalize($item) : $item, $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = is_array($item) ? $this->canonicalize($item) : $item;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $params
     * @return array{limit:int,offset:int,sort:string,order:string,search:string,filters:array<int,array<string,mixed>>,scope:array{type:string,id:?string}}
     */
    public function compileQuery(ObjectDefinition $object, MethodDefinition $method, EvaluationContext $context, array $params): array
    {
        $contract = $method->query;
        if ($contract === null) {
            throw HttpException::validation(['query' => 'This method does not declare a query contract.']);
        }
        $errors = [];
        $limit = $contract->defaultLimit;
        if (array_key_exists('limit', $params) && $params['limit'] !== '' && $params['limit'] !== null) {
            $raw = is_scalar($params['limit']) ? trim((string) $params['limit']) : '';
            if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > $contract->maxLimit) {
                $errors['limit'] = 'Limit must be a whole number between 1 and ' . $contract->maxLimit . '.';
            } else {
                $limit = (int) $raw;
            }
        }
        $offset = 0;
        if (array_key_exists('offset', $params) && $params['offset'] !== '' && $params['offset'] !== null) {
            $raw = is_scalar($params['offset']) ? trim((string) $params['offset']) : '';
            if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
                $errors['offset'] = 'Offset must be zero or a positive whole number.';
            } else {
                $offset = (int) $raw;
            }
        }
        $allowedSorts = $contract->sorts;
        if ($allowedSorts === []) {
            if ($contract->defaultSort !== null) {
                $allowedSorts[] = $contract->defaultSort;
            }
            $allowedSorts[] = 'id';
        }
        $allowedSorts = array_values(array_unique($allowedSorts));
        $sort = $contract->defaultSort ?? ($allowedSorts[0] ?? 'id');
        if (array_key_exists('sort', $params) && $params['sort'] !== '' && $params['sort'] !== null) {
            $candidate = is_scalar($params['sort']) ? trim((string) $params['sort']) : '';
            if ($candidate === '' || !in_array($candidate, $allowedSorts, true)) {
                $errors['sort'] = 'Sort must be one of: ' . implode(', ', $allowedSorts) . '.';
            } else {
                $sort = $candidate;
            }
        }
        $order = $contract->defaultOrder;
        if (array_key_exists('order', $params) && $params['order'] !== '' && $params['order'] !== null) {
            $candidate = is_scalar($params['order']) ? strtolower(trim((string) $params['order'])) : '';
            if (!in_array($candidate, ['asc', 'desc'], true)) {
                $errors['order'] = 'Order must be asc or desc.';
            } else {
                $order = $candidate;
            }
        }
        $search = '';
        if (array_key_exists('search', $params) && $params['search'] !== '' && $params['search'] !== null) {
            if ($contract->search === []) {
                $errors['search'] = 'Search is not allowed for this query contract.';
            } elseif (!is_scalar($params['search'])) {
                $errors['search'] = 'Search must be a single text value.';
            } else {
                $search = trim((string) $params['search']);
                if (mb_strlen($search) > 200) {
                    $errors['search'] = 'Search must be 200 characters or fewer.';
                }
            }
        }
        $scopeType = $this->scopeTypeParam($params);
        $scopeId = $this->scopeIdParam($params);
        $allowedScopes = $this->allowedScopes($method);
        $scope = ['type' => $scopeType, 'id' => $scopeId];
        if ($scopeType !== '' || $scopeId !== null) {
            if ($scopeType === '' && $scopeId !== null) {
                $errors['scopeType'] = 'Specify scopeType when scopeId is provided.';
            } elseif (!in_array($scopeType, $allowedScopes, true)) {
                $errors['scopeType'] = 'Scope type is not allowed by this method/query contract.';
            } elseif (!in_array($scopeType, ['tenant', 'platform', 'global', 'owner'], true) && ($scopeId === null || $scopeId === '')) {
                $errors['scopeId'] = 'This query scope requires a scopeId.';
            }
            if ($scopeType === 'owner' && ($scopeId === null || $scopeId === '')) {
                $scope['id'] = $context->actorId();
            }
        }
        $filters = [];
        foreach ($params as $key => $value) {
            if (!is_string($key) || $this->isBaseQueryKey($key)) {
                continue;
            }
            $filterName = $key;
            $operator = null;
            if (!isset($contract->filters[$filterName])) {
                if (preg_match('/^([A-Za-z0-9_]+)(?:\.|__)([a-z_]+)$/', $key, $m) === 1) {
                    $filterName = $m[1];
                    $operator = strtolower($m[2]);
                }
            }
            $filterDef = $contract->filters[$filterName] ?? null;
            if ($filterDef === null) {
                $errors[$key] = 'Unknown query parameter.';
                continue;
            }
            if ($value === '' || $value === null) {
                continue;
            }
            if ($operator === null) {
                $operator = is_array($value) ? 'in' : 'eq';
            }
            if (!in_array($operator, QueryContractDefinition::OPERATORS, true) || !in_array($operator, $filterDef['operators'], true)) {
                $errors[$key] = 'Operator "' . $operator . '" is not allowed for filter ' . $filterName . '.';
                continue;
            }
            $normalized = $this->normalizeFilterValue($operator, $value, $errors, $key);
            if ($normalized === null && (is_array($errors) && isset($errors[$key]))) {
                continue;
            }
            $fieldName = $filterDef['field'];
            $fieldDef = $object->fields[$fieldName] ?? null;
            if ($fieldDef !== null) {
                $valid = $this->validateFilterValueType($fieldDef, $operator, $normalized);
                if (!$valid) {
                    $errors[$key] = 'Value is not valid for field ' . $fieldName . '.';
                    continue;
                }
            }
            $filters[] = ['name' => $filterName, 'field' => $fieldName, 'operator' => $operator, 'value' => $normalized];
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'limit' => $limit,
            'offset' => $offset,
            'sort' => $sort,
            'order' => $order,
            'search' => $search,
            'filters' => $filters,
            'scope' => $scope,
        ];
    }

    /** @return string[] */
    private function allowedScopes(MethodDefinition $method): array
    {
        $methodScopes = $method->scopeKinds;
        $queryScopes = $method->query?->scopeKinds ?? ['tenant'];
        $intersection = array_values(array_intersect($methodScopes, $queryScopes));
        return $intersection !== [] ? $intersection : $queryScopes;
    }

    /** @param array<string,mixed> $params */
    private function scopeTypeParam(array $params): string
    {
        foreach (['scopeType', 'scope_type'] as $key) {
            if (isset($params[$key]) && is_scalar($params[$key]) && trim((string) $params[$key]) !== '') {
                return strtolower(trim((string) $params[$key]));
            }
        }
        return '';
    }

    /** @param array<string,mixed> $params */
    private function scopeIdParam(array $params): ?string
    {
        foreach (['scopeId', 'scope_id'] as $key) {
            if (isset($params[$key]) && is_scalar($params[$key]) && trim((string) $params[$key]) !== '') {
                return trim((string) $params[$key]);
            }
        }
        return null;
    }

    private function isBaseQueryKey(string $key): bool
    {
        return in_array($key, [
            'limit', 'offset', 'sort', 'order', 'search',
            'scopeType', 'scopeId', 'scope_type', 'scope_id',
            'workspaceId', 'workspaceType', 'activeTeamId',
        ], true);
    }

    /**
     * Describe the query contract for effective-access projection using the
     * same validation/pushdown rules as list/count/export execution.
     *
     * @param array<string,mixed> $requestedQuery
     * @return array<string,mixed>|null
     */
    public function describeContract(
        ObjectDefinition $object,
        MethodDefinition $method,
        EvaluationContext $context,
        PolicyDecisionResult $decision,
        array $requestedQuery = [],
    ): ?array {
        $contract = $method->query;
        if ($contract === null) {
            return null;
        }
        $allowedSorts = $contract->sorts;
        if ($allowedSorts === []) {
            if ($contract->defaultSort !== null) {
                $allowedSorts[] = $contract->defaultSort;
            }
            $allowedSorts[] = 'id';
        }
        $allowedSorts = array_values(array_unique($allowedSorts));
        $allowedScopes = $this->allowedScopes($method);
        $assignmentType = isset($decision->metadata['assignmentScopeType']) && is_string($decision->metadata['assignmentScopeType'])
            ? $decision->metadata['assignmentScopeType'] : '';
        $assignmentId = isset($decision->metadata['assignmentScopeId']) && is_string($decision->metadata['assignmentScopeId'])
            ? $decision->metadata['assignmentScopeId'] : null;
        $teamIds = is_array($context->teams['team_ids'] ?? null) ? array_values(array_map('strval', $context->teams['team_ids'])) : [];
        $teamSubtree = is_array($context->teams['team_subtree_ids'] ?? null) ? array_values(array_map('strval', $context->teams['team_subtree_ids'])) : [];
        $consuming = is_array($context->teams['consuming_team_ids'] ?? null) ? array_values(array_map('strval', $context->teams['consuming_team_ids'])) : [];
        $scopeValues = [];
        foreach ($allowedScopes as $scope) {
            if (in_array($scope, ['tenant', 'all_tenants'], true)) {
                $scopeValues[$scope] = [$context->tenantId];
            } elseif (in_array($scope, ['platform', 'global'], true)) {
                $scopeValues[$scope] = [];
            } elseif ($scope === 'owner') {
                $scopeValues[$scope] = $context->actorId() !== '' ? [$context->actorId()] : [];
            } elseif ($scope === 'team') {
                $scopeValues[$scope] = $assignmentType === 'team' && $assignmentId !== null && $assignmentId !== '' ? [$assignmentId] : $teamIds;
            } elseif ($scope === 'team_subtree') {
                $scopeValues[$scope] = $assignmentType === 'team_subtree' && $assignmentId !== null && $assignmentId !== '' ? [$assignmentId] : $teamSubtree;
            } elseif ($scope === 'consuming_team') {
                $scopeValues[$scope] = $assignmentType === 'consuming_team' && $assignmentId !== null && $assignmentId !== '' ? [$assignmentId] : $consuming;
            } else {
                $scopeValues[$scope] = $assignmentType === $scope && $assignmentId !== null && $assignmentId !== '' ? [$assignmentId] : [];
            }
            $scopeValues[$scope] = array_values(array_unique(array_filter($scopeValues[$scope], static fn (string $v): bool => $v !== '')));
        }
        $validation = null;
        if ($requestedQuery !== []) {
            try {
                $plan = $this->compileQuery($object, $method, $context, $requestedQuery);
                $validation = [
                    'valid' => true,
                    'errors' => [],
                    'plan' => [
                        'limit' => $plan['limit'],
                        'offset' => $plan['offset'],
                        'sort' => $plan['sort'],
                        'order' => $plan['order'],
                        'search' => $plan['search'] !== '',
                        'filters' => array_values(array_map(static fn (array $f): string => (string) $f['name'], $plan['filters'])),
                        'scope' => $plan['scope'],
                    ],
                ];
            } catch (HttpException $e) {
                $validation = [
                    'valid' => false,
                    'reason' => $e->errorCode,
                    'errors' => is_array($e->details['fields'] ?? null) ? $e->details['fields'] : [],
                ];
            }
        }
        return [
            'filters' => $contract->filters,
            'search' => $contract->search,
            'sorts' => $allowedSorts,
            'defaultSort' => $contract->defaultSort,
            'defaultOrder' => $contract->defaultOrder,
            'defaultLimit' => $contract->defaultLimit,
            'maxLimit' => $contract->maxLimit,
            'scopeKinds' => $allowedScopes,
            'scopeValues' => $scopeValues,
            'expands' => $contract->expands,
            'metadata' => $contract->metadata,
            'requestedQuery' => $validation,
        ];
    }

    /** @param array<string,mixed> $params @return array<string,mixed>|null */
    private function normalizeFilterValue(string $operator, mixed $value, array &$errors, string $key): mixed
    {
        if (in_array($operator, ['in', 'not_in'], true)) {
            if (is_array($value)) {
                $items = $value;
            } elseif (is_scalar($value)) {
                $items = explode(',', (string) $value);
            } else {
                $items = [];
            }
            $list = [];
            foreach ($items as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $list[] = trim((string) $item);
                }
            }
            if ($list === []) {
                $errors[$key] = 'Provide at least one value for ' . $operator . '.';
                return null;
            }
            return array_values(array_unique($list));
        }
        if ($operator === 'exists') {
            if (is_bool($value)) {
                return $value;
            }
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                $errors[$key] = 'exists expects true or false.';
                return null;
            }
            return $parsed;
        }
        if (!is_scalar($value)) {
            $errors[$key] = 'Filter value must be a single value.';
            return null;
        }
        return trim((string) $value);
    }

    private function validateFilterValueType(FieldDefinition $field, string $operator, mixed $value): bool
    {
        $values = in_array($operator, ['in', 'not_in'], true) && is_array($value) ? $value : [$value];
        foreach ($values as $item) {
            if ($operator === 'exists') {
                if (!is_bool($item)) {
                    return false;
                }
                continue;
            }
            $ok = match ($field->type) {
                'integer' => is_int($item) || (is_string($item) && preg_match('/^-?\d+$/', $item) === 1),
                'number' => is_numeric($item),
                'boolean' => is_bool($item) || filter_var($item, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null,
                'datetime', 'string', 'reference', 'enum' => is_string($item) && $item !== '',
                'string_list' => is_string($item) || is_array($item),
                'json' => is_string($item) || is_array($item),
                default => false,
            };
            if (!$ok) {
                return false;
            }
            if ($field->type === 'enum' && isset($field->metadata['enum']) && is_array($field->metadata['enum'])
                && !in_array((string) $item, array_map('strval', $field->metadata['enum']), true)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<int,array<string,mixed>> $rows @return array<string,array<string,string[]>> */
    private function buildRelationIndexes(MethodDefinition $method, EvaluationContext $context, array $rows): array
    {
        $indexes = [];
        $definitions = $this->models->relations();
        $relationIds = [];
        foreach ($method->conditions as $condition) {
            $this->collectConditionRelationIds($condition, $relationIds);
        }
        foreach (array_keys($relationIds) as $relationId) {
            if (str_starts_with($relationId, 'core.rel.') || !isset($definitions[$relationId])) {
                continue;
            }
            if ($this->relations === null) {
                $indexes[$relationId] = [];
                continue;
            }
            $index = $this->relations->buildIndex($context->tenantId, $definitions[$relationId], $rows, $definitions[$relationId]->maxDepth);
            $indexes[$relationId] = $index['forward'];
        }
        return $indexes;
    }

    /** @param array<string,true> $out */
    private function collectConditionRelationIds(PolicyCondition $condition, array &$out): void
    {
        if (in_array($condition->type, ['all', 'any', 'not'], true)) {
            foreach ($condition->conditions as $child) {
                $this->collectConditionRelationIds($child, $out);
            }
            return;
        }
        if ($condition->type === 'relation' && $condition->relation !== null) {
            $out[$condition->relation] = true;
        }
    }

    /** @param array<string,array<string,string[]>> $relationIndexes */
    private function compileCondition(PolicyCondition $condition, ObjectDefinition $object, EvaluationContext $context, array $relationIndexes): callable
    {
        if ($condition->type === 'all') {
            $children = array_map(fn (PolicyCondition $c): callable => $this->compileCondition($c, $object, $context, $relationIndexes), $condition->conditions);
            return static function (array $row) use ($children): bool {
                foreach ($children as $child) {
                    if (!$child($row)) {
                        return false;
                    }
                }
                return true;
            };
        }
        if ($condition->type === 'any') {
            $children = array_map(fn (PolicyCondition $c): callable => $this->compileCondition($c, $object, $context, $relationIndexes), $condition->conditions);
            return static function (array $row) use ($children): bool {
                foreach ($children as $child) {
                    if ($child($row)) {
                        return true;
                    }
                }
                return false;
            };
        }
        if ($condition->type === 'not') {
            $child = $this->compileCondition($condition->conditions[0], $object, $context, $relationIndexes);
            return static fn (array $row): bool => !$child($row);
        }
        $operator = strtolower(trim((string) ($condition->operator ?? '')));
        if ($operator === '') {
            $operator = $condition->type === 'relation' ? 'related' : 'eq';
        }
        $expected = $this->resolveOperand($condition->value, $context);
        if ($condition->type === 'attribute' && $condition->attribute !== null) {
            $accessor = $this->attributeAccessor($condition->attribute, $object, $context);
            return function (array $row) use ($accessor, $operator, $expected): bool {
                [$exists, $actual] = $accessor($row);
                return $this->compareOperand($actual, $exists, $operator, $expected);
            };
        }
        if ($condition->type === 'relation' && $condition->relation !== null) {
            $relationId = $condition->relation;
            if (str_starts_with($relationId, 'core.rel.')) {
                return function (array $row) use ($relationId, $operator, $expected, $context): bool {
                    $actual = $this->coreRelationTargets($relationId, $row, $context);
                    return $this->compareRelation($actual, $operator, $expected);
                };
            }
            $index = $relationIndexes[$relationId] ?? [];
            return function (array $row) use ($index, $operator, $expected): bool {
                $sourceId = (string) ($row['id'] ?? '');
                $actual = $index[$sourceId] ?? [];
                return $this->compareRelation($actual, $operator, $expected);
            };
        }
        return static fn (array $row): bool => false;
    }

    /** @return callable(array):array{0:bool,1:mixed} */
    private function attributeAccessor(string $attributeId, ObjectDefinition $object, EvaluationContext $context): callable
    {
        $definition = $this->attributes->get($attributeId);
        $field = $this->rowFieldForAttribute($attributeId, $definition, $object);
        if ($field !== null) {
            return static function (array $row) use ($field, $attributeId, $context): array {
                $value = self::path($row, $field);
                if ($value === null && $attributeId === 'core.attr.resource.owner_id') {
                    $value = ResourceOwnership::ownerId($row);
                } elseif ($value === null && $attributeId === 'core.attr.resource.owner_team_id') {
                    $value = ResourceOwnership::ownerTeamId($row);
                } elseif ($value === null && $attributeId === 'core.attr.resource.shared_team_ids') {
                    $value = ResourceOwnership::sharedTeams($row);
                } elseif ($value === null && $attributeId === 'core.attr.resource.state') {
                    $value = $row['status'] ?? $row['lifecycleStatus'] ?? null;
                }
                return [$value !== null && $value !== [], $value];
            };
        }
        $value = $context->attribute($attributeId);
        $exists = $context->hasAttribute($attributeId);
        return static fn (array $row): array => [$exists, $value];
    }

    private function rowFieldForAttribute(string $attributeId, ?AttributeDefinition $definition, ObjectDefinition $object): ?string
    {
        $core = [
            'core.attr.resource.type' => 'type',
            'core.attr.resource.id' => 'id',
            'core.attr.resource.state' => 'state',
            'core.attr.resource.version' => 'version',
            'core.attr.resource.owner_id' => 'ownerId',
            'core.attr.resource.owner_team_id' => 'ownerTeamId',
            'core.attr.resource.shared_team_ids' => 'sharedWith',
            'core.attr.resource.parent_ids' => 'parentIds',
            'core.attr.resource.scope' => 'scope',
        ];
        if (isset($core[$attributeId])) {
            return $core[$attributeId];
        }
        if ($definition === null) {
            return null;
        }
        if (isset($definition->metadata['field']) && is_string($definition->metadata['field']) && isset($object->fields[$definition->metadata['field']])) {
            return $definition->metadata['field'];
        }
        if ($definition->namespace !== 'resource' && $definition->object === null) {
            return null;
        }
        $suffix = $attributeId;
        if (str_contains($suffix, '.')) {
            $suffix = substr($suffix, strrpos($suffix, '.') + 1);
        }
        if (isset($object->fields[$suffix])) {
            return $suffix;
        }
        if ($definition->object === $object->id) {
            foreach (array_keys($object->fields) as $field) {
                if (str_ends_with($attributeId, '.' . $field)) {
                    return $field;
                }
            }
        }
        return null;
    }

    /** @return string[] */
    private function coreRelationTargets(string $relationId, array $row, EvaluationContext $context): array
    {
        return match ($relationId) {
            'core.rel.object_owner' => array_values(array_filter([ResourceOwnership::ownerId($row)])),
            'core.rel.object_owner_team' => array_values(array_filter([ResourceOwnership::ownerTeamId($row)])),
            'core.rel.object_shared_teams' => ResourceOwnership::sharedTeams($row),
            'core.rel.actor_teams' => array_values(array_map('strval', is_array($context->teams['team_ids'] ?? null) ? $context->teams['team_ids'] : [])),
            'core.rel.managed_teams' => array_values(array_map('strval', is_array($context->teams['managed_team_ids'] ?? null) ? $context->teams['managed_team_ids'] : [])),
            'core.rel.team_subtree' => array_values(array_map('strval', is_array($context->teams['team_subtree_ids'] ?? null) ? $context->teams['team_subtree_ids'] : [])),
            default => [],
        };
    }

    private function resolveOperand(mixed $value, EvaluationContext $context): mixed
    {
        if (is_string($value) && str_starts_with($value, '$')) {
            return $context->reference($value, null);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->resolveOperand($item, $context);
            }
            return $out;
        }
        return $value;
    }

    private function compareRelation(array $actual, string $operator, mixed $expected): bool
    {
        if ($operator === 'related') {
            if ($actual === []) {
                return false;
            }
            if ($expected === null || $expected === '' || $expected === []) {
                return true;
            }
            $targets = is_array($expected) ? $this->stringList($expected) : [trim((string) $expected)];
            return array_intersect($actual, $targets) !== [];
        }
        return $this->compareOperand($actual, $actual !== [], $operator, $expected);
    }

    private function compareOperand(mixed $actual, bool $exists, string $operator, mixed $expected): bool
    {
        if ($operator === 'exists') {
            $wanted = $expected === null ? true : (bool) $expected;
            return $exists === $wanted;
        }
        if (!$exists) {
            return false;
        }
        return match ($operator) {
            'eq' => $this->equalValues($actual, $expected),
            'neq' => !$this->equalValues($actual, $expected),
            'in' => is_array($expected) && $this->valueIn($actual, $expected),
            'not_in' => is_array($expected) && !$this->valueIn($actual, $expected),
            'includes_all' => is_array($actual) && is_array($expected) && $this->includesAll($actual, $expected),
            'includes_any' => is_array($actual) && is_array($expected) && $this->includesAny($actual, $expected),
            'gt' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp > 0,
            'gte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp >= 0,
            'lt' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp < 0,
            'lte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp <= 0,
            'matches' => is_string($expected) && $expected !== '' && @preg_match($expected, is_scalar($actual) ? (string) $actual : '') === 1,
            'related' => is_array($actual) && is_array($expected) && array_intersect($this->stringList($actual), $this->stringList($expected)) !== [],
            default => false,
        };
    }

    /** @param array<string,mixed> $filter */
    private function compileFilterPredicate(array $filter, ObjectDefinition $object): callable
    {
        $field = (string) $filter['field'];
        $operator = (string) $filter['operator'];
        $expected = $filter['value'];
        $fieldDef = $object->fields[$field] ?? null;
        return function (array $row) use ($field, $operator, $expected, $fieldDef): bool {
            $actual = self::path($row, $field);
            $exists = $actual !== null;
            if ($operator === 'exists') {
                return ((bool) $expected) === $exists;
            }
            if (!$exists) {
                return false;
            }
            if ($fieldDef !== null && $fieldDef->type === 'boolean' && is_string($actual)) {
                $actual = filter_var($actual, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $actual;
            }
            return match ($operator) {
                'eq' => $this->equalValues($actual, $expected),
                'neq' => !$this->equalValues($actual, $expected),
                'in' => is_array($expected) && $this->valueIn($actual, $expected),
                'not_in' => is_array($expected) && !$this->valueIn($actual, $expected),
                'like', 'contains' => is_scalar($actual) && str_contains(mb_strtolower((string) $actual), mb_strtolower((string) $expected)),
                'prefix' => is_scalar($actual) && str_starts_with(mb_strtolower((string) $actual), mb_strtolower((string) $expected)),
                'gte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp >= 0,
                'lte' => ($cmp = $this->compareOrder($actual, $expected)) !== null && $cmp <= 0,
                default => false,
            };
        };
    }

    /** @param string[] $searchFields */
    private function compileSearchPredicate(string $needle, array $searchFields): callable
    {
        $needle = mb_strtolower($needle);
        return static function (array $row) use ($needle, $searchFields): bool {
            foreach ($searchFields as $field) {
                $value = self::path($row, $field);
                if (is_scalar($value) && str_contains(mb_strtolower((string) $value), $needle)) {
                    return true;
                }
            }
            return false;
        };
    }

    /** @return callable(array):bool */
    private function compileScopePredicate(ObjectDefinition $object, EvaluationContext $context, string $scopeType, ?string $scopeId, string $capability): callable
    {
        $scopeType = strtolower(trim($scopeType));
        $scopeId = $scopeId !== null ? trim($scopeId) : '';
        if ($scopeId === '' && in_array($scopeType, ['owner'], true)) {
            $scopeId = $context->actorId();
        }
        if (in_array($scopeType, ['tenant', 'all_tenants', 'global'], true)) {
            return static fn (array $row): bool => !isset($row['tenantId']) || $row['tenantId'] === $context->tenantId;
        }
        if ($scopeType === 'platform') {
            return static fn (array $row): bool => (($row['scope'] ?? $object->scope) === 'platform');
        }
        if ($scopeId === '') {
            return static fn (array $row): bool => false;
        }
        if ($scopeType === 'owner') {
            return function (array $row) use ($object, $scopeId): bool {
                return in_array($scopeId, $this->rowOwnerIds($row, $object), true);
            };
        }
        if ($scopeType === 'team') {
            return function (array $row) use ($object, $scopeId): bool {
                return in_array($scopeId, $this->rowTeamIds($row, $object), true);
            };
        }
        if ($scopeType === 'team_subtree') {
            $ids = [$scopeId];
            if ($this->teams !== null) {
                $ids = array_values(array_unique(array_merge($ids, $this->teams->descendantIds($context->tenantId, $scopeId, 10, true))));
            }
            return function (array $row) use ($object, $ids): bool {
                return array_intersect($ids, $this->rowTeamIds($row, $object)) !== [];
            };
        }
        if ($scopeType === 'consuming_team') {
            return static fn (array $row): bool => ResourceOwnership::shareAllows($row, $scopeId, $capability);
        }
        $fields = match ($scopeType) {
            'project' => ['projectId', 'projectIds', 'project_id'],
            'drawer' => ['drawerId', 'drawerIds', 'drawer_id'],
            'queue', 'support_queue' => ['queueId', 'queueIds', 'groupId', 'groupIds', 'supportGroupId', 'support_group_id'],
            'ci' => ['ciId', 'ciIds', 'assetId', 'assetIds', 'ci_id', 'asset_id'],
            'service' => ['serviceId', 'serviceIds', 'service_id'],
            'resource' => ['resourceId', 'resourceIds', 'resource_id'],
            default => [$scopeType . 'Id', $scopeType . 'Ids', $scopeType . '_id'],
        };
        return static function (array $row) use ($fields, $scopeId): bool {
            foreach ($fields as $field) {
                $value = self::path($row, $field);
                $values = is_array($value) ? array_map('strval', $value) : (is_scalar($value) ? [(string) $value] : []);
                if (in_array($scopeId, $values, true)) {
                    return true;
                }
            }
            return false;
        };
    }

    /** @return string[] */
    private function rowTeamIds(array $row, ObjectDefinition $object): array
    {
        $ids = [];
        $ownerTeam = ResourceOwnership::ownerTeamId($row);
        if ($ownerTeam !== null) {
            $ids[] = $ownerTeam;
        }
        foreach (ResourceOwnership::sharedTeams($row) as $shared) {
            $ids[] = $shared;
        }
        $fields = array_values(array_unique(array_merge($object->ownershipFields, ['teamId', 'teamIds', 'team_id', 'team_ids', 'ownerTeamId', 'owner_team_id'])));
        foreach ($fields as $field) {
            $value = self::path($row, $field);
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $ids[] = trim((string) $item);
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /** @return string[] */
    private function rowOwnerIds(array $row, ObjectDefinition $object): array
    {
        $ids = [];
        $owner = ResourceOwnership::ownerId($row);
        if ($owner !== null) {
            $ids[] = $owner;
        }
        $fields = array_values(array_unique(array_merge($object->ownershipFields, ['ownerId', 'owner_id', 'assigneeId', 'createdById', 'requestedById'])));
        foreach ($fields as $field) {
            $value = self::path($row, $field);
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $ids[] = trim((string) $item);
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param array<mixed> $value @return string[] */
    private function stringList(array $value): array
    {
        $out = [];
        foreach ($value as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $out[] = trim((string) $item);
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    private function valueIn(mixed $actual, array $haystack): bool
    {
        foreach ($haystack as $candidate) {
            if ($this->equalValues($actual, $candidate)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<mixed> $actual @param array<mixed> $expected */
    private function includesAll(array $actual, array $expected): bool
    {
        $list = $this->stringList($actual);
        foreach ($expected as $candidate) {
            if (is_scalar($candidate) && !in_array((string) $candidate, $list, true)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<mixed> $actual @param array<mixed> $expected */
    private function includesAny(array $actual, array $expected): bool
    {
        $list = $this->stringList($actual);
        foreach ($expected as $candidate) {
            if (is_scalar($candidate) && in_array((string) $candidate, $list, true)) {
                return true;
            }
        }
        return false;
    }

    private function equalValues(mixed $left, mixed $right): bool
    {
        if (is_array($left) || is_array($right)) {
            if (!is_array($left) || !is_array($right)) {
                return false;
            }
            return $this->stringList($left) === $this->stringList($right);
        }
        if (is_bool($left) || is_bool($right)) {
            return is_bool($left) === is_bool($right) && (bool) $left === (bool) $right;
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left === (float) $right;
        }
        if ($left === null || $right === null) {
            return $left === $right;
        }
        return is_scalar($left) && is_scalar($right) && trim((string) $left) === trim((string) $right);
    }

    private function compareOrder(mixed $left, mixed $right): ?int
    {
        if ($left === null || $right === null) {
            return null;
        }
        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left <=> (float) $right;
        }
        if (is_string($left) && is_string($right)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $left) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}/', $right) === 1) {
                try {
                    return (new \DateTimeImmutable($left)) <=> (new \DateTimeImmutable($right));
                } catch (Throwable) {
                    return null;
                }
            }
            return strcmp($left, $right);
        }
        return null;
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
}
