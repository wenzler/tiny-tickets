<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;
use TinyTickets\Model\PolicyObligation;
use TinyTickets\Model\RouteDefinition;
use TinyTickets\Model\ScreenDefinition;

/**
 * Versioned context-aware effective-access/query projection
 * (`tiny-tickets-effective-access-v1`) derived from the same EvaluationContext,
 * policy evaluation, method field contract and query compiler used by AppModel
 * endpoint enforcement. No role permission matrices, policy hook definitions,
 * ACL rows or secrets are exposed.
 */
final class EffectiveAccessService
{
    public const SCHEMA = 'tiny-tickets-effective-access-v1';
    public const SCHEMA_VERSION = 1;
    public const DEFAULT_CACHE_TTL = 60;

    public function __construct(
        private readonly AppModelRegistry $models,
        private readonly AppModelRecordStore $records,
        private readonly AppModelMethodRuntime $runtime,
        private readonly AppModelQueryCompiler $queries,
        private readonly EvaluationContextService $contexts,
        private readonly WorkspacePluginService $plugins,
        private readonly InvalidationSignalService $invalidations,
        private readonly AccessCacheService $accessCache,
        private readonly FieldAccessService $fieldAccess,
        private readonly ?DomainAuditService $audit = null,
        private readonly int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL,
    ) {
        if ($cacheTtlSeconds < 0) {
            throw new \InvalidArgumentException('Effective access cache TTL cannot be negative.');
        }
    }

    public function clearCache(?string $tenantId = null): void
    {
        $this->accessCache->clear($tenantId);
    }

    /**
     * @param array<string,mixed> $context raw projection context selectors
     * @return array<string,mixed>
     */
    public function project(AuthContextDTO $ctx, array $context = []): array
    {
        $request = $this->normalizeContext($context);
        $requested = null;
        if ($request['objectType'] !== null) {
            $requested = $this->findObject($request['objectType']);
            if ($requested === null) {
                throw HttpException::validation(['objectType' => 'Select a valid AppModel object type.']);
            }
        }
        if ($request['appId'] !== null && $this->models->get($request['appId']) === null) {
            throw HttpException::validation(['app' => 'Select a registered AppModel app.']);
        }
        if ($request['objectId'] !== null && $requested === null) {
            throw HttpException::validation(['objectType' => 'Specify objectType when objectId is provided.']);
        }
        if ($request['screen'] !== null) {
            $foundScreen = false;
            foreach ($this->models->apps() as $appId => $model) {
                if ($request['appId'] !== null && $request['appId'] !== $appId) {
                    continue;
                }
                if (isset($model->screens[$request['screen']])) {
                    $foundScreen = true;
                    break;
                }
            }
            if (!$foundScreen) {
                throw HttpException::validation(['screen' => 'Select a valid AppModel screen.']);
            }
        }
        if ($request['operation'] !== null && $requested !== null && !isset($requested['object']->methods[$request['operation']])) {
            throw HttpException::validation(['operation' => 'Select a valid operation for this object type.']);
        }
        $targetRow = null;
        if ($requested !== null && $request['objectId'] !== null) {
            if (($requested['object']->metadata['target'] ?? null) === 'provider') {
                $targetRow = ['id' => $request['objectId'], 'tenantId' => $ctx->tenant->id];
            } else {
                $targetRow = $this->records->find($ctx->tenant->id, $requested['model'], $requested['object'], $request['objectId']);
                if ($targetRow === null) {
                    throw HttpException::notFound('Record not found.', 'appmodel_record_not_found');
                }
            }
        }
        $scopeContext = $this->scopeContext($request);
        $baseDto = new EvaluationContextRequestDTO(
            auth: $ctx,
            operation: 'effective_access',
            capability: null,
            appId: $request['appId'] ?? ($requested['model']->appId ?? null),
            workspaceId: $request['workspaceId'],
            workspaceType: $request['workspaceType'],
            activeTeamId: $request['activeTeamId'],
            objectType: $requested['object']->id ?? null,
            objectId: $request['objectId'],
            object: $targetRow ?? [],
            workflow: [],
            environment: [],
            input: $request['input'],
            query: $request['query'],
            fields: [],
            objectPath: [],
            context: $scopeContext,
            httpMethod: null,
        );
        $baseContext = $this->contexts->resolve($baseDto, false);
        $baseFingerprint = $baseContext->cacheFingerprint();
        $assignments = $this->runtime->assignmentsForContext($baseContext);
        $rawKey = $this->cacheKey($ctx, $request, $baseContext, $baseFingerprint, $assignments);
        $composedKey = $this->accessCache->composeKey('effective_access', $rawKey);
        $dependencies = $this->projectionDependencies($ctx, $request, $requested, $targetRow, $baseContext, $assignments);
        $expiresAt = $this->accessCache->now() + max(0, $this->cacheTtlSeconds);
        $validityExpiry = $this->assignmentExpiry($assignments);
        if ($validityExpiry !== null) {
            $expiresAt = min($expiresAt, $validityExpiry);
        }
        $entry = $this->accessCache->remember(
            $ctx->tenant->id,
            'effective_access',
            $rawKey,
            $dependencies,
            function () use ($ctx, $request, $requested, $targetRow, $baseContext, $baseFingerprint, $scopeContext, $composedKey, $dependencies): array {
                return $this->buildProjection($ctx, $request, $requested, $targetRow, $baseContext, $baseFingerprint, $scopeContext, $composedKey, $dependencies);
            },
            $expiresAt,
        );
        $projection = $entry['value'];
        $projection['cache']['hit'] = (bool) $entry['hit'];
        $projection['cache']['coalesced'] = (bool) $entry['coalesced'];
        $projection['cache']['source'] = (string) $entry['source'];
        $projection['cache']['epoch'] = $this->invalidations->epoch($ctx->tenant->id);
        $this->auditResolved($ctx, $baseContext, $request, $projection, $baseFingerprint, (bool) ($entry['hit'] || $entry['coalesced']));
        return $projection;
    }

    /**
     * @param array<string,mixed> $request
     * @param array{model:AppModelDefinition,object:ObjectDefinition}|null $requested
     * @param array<string,mixed>|null $targetRow
     * @param array<string,mixed> $scopeContext
     * @param string[] $dependencyKeys
     * @return array<string,mixed>
     */
    private function buildProjection(
        AuthContextDTO $ctx,
        array $request,
        ?array $requested,
        ?array $targetRow,
        EvaluationContext $baseContext,
        string $baseFingerprint,
        array $scopeContext,
        string $cacheKey,
        array $dependencyKeys,
    ): array {
        $versions = [];
        foreach ($dependencyKeys as $key) {
            $versions[$key] = $this->invalidations->version($ctx->tenant->id, $key);
        }
        $apps = [];
        $routes = [];
        $models = $this->models->apps();
        ksort($models, SORT_STRING);
        foreach ($models as $appId => $model) {
            if ($request['appId'] !== null && $request['appId'] !== $appId) {
                continue;
            }
            $projected = $this->projectApp($ctx, $model, $request, $targetRow, $scopeContext);
            $apps[$appId] = $projected['app'];
            foreach ($projected['routes'] as $key => $route) {
                $routes[$key] = $route;
            }
        }
        ksort($routes, SORT_STRING);
        $contextFingerprint = $baseFingerprint;
        $projection = [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'view' => $request['view'],
            'contextFingerprint' => $contextFingerprint,
            'actor' => [
                'id' => $baseContext->actorId(),
                'kind' => $baseContext->actorKind(),
                'actorless' => (bool) ($baseContext->actor['actorless'] ?? false),
                'tenantId' => $ctx->tenant->id,
                'tenantSlug' => $ctx->tenant->slug,
                'teamIds' => $this->stringList($baseContext->teams['team_ids'] ?? []),
                'memberTeamIds' => $this->stringList($baseContext->teams['member_team_ids'] ?? []),
                'managerTeamIds' => $this->stringList($baseContext->teams['manager_team_ids'] ?? []),
                'managedTeamIds' => $this->stringList($baseContext->teams['managed_team_ids'] ?? []),
                'teamSubtreeIds' => $this->stringList($baseContext->teams['team_subtree_ids'] ?? []),
                'activeTeamId' => $baseContext->activeTeamId(),
                'workspaceId' => $baseContext->workspaceId(),
                'workspaceType' => $baseContext->workspaceType(),
                'callingApp' => $baseContext->actor['calling_app'] ?? null,
                'onBehalfOf' => $baseContext->actor['on_behalf_of'] ?? null,
            ],
            'context' => [
                'app' => $request['appId'],
                'workspaceId' => $request['workspaceId'],
                'workspaceType' => $request['workspaceType'],
                'objectType' => $requested['object']->id ?? null,
                'objectId' => $request['objectId'],
                'screen' => $request['screen'],
                'operation' => $request['operation'],
                'activeTeamId' => $request['activeTeamId'],
                'scope' => array_filter([
                    'type' => $request['scopeType'],
                    'id' => $request['scopeId'],
                ], static fn (mixed $value): bool => $value !== null),
                'hasQuery' => $request['query'] !== [],
                'hasInput' => $request['input'] !== [],
                'fingerprint' => $contextFingerprint,
            ],
            'apps' => $apps,
            'routes' => $routes,
            'cache' => [
                'key' => $cacheKey,
                'contextFingerprint' => $contextFingerprint,
                'epoch' => $this->invalidations->epoch($ctx->tenant->id),
                'ttlSeconds' => $this->cacheTtlSeconds,
                'hit' => false,
                'coalesced' => false,
                'source' => 'computed',
                'dependencies' => $dependencyKeys,
                'versions' => $versions,
            ],
        ];
        $projection['etag'] = hash('sha256', (string) json_encode($this->canonicalize($projection), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        return $projection;
    }

    /**
     * @param array<string,mixed> $request
     * @param array<string,mixed>|null $targetRow
     * @param array<string,mixed> $scopeContext
     * @return array{app:array<string,mixed>,routes:array<string,array<string,mixed>>,dependencies:array<int,string>}
     */
    private function projectApp(
        AuthContextDTO $ctx,
        AppModelDefinition $model,
        array $request,
        ?array $targetRow,
        array $scopeContext,
    ): array {
        $appId = $model->appId;
        if (($request['view'] ?? 'full') === 'shell') {
            return $this->projectAppShell($ctx, $model, $request, $targetRow, $scopeContext);
        }
        $enabled = $this->runtime->appEnabled($ctx, $appId);
        $dependencies = ['app:' . $appId => true];
        $objects = [];
        $allDecisions = [];
        $routes = [];
        $screens = [];

        foreach ($model->objects as $objectId => $object) {
            $methods = [];
            $access = [];
            $actions = [];
            $objectDecisions = [];
            foreach ($object->methods as $operation => $method) {
                $projectedMethod = $this->evaluateMethodForProjection($model, $object, $method, $ctx, $request, $targetRow, $scopeContext);
                $isQuery = $projectedMethod['isQuery'];
                $isTargetObject = $projectedMethod['isTargetObject'];
                $evaluated = $projectedMethod['evaluated'];
                /** @var EvaluationContext $methodContext */
                $methodContext = $evaluated['context'];
                $decision = $evaluated['decision'];
                $fieldContract = $this->runtime->methodFieldContract($object, $method, $ctx, $decision);
                $queryContract = $this->queries->describeContract($object, $method, $methodContext, $decision, $isQuery ? $request['query'] : []);
                $obligations = $this->obligationTypes($decision);
                $methods[$operation] = [
                    'id' => $objectId . ':' . $operation,
                    'operation' => $operation,
                    'httpMethod' => $method->httpMethod,
                    'path' => $method->path,
                    'classification' => 'method',
                    'handler' => is_string($method->handler) ? $method->handler : 'callable',
                    'allowed' => $decision->allowed,
                    'reason' => $decision->reason,
                    'scopeKinds' => $method->scopeKinds,
                    'ownershipFields' => $method->ownershipFields,
                    'query' => $queryContract,
                    'fields' => $fieldContract,
                    'obligations' => $obligations,
                    'requiresApproval' => (bool) (($fieldContract['approvalRequired'] ?? false) || in_array('require_approval', $obligations, true)),
                    'fourEyes' => in_array('four_eyes', $obligations, true),
                    'auditRequired' => $method->audit !== null || in_array('audit', $obligations, true),
                    'action' => $method->action,
                    'ui' => $this->methodUi($method),
                ];
                $access[$operation] = $decision->allowed;
                $objectDecisions[$operation] = $decision;
                if ($method->action !== null) {
                    $actions[] = [
                        'operation' => $operation,
                        'placement' => (string) ($method->action['placement'] ?? 'detail'),
                        'allowed' => $decision->allowed,
                        'reason' => $decision->reason,
                        'action' => $method->action,
                    ];
                }
                $routeKey = $method->httpMethod . ' ' . $method->path;
                $routes[$routeKey] = [
                    'method' => $method->httpMethod,
                    'path' => $method->path,
                    'classification' => 'method',
                    'appId' => $appId,
                    'objectType' => $objectId,
                    'operation' => $operation,
                    'allowed' => $decision->allowed,
                    'reason' => $decision->reason,
                    'httpMethod' => $method->httpMethod,
                ];
                $dependencies['method:' . $objectId . ':' . $operation] = true;
                if ($isQuery) {
                    $dependencies['query:' . $objectId] = true;
                }
                if ($isTargetObject) {
                    $dependencies['object:' . $objectId . ':' . (string) $request['objectId']] = true;
                }
                foreach ($method->dependencies as $dependency) {
                    $dependencies[$dependency->type . ':' . $dependency->key] = true;
                }
                foreach ($decision->dependencies as $dependency) {
                    if ($dependency->type === 'context') {
                        continue;
                    }
                    $dependencies[$dependency->type . ':' . $dependency->key] = true;
                }
            }
            $objectFields = $this->objectFieldContract($object, $ctx);
            $objects[$objectId] = [
                'id' => $objectId,
                'label' => $object->label,
                'description' => $object->description,
                'icon' => $object->icon,
                'scope' => $object->scope,
                'parent' => $object->parent,
                'children' => $object->children,
                'navigation' => $object->navigation,
                'fields' => $objectFields,
                'methods' => $methods,
                'access' => $access,
                'actions' => $actions,
            ];
            $allDecisions[$objectId] = $objectDecisions;
        }

        foreach ($model->routes as $route) {
            $explicitDecision = $this->explicitRouteDecision($route, $ctx, $appId, $enabled);
            $routeKey = $route->httpMethod . ' ' . $route->path;
            $routes[$routeKey] = [
                'method' => $route->httpMethod,
                'path' => $route->path,
                'httpMethod' => $route->httpMethod,
                'classification' => $route->classification,
                'appId' => $appId,
                'routeId' => $route->id,
                'actorless' => (bool) ($route->metadata['actorless'] ?? false),
                'allowed' => $explicitDecision[0],
                'reason' => $explicitDecision[1],
            ];
            $dependencies['route:' . $route->id] = true;
        }

        foreach ($model->screens as $screen) {
            $screens[$screen->id] = $this->projectScreen($screen, $model, $allDecisions, $enabled);
        }
        $navigation = $this->buildNavigation($screens, $model);
        $landing = $this->landing($model, $screens);
        $tree = $this->buildObjectTree($model, $objects);
        $pluginMeta = $this->plugins->catalog()[$appId] ?? [];
        return [
            'app' => [
                'id' => $appId,
                'label' => (string) ($pluginMeta['label'] ?? $model->metadata['label'] ?? $appId),
                'brand' => (string) ($pluginMeta['brand'] ?? $pluginMeta['label'] ?? $model->metadata['brand'] ?? $model->metadata['label'] ?? $appId),
                'icon' => (string) ($pluginMeta['railIcon'] ?? $pluginMeta['icon'] ?? $model->metadata['icon'] ?? 'bi-grid'),
                'enabled' => $enabled,
                'schemaVersion' => $model->schemaVersion,
                'modelVersion' => $model->modelVersion,
                'objects' => $objects,
                'tree' => $tree,
                'screens' => $screens,
                'navigation' => $navigation,
                'landing' => $landing,
            ],
            'routes' => $routes,
            'dependencies' => array_keys($dependencies),
        ];
    }

    /** @param array<string,mixed> $request @return array{isQuery:bool,isTargetObject:bool,evaluated:array<string,mixed>} */
    private function evaluateMethodForProjection(
        AppModelDefinition $model,
        ObjectDefinition $object,
        MethodDefinition $method,
        AuthContextDTO $ctx,
        array $request,
        ?array $targetRow,
        array $scopeContext,
    ): array {
        $isQuery = $this->isQueryMethod($method);
        $isCreate = strtolower($method->operation) === 'create' || (is_string($method->handler) && strtolower($method->handler) === 'generic:create');
        $isTargetObject = $targetRow !== null && ($request['objectType'] ?? null) === $object->id;
        $row = $isTargetObject ? $targetRow : null;
        $target = null;
        if ($isCreate) {
            $target = array_merge(['tenantId' => $ctx->tenant->id], isset($object->fields['ownerId']) && $ctx->actorId() !== null ? ['ownerId' => $ctx->actorId()] : [], $request['input']);
        } elseif ($row !== null) {
            $target = $row;
        } elseif ($request['input'] !== [] && $this->runtime->isMethodMutating($method)) {
            $target = $request['input'];
        }
        $fields = $isQuery ? array_keys($request['query']) : array_keys($request['input']);
        $input = $isQuery ? [] : $request['input'];
        $query = $isQuery ? $request['query'] : [];
        $evaluated = $this->runtime->evaluateMethodDecision(
            $model,
            $object,
            $method,
            $ctx,
            $row,
            $target,
            $fields,
            $input,
            $query,
            $scopeContext,
            null,
            false,
        );
        return ['isQuery' => $isQuery, 'isTargetObject' => $isTargetObject, 'evaluated' => $evaluated];
    }

    /**
     * Lightweight navigation/shell projection used by the browser bootstrap:
     * app metadata, screen descriptors/navigation/tree and only the method
     * decisions referenced by screens. Full method/field/query contracts are
     * fetched lazily per app (`?app=<id>`).
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed>|null $targetRow
     * @param array<string,mixed> $scopeContext
     * @return array{app:array<string,mixed>,routes:array<string,array<string,mixed>>,dependencies:array<int,string>}
     */
    private function projectAppShell(
        AuthContextDTO $ctx,
        AppModelDefinition $model,
        array $request,
        ?array $targetRow,
        array $scopeContext,
    ): array {
        unset($request, $targetRow, $scopeContext);
        $appId = $model->appId;
        $enabled = $this->runtime->appEnabled($ctx, $appId);
        $screens = [];
        foreach ($model->screens as $screen) {
            $screens[$screen->id] = [
                'id' => $screen->id,
                'object' => $screen->object,
                'kind' => $screen->kind,
                'title' => $screen->title,
                'route' => $this->screenRoute($screen),
            ];
        }
        $landing = null;
        $declared = $model->metadata['landing'] ?? $model->metadata['landingScreen'] ?? $model->metadata['defaultScreen'] ?? null;
        if (is_string($declared) && trim($declared) !== '') {
            $declared = trim($declared);
            foreach ($screens as $screenId => $screen) {
                if (($screenId === $declared || $screen['route'] === $declared) && is_string($screen['route']) && $screen['route'] !== '') {
                    $landing = ['screen' => $screenId, 'route' => $screen['route']];
                    break;
                }
            }
        }
        if ($landing === null) {
            foreach ($model->screens as $screen) {
                $route = $this->screenRoute($screen);
                if (is_string($route) && $route !== '' && (isset($screen->metadata['nav']) || isset($screen->metadata['navigation']))) {
                    $landing = ['screen' => $screen->id, 'route' => $route];
                    break;
                }
            }
        }
        if ($landing === null) {
            foreach ($screens as $screenId => $screen) {
                if (is_string($screen['route'] ?? null) && $screen['route'] !== '') {
                    $landing = ['screen' => $screenId, 'route' => $screen['route']];
                    break;
                }
            }
        }
        $pluginMeta = $this->plugins->catalog()[$appId] ?? [];
        return [
            'app' => [
                'id' => $appId,
                'label' => (string) ($pluginMeta['label'] ?? $model->metadata['label'] ?? $appId),
                'brand' => (string) ($pluginMeta['brand'] ?? $pluginMeta['label'] ?? $model->metadata['brand'] ?? $model->metadata['label'] ?? $appId),
                'icon' => (string) ($pluginMeta['railIcon'] ?? $pluginMeta['icon'] ?? $model->metadata['icon'] ?? 'bi-grid'),
                'enabled' => $enabled,
                'schemaVersion' => $model->schemaVersion,
                'modelVersion' => $model->modelVersion,
                'landing' => $landing,
                'objects' => [],
                'tree' => [],
                'screens' => $screens,
                'navigation' => [],
            ],
            'routes' => [],
            'dependencies' => ['app:' . $appId],
        ];
    }

    private function screenOperation(ScreenDefinition $screen, AppModelDefinition $model): ?string
    {
        if (isset($screen->metadata['operation']) && is_string($screen->metadata['operation']) && trim($screen->metadata['operation']) !== '') {
            return strtolower(trim($screen->metadata['operation']));
        }
        if (isset($screen->metadata['method']) && is_string($screen->metadata['method']) && trim($screen->metadata['method']) !== '') {
            return strtolower(trim($screen->metadata['method']));
        }
        $object = $model->objects[$screen->object] ?? null;
        if ($object === null) {
            return null;
        }
        $candidates = match ($screen->kind) {
            'list' => ['list', 'read'],
            'detail' => ['read', 'detail', 'get'],
            'create' => ['create'],
            'edit' => ['update', 'edit'],
            'action' => [],
            default => ['read'],
        };
        if ($screen->kind === 'action') {
            foreach ($object->methods as $method) {
                if ($method->action !== null) {
                    return $method->operation;
                }
            }
        }
        foreach ($candidates as $candidate) {
            if (isset($object->methods[$candidate])) {
                return $candidate;
            }
        }
        return null;
    }

    private function screenRoute(ScreenDefinition $screen): ?string
    {
        foreach (['route', 'path'] as $key) {
            if (isset($screen->metadata[$key]) && is_string($screen->metadata[$key]) && str_starts_with(trim($screen->metadata[$key]), '/')) {
                return trim($screen->metadata[$key]);
            }
        }
        $navigation = $screen->metadata['nav'] ?? $screen->metadata['navigation'] ?? null;
        if (is_array($navigation) && isset($navigation['route']) && is_string($navigation['route']) && str_starts_with(trim($navigation['route']), '/')) {
            return trim($navigation['route']);
        }
        return null;
    }

    /** @param array<string,array<string,array<string,mixed>>> $allDecisions */
    private function projectScreen(ScreenDefinition $screen, AppModelDefinition $model, array $allDecisions, bool $enabled): array
    {
        $operation = $this->screenOperation($screen, $model);
        $objectId = $screen->object;
        $object = $model->objects[$objectId] ?? null;
        $allowed = false;
        $reason = 'method_unavailable';
        if (!$enabled) {
            $reason = 'plugin_disabled';
        } elseif ($operation !== null && isset($allDecisions[$objectId][$operation])) {
            $decision = $allDecisions[$objectId][$operation];
            $allowed = $decision->allowed;
            $reason = $decision->reason;
        }
        $route = $this->screenRoute($screen);
        $navigation = null;
        if (isset($screen->metadata['nav']) && is_array($screen->metadata['nav'])) {
            $navigation = $screen->metadata['nav'];
        } elseif (isset($screen->metadata['navigation']) && is_array($screen->metadata['navigation'])) {
            $navigation = $screen->metadata['navigation'];
        }
        return [
            'id' => $screen->id,
            'object' => $screen->object,
            'objectLabel' => $object?->label ?? $screen->object,
            'kind' => $screen->kind,
            'title' => $screen->title,
            'subtitle' => $screen->subtitle,
            'form' => $screen->form,
            'template' => $screen->template,
            'slots' => array_map(static fn ($slot): array => $slot->toArray(), array_values($screen->slots)),
            'metadata' => $screen->metadata,
            'route' => $route,
            'operation' => $operation,
            'allowed' => $allowed,
            'reason' => $reason,
            'navigation' => $navigation,
        ];
    }

    /** @param array<string,array<string,mixed>> $screens @return array<int,array<string,mixed>> */
    private function buildNavigation(array $screens, AppModelDefinition $model): array
    {
        $groups = [];
        $linksByGroup = [];
        $groupDefs = $this->navigationGroupDefinitions($model);
        foreach ($screens as $screen) {
            if (($screen['allowed'] ?? false) !== true || !is_string($screen['route'] ?? null) || !is_array($screen['navigation'] ?? null)) {
                continue;
            }
            $nav = $screen['navigation'];
            $groupId = trim((string) ($nav['group'] ?? $nav['groupKey'] ?? 'general')) ?: 'general';
            $definition = $groupDefs[$groupId] ?? [];
            $groups[$groupId] ??= [
                'id' => $groupId,
                'label' => (string) ($definition['label'] ?? $nav['groupLabel'] ?? ucfirst(str_replace(['_', '-'], ' ', $groupId))),
                'labelKey' => (string) ($definition['labelKey'] ?? $nav['groupLabelKey'] ?? ''),
                'icon' => (string) ($definition['icon'] ?? 'bi-folder2'),
                'order' => (int) ($definition['order'] ?? 100),
            ];
            $linksByGroup[$groupId][] = [
                'screen' => $screen['id'],
                'key' => (string) ($nav['key'] ?? $screen['id']),
                'route' => $screen['route'],
                'href' => '#' . $screen['route'],
                'label' => (string) ($nav['label'] ?? $screen['title'] ?? $screen['id']),
                'labelKey' => (string) ($nav['labelKey'] ?? ''),
                'icon' => (string) ($nav['icon'] ?? 'bi-square'),
                'order' => (int) ($nav['order'] ?? 100),
            ];
        }
        $out = [];
        foreach ($groups as $groupId => $group) {
            $links = $linksByGroup[$groupId] ?? [];
            if ($links === []) {
                continue;
            }
            usort($links, static fn (array $a, array $b): int => [$a['order'], $a['key']] <=> [$b['order'], $b['key']]);
            foreach ($links as &$link) {
                unset($link['order']);
            }
            unset($link);
            $out[] = $group + ['links' => $links];
        }
        usort($out, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        foreach ($out as &$group) {
            unset($group['order']);
        }
        unset($group);
        return $out;
    }

    /** @return array<string,array<string,mixed>> */
    private function navigationGroupDefinitions(AppModelDefinition $model): array
    {
        $raw = $model->metadata['navigationGroups'] ?? [];
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        if (array_is_list($raw)) {
            foreach ($raw as $row) {
                if (is_array($row) && is_string($row['id'] ?? null) && trim($row['id']) !== '') {
                    $out[trim($row['id'])] = $row;
                }
            }
        } else {
            foreach ($raw as $id => $row) {
                if (is_string($id) && is_array($row)) {
                    $row['id'] ??= $id;
                    $out[$id] = $row;
                }
            }
        }
        return $out;
    }

    /** @param array<string,array<string,mixed>> $screens @return array{screen:string,route:?string}|null */
    private function landing(AppModelDefinition $model, array $screens): ?array
    {
        $declared = $model->metadata['landing'] ?? $model->metadata['landingScreen'] ?? $model->metadata['defaultScreen'] ?? null;
        if (is_string($declared) && trim($declared) !== '') {
            $declared = trim($declared);
            foreach ($screens as $screen) {
                if (($screen['allowed'] ?? false) !== true) {
                    continue;
                }
                if ($screen['id'] === $declared || $screen['route'] === $declared) {
                    return ['screen' => $screen['id'], 'route' => $screen['route']];
                }
            }
        }
        foreach ($screens as $screen) {
            if (($screen['allowed'] ?? false) === true && is_string($screen['route'] ?? null) && $screen['navigation'] !== null) {
                return ['screen' => $screen['id'], 'route' => $screen['route']];
            }
        }
        foreach ($screens as $screen) {
            if (($screen['allowed'] ?? false) === true && is_string($screen['route'] ?? null)) {
                return ['screen' => $screen['id'], 'route' => $screen['route']];
            }
        }
        foreach ($screens as $screen) {
            if (($screen['allowed'] ?? false) === true) {
                return ['screen' => $screen['id'], 'route' => $screen['route']];
            }
        }
        return null;
    }

    /** @param array<string,array<string,mixed>> $objects @return array<int,array<string,mixed>> */
    private function buildObjectTree(AppModelDefinition $model, array $objects): array
    {
        $childrenByParent = [];
        $roots = [];
        foreach ($objects as $id => $object) {
            $parent = $object['parent'] ?? null;
            if (is_string($parent) && $parent !== '' && isset($objects[$parent])) {
                $childrenByParent[$parent][] = $id;
            } else {
                $roots[] = $id;
            }
        }
        $node = static function (string $id) use (&$node, $childrenByParent, $objects): array {
            $children = [];
            foreach ($childrenByParent[$id] ?? [] as $childId) {
                $children[] = $node($childId);
            }
            return [
                'id' => $id,
                'label' => $objects[$id]['label'],
                'icon' => $objects[$id]['icon'],
                'scope' => $objects[$id]['scope'],
                'children' => $children,
            ];
        };
        $tree = [];
        foreach ($roots as $rootId) {
            $tree[] = $node($rootId);
        }
        return $tree;
    }

    /** @return array<string,array<string,mixed>> */
    private function objectFieldContract(ObjectDefinition $object, AuthContextDTO $ctx): array
    {
        $readDenied = [];
        $writeDenied = [];
        foreach ($this->fieldAccess->facets() as $facetId => $definition) {
            $facetFields = is_array($definition['fields'] ?? null) ? array_map('strval', $definition['fields']) : [];
            if (!$this->fieldAccess->canRead($ctx, (string) $facetId)) {
                foreach ($facetFields as $field) {
                    $readDenied[$field] = true;
                }
            }
            if (!$this->fieldAccess->canWrite($ctx, (string) $facetId)) {
                foreach ($facetFields as $field) {
                    $writeDenied[$field] = true;
                }
            }
        }
        $out = [];
        foreach ($object->fields as $name => $field) {
            $redacted = isset($readDenied[$name]);
            $writable = !isset($writeDenied[$name]) && !$this->runtime->isReadOnly();
            $out[$name] = [
                'name' => $name,
                'type' => $field->type,
                'source' => $field->source,
                'metadata' => $field->metadata,
                'readable' => !$redacted,
                'writable' => $writable,
                'redacted' => $redacted,
            ];
        }
        return $out;
    }

    /** @return array{0:bool,1:string} */
    private function explicitRouteDecision(RouteDefinition $route, AuthContextDTO $ctx, string $appId, bool $enabled): array
    {
        if (!$enabled) {
            return [false, 'plugin_disabled'];
        }
        if ($route->classification === 'public' || $route->classification === 'auth') {
            return [true, 'allowed'];
        }
        if (!$ctx->isAppToken()) {
            return [false, 'app_token_required'];
        }
        if ($ctx->appProvider !== $appId) {
            return [false, 'app_token_audience'];
        }
        $actorless = (bool) ($route->metadata['actorless'] ?? false);
        if (!$actorless && $ctx->isActorless()) {
            return [false, 'actorless_forbidden'];
        }
        return [true, 'allowed'];
    }

    private function isQueryMethod(MethodDefinition $method): bool
    {
        $operation = strtolower(trim($method->operation));
        $handler = is_string($method->handler) ? strtolower(trim($method->handler)) : '';
        return in_array($operation, ['list', 'count', 'export'], true)
            || in_array($handler, ['generic:list', 'generic:count', 'generic:export'], true);
    }

    /** @return string[] */
    private function obligationTypes(\TinyTickets\Model\PolicyDecisionResult $decision): array
    {
        $out = [];
        foreach ($decision->obligations as $obligation) {
            if ($obligation instanceof PolicyObligation && !in_array($obligation->type, $out, true)) {
                $out[] = $obligation->type;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function methodUi(MethodDefinition $method): array
    {
        $ui = [];
        foreach (['label', 'labelKey', 'confirmation', 'confirmationKey', 'danger', 'workspaceType'] as $key) {
            if (array_key_exists($key, $method->metadata)) {
                $ui[$key] = $method->metadata[$key];
            }
        }
        if (isset($method->metadata['ui']) && is_array($method->metadata['ui'])) {
            $ui = array_merge($ui, $method->metadata['ui']);
        }
        return $ui;
    }

    /** @return array{model:AppModelDefinition,object:ObjectDefinition}|null */
    private function findObject(string $objectType): ?array
    {
        foreach ($this->models->apps() as $model) {
            if (isset($model->objects[$objectType])) {
                return ['model' => $model, 'object' => $model->objects[$objectType]];
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $context
     * @return array{view:string,appId:?string,workspaceId:?string,workspaceType:?string,objectType:?string,objectId:?string,screen:?string,operation:?string,activeTeamId:?string,scopeType:?string,scopeId:?string,query:array<string,mixed>,input:array<string,mixed>}
     */
    private function normalizeContext(array $context): array
    {
        $string = static function (array $source, array $keys): ?string {
            foreach ($keys as $key) {
                if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                    return trim((string) $source[$key]);
                }
            }
            return null;
        };
        $objectArray = static function (array $source, array $keys, string $field) : array {
            foreach ($keys as $key) {
                if (!array_key_exists($key, $source) || $source[$key] === null || $source[$key] === '' || $source[$key] === []) {
                    continue;
                }
                $value = $source[$key];
                if (is_string($value)) {
                    try {
                        $value = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
                    } catch (Throwable) {
                        throw HttpException::validation([$field => ucfirst($field) . ' context must be valid JSON.']);
                    }
                }
                if (!is_array($value) || (array_is_list($value) && $value !== [])) {
                    throw HttpException::validation([$field => ucfirst($field) . ' context must be a JSON object.']);
                }
                return $value;
            }
            return [];
        };
        $operation = $string($context, ['operation']);
        $screen = $string($context, ['screen', 'screenId']);
        $view = strtolower($string($context, ['view']) ?? 'full');
        if (!in_array($view, ['full', 'shell'], true)) {
            throw HttpException::validation(['view' => 'Select a valid projection view.']);
        }
        return [
            'view' => $view,
            'appId' => $string($context, ['app', 'appId']),
            'workspaceId' => $string($context, ['workspace', 'workspaceId']),
            'workspaceType' => $string($context, ['workspaceType', 'workspace_type']),
            'objectType' => $string($context, ['object', 'objectType']),
            'objectId' => $string($context, ['objectId', 'object_id']),
            'screen' => $screen,
            'operation' => $operation !== null ? strtolower($operation) : null,
            'activeTeamId' => $string($context, ['activeTeamId', 'active_team_id']),
            'scopeType' => $string($context, ['scopeType', 'scope_type']),
            'scopeId' => $string($context, ['scopeId', 'scope_id']),
            'query' => $objectArray($context, ['query'], 'query'),
            'input' => $objectArray($context, ['input'], 'input'),
        ];
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    private function scopeContext(array $request): array
    {
        $out = [];
        foreach (['workspaceId', 'workspaceType', 'activeTeamId', 'scopeType', 'scopeId'] as $key) {
            if ($request[$key] !== null) {
                $out[$key] = $request[$key];
            }
        }
        return $out;
    }

    /**
     * Collect all dependency keys for the projection before computing it so
     * reverse-index cache invalidation can target affected entries.
     *
     * @param array<string,mixed> $request
     * @param array{model:AppModelDefinition,object:ObjectDefinition}|null $requested
     * @param array<string,mixed>|null $targetRow
     * @param array<int,mixed> $assignments
     * @return string[]
     */
    private function projectionDependencies(
        AuthContextDTO $ctx,
        array $request,
        ?array $requested,
        ?array $targetRow,
        EvaluationContext $baseContext,
        array $assignments,
    ): array {
        $keys = [];
        foreach ($this->baseDependencyKeys($baseContext, $request) as $key) {
            $keys[$key] = true;
        }
        if ($this->runtime->isReadOnly()) {
            $keys['environment:read_only'] = true;
        }
        foreach ($assignments as $assignment) {
            $roleId = is_object($assignment) && isset($assignment->roleId) ? (string) $assignment->roleId : (is_array($assignment) ? (string) ($assignment['roleId'] ?? '') : '');
            if ($roleId !== '') {
                $keys['role:' . $roleId] = true;
                $keys['role_pack:' . $roleId] = true;
            }
        }
        foreach ($this->models->apps() as $appId => $model) {
            if ($request['appId'] !== null && $request['appId'] !== $appId) {
                continue;
            }
            $keys['app:' . $appId] = true;
            foreach ($model->objects as $objectId => $object) {
                foreach ($object->methods as $operation => $method) {
                    $keys['method:' . $objectId . ':' . $operation] = true;
                    $keys['query:' . $objectId] = true;
                    $keys['policy:' . $method->capability] = true;
                    if ($request['objectType'] === $objectId && $request['objectId'] !== null) {
                        $keys['object:' . $objectId . ':' . $request['objectId']] = true;
                        $keys['acl:' . $objectId . ':' . $request['objectId']] = true;
                    } else {
                        $keys['acl:' . $objectId . ':*'] = true;
                    }
                    foreach ($method->dependencies as $dependency) {
                        $keys[$dependency->type . ':' . $dependency->key] = true;
                    }
                    foreach ($method->conditions as $condition) {
                        $this->collectConditionDependencyKeys($condition, $keys);
                    }
                    $slotId = $method->metadata['slot_id'] ?? $method->metadata['decision_right'] ?? $method->metadata['decisionRight'] ?? null;
                    if (is_string($slotId) && trim($slotId) !== '') {
                        $keys['role_slot:' . trim($slotId)] = true;
                    }
                }
            }
            foreach ($model->routes as $route) {
                $keys['route:' . $route->id] = true;
            }
        }
        $out = array_keys($keys);
        sort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string,true> $keys */
    private function collectConditionDependencyKeys(\TinyTickets\Model\PolicyCondition $condition, array &$keys): void
    {
        if (in_array($condition->type, ['all', 'any', 'not'], true)) {
            foreach ($condition->conditions as $child) {
                $this->collectConditionDependencyKeys($child, $keys);
            }
            return;
        }
        if ($condition->type === 'attribute' && $condition->attribute !== null) {
            $keys['attribute:' . $condition->attribute] = true;
        }
        if ($condition->type === 'relation' && $condition->relation !== null) {
            $keys['relation:' . $condition->relation] = true;
        }
    }

    /**
     * @param array<string,mixed> $request
     * @param array<int,mixed> $assignments
     */
    private function cacheKey(AuthContextDTO $ctx, array $request, EvaluationContext $baseContext, string $baseFingerprint, array $assignments): string
    {
        $modelVersions = [];
        foreach ($this->models->apps() as $appId => $model) {
            $modelVersions[$appId] = [
                $model->modelVersion,
                count($model->objects),
                count($model->routes),
                count($model->screens),
            ];
        }
        ksort($modelVersions, SORT_STRING);
        $assignmentRows = [];
        foreach ($assignments as $assignment) {
            $assignmentRows[] = is_object($assignment) && method_exists($assignment, 'toArray') ? $assignment->toArray() : (is_array($assignment) ? $assignment : []);
        }
        $payload = [
            'tenantId' => $ctx->tenant->id,
            'baseContextFingerprint' => $baseFingerprint,
            'assignments' => $assignmentRows,
            'modelVersions' => $modelVersions,
            'enabledApps' => $this->plugins->enabledIds($ctx->tenant->id),
            'request' => $request,
        ];
        return hash('sha256', (string) json_encode($this->canonicalize($payload), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @param array<int,mixed> $assignments */
    private function assignmentExpiry(array $assignments): ?int
    {
        $earliest = null;
        foreach ($assignments as $assignment) {
            $validUntil = null;
            if (is_object($assignment) && isset($assignment->validUntil) && is_string($assignment->validUntil)) {
                $validUntil = $assignment->validUntil;
            } elseif (is_array($assignment) && isset($assignment['validUntil']) && is_string($assignment['validUntil'])) {
                $validUntil = $assignment['validUntil'];
            }
            if ($validUntil === null || trim($validUntil) === '') {
                continue;
            }
            $timestamp = strtotime($validUntil);
            if ($timestamp !== false && $timestamp > 0 && ($earliest === null || $timestamp < $earliest)) {
                $earliest = $timestamp;
            }
        }
        return $earliest;
    }

    /** @param array<string,mixed> $request @return string[] */
    private function baseDependencyKeys(EvaluationContext $baseContext, array $request): array
    {
        $out = ['principal:' . $baseContext->actorId()];
        foreach (['team_ids', 'member_team_ids', 'manager_team_ids', 'managed_team_ids', 'team_subtree_ids'] as $field) {
            foreach (is_array($baseContext->teams[$field] ?? null) ? $baseContext->teams[$field] : [] as $teamId) {
                if (is_scalar($teamId) && trim((string) $teamId) !== '') {
                    $out[] = 'team:' . trim((string) $teamId);
                }
            }
        }
        if ($request['objectType'] !== null && $request['objectId'] !== null) {
            $out[] = 'object:' . $request['objectType'] . ':' . $request['objectId'];
        }
        if ($request['appId'] !== null) {
            $out[] = 'app:' . $request['appId'];
        }
        return array_values(array_unique($out));
    }

    /** @param array<string,mixed> $request @param array<string,mixed> $projection */
    private function auditResolved(AuthContextDTO $ctx, EvaluationContext $baseContext, array $request, array $projection, string $baseFingerprint, bool $cacheHit): void
    {
        if ($this->audit === null) {
            return;
        }
        $snapshot = $baseContext->auditSnapshot();
        $snapshot['fingerprint'] = $baseFingerprint;
        $snapshot['request'] = [
            'appId' => $request['appId'],
            'workspaceId' => $request['workspaceId'],
            'workspaceType' => $request['workspaceType'],
            'objectType' => $request['objectType'],
            'objectId' => $request['objectId'],
            'screen' => $request['screen'],
            'operation' => $request['operation'],
            'activeTeamId' => $request['activeTeamId'],
            'queryHash' => $request['query'] === [] ? null : hash('sha256', (string) json_encode($this->canonicalize($request['query']), JSON_UNESCAPED_SLASHES)),
            'inputHash' => $request['input'] === [] ? null : hash('sha256', (string) json_encode($this->canonicalize($request['input']), JSON_UNESCAPED_SLASHES)),
        ];
        $snapshot['projection'] = [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'etag' => $projection['etag'] ?? null,
            'cacheHit' => $cacheHit,
        ];
        $this->audit->record($ctx->tenant->id, [
            'type' => 'effective_access',
            'event' => 'effective_access.resolved',
            'appId' => $request['appId'],
            'operation' => $request['operation'] ?? 'effective_access',
            'fingerprint' => $baseFingerprint,
            'cacheHit' => $cacheHit,
            'snapshot' => $snapshot,
        ]);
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

    /** @return string[] */
    private function stringList(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $out[] = trim((string) $item);
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }
}
