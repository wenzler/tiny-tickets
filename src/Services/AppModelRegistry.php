<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Forms\FormRegistry;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\AttributeDefinition;
use TinyTickets\Model\CapabilityDefinition;
use TinyTickets\Model\ContextProviderDefinition;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;
use TinyTickets\Model\PolicyCondition;
use TinyTickets\Model\PolicyObligation;
use TinyTickets\Model\QueryContractDefinition;
use TinyTickets\Model\RelationDefinition;
use TinyTickets\Model\RolePackDefinition;
use TinyTickets\Model\RoleSlotDefinition;
use TinyTickets\Model\RouteDefinition;
use TinyTickets\Model\ScreenDefinition;

/**
 * Validates and stores schema-versioned AppModel definitions before runtime
 * dispatch/query/UI (later redesign steps) consume them.
 *
 * No compatibility adapter: models must satisfy the single AppModel contract
 * or registration fails atomically.
 */
final class AppModelRegistry
{
    public const SCHEMA = 'tiny-tickets-app-model-v1';
    public const SCHEMA_VERSION = 1;

    private const STANDARD_SCOPES = ['global', 'platform', 'all_tenants', 'tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'drawer', 'queue', 'ci', 'service', 'resource'];
    private const ACTOR_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];
    private const STANDARD_RESOLVERS = ['teams', 'membership', 'ownership', 'sharing', 'acl', 'role_slots', 'app'];
    private const RELATION_ENDPOINTS = ['*', 'principal', 'team', 'user'];
    private const CONDITION_OPERATORS = PolicyCondition::OPERATORS;
    private const FILTER_OPERATORS = QueryContractDefinition::OPERATORS;

    /** @var array<string, AppModelDefinition> appId => model */
    private array $models = [];
    private ?string $snapshotVersionCache = null;

    /** @param callable|null $templateExists optional test/asset validator; defaults to scanning public/assets/templates */
    public function __construct(
        private readonly ?FormRegistry $forms = null,
        private readonly ?AuthorizationPolicyRegistry $policies = null,
        private readonly mixed $templateExists = null,
        private readonly ?CapabilityRegistry $capabilityRegistry = null,
        private readonly ?RolePackRegistry $rolePackRegistry = null,
        private readonly ?AttributeRegistry $attributeRegistry = null,
    ) {
        if ($templateExists !== null && !is_callable($templateExists)) {
            throw new RuntimeException('AppModelRegistry templateExists validator must be callable.');
        }
    }

    public function registerContributor(AppModelContributorInterface $contributor, ?string $appId = null): void
    {
        $descriptor = $contributor->appModel();
        $source = get_class($contributor);
        $this->registerDescriptor($descriptor, $source, $appId);
    }

    /** @param AppModelDefinition|array<string,mixed> $descriptor */
    public function registerDescriptor(AppModelDefinition|array $descriptor, string $source = 'descriptor', ?string $defaultAppId = null): void
    {
        $model = $descriptor instanceof AppModelDefinition ? $descriptor : AppModelDefinition::fromArray($descriptor, $defaultAppId);
        if (isset($this->models[$model->appId])) {
            throw new RuntimeException(sprintf('AppModel for app "%s" is already registered (source %s).', $model->appId, $source));
        }
        $all = $this->models;
        $all[$model->appId] = $model;
        $this->validateModels($all, $model, $source);
        $this->capabilityRegistry?->validateModelCapabilities($model, $source);
        $this->rolePackRegistry?->validateModelRolePacks($model, $source);
        $this->attributeRegistry?->validateModelAttributes($model, $source);
        $this->models[$model->appId] = $model;
        $this->capabilityRegistry?->registerModelCapabilities($model, $source);
        $this->rolePackRegistry?->registerModelRolePacks($model, $source);
        $this->attributeRegistry?->registerModelAttributes($model, $source);
        $this->snapshotVersionCache = null;
    }

    public function validate(): void
    {
        if ($this->models !== []) {
            $this->validateModels($this->models, null, 'registry');
        }
    }

    public function has(string $appId): bool
    {
        return isset($this->models[$appId]);
    }

    public function get(string $appId): ?AppModelDefinition
    {
        return $this->models[$appId] ?? null;
    }

    /** @return array<string,AppModelDefinition> */
    public function apps(): array
    {
        return $this->models;
    }

    /** @return array<int,array<string,mixed>> all routes with classification coverage */
    public function routeCoverage(): array
    {
        $routes = [];
        foreach ($this->models as $model) {
            foreach ($model->routeDescriptors() as $route) {
                $route['appId'] = $model->appId;
                $routes[] = $route;
            }
        }
        return $routes;
    }

    /** @return array<string,CapabilityDefinition> */
    public function capabilities(): array
    {
        $out = [];
        foreach ($this->models as $model) {
            foreach ($model->capabilities as $id => $capability) {
                $out[$id] = $capability;
            }
        }
        return $out;
    }

    /** @return array<string,RoleSlotDefinition> */
    public function roleSlots(): array
    {
        $out = [];
        foreach ($this->models as $model) {
            foreach ($model->roleSlots as $id => $slot) {
                $out[$id] = $slot;
            }
        }
        return $out;
    }

    /** @return array<string,ContextProviderDefinition> */
    public function contextProviderDefinitions(): array
    {
        $out = [];
        foreach ($this->models as $model) {
            foreach ($model->contextProviders as $id => $provider) {
                $out[$id] = $provider;
            }
        }
        return $out;
    }

    public function contextProviderDefinition(string $id): ?ContextProviderDefinition
    {
        return $this->contextProviderDefinitions()[trim($id)] ?? null;
    }

    /** @return array<string,RelationDefinition> */
    public function relations(): array
    {
        $out = [];
        foreach ($this->models as $model) {
            foreach ($model->relations as $id => $relation) {
                $out[$id] = $relation;
            }
        }
        return $out;
    }

    public function snapshotVersion(): string
    {
        if ($this->snapshotVersionCache !== null) {
            return $this->snapshotVersionCache;
        }
        return $this->snapshotVersionCache = hash('sha256', (string) json_encode($this->catalogMetadata(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function catalogMetadata(): array
    {
        $apps = [];
        foreach ($this->models as $model) {
            $apps[$model->appId] = [
                'schemaVersion' => $model->schemaVersion,
                'modelVersion' => $model->modelVersion,
                'objects' => array_keys($model->objects),
                'routes' => $model->routeDescriptors(),
                'capabilities' => array_keys($model->capabilities),
                'rolePacks' => array_keys($model->rolePacks),
                'attributeCount' => count($model->attributes),
                'relationCount' => count($model->relations),
                'contextProviderCount' => count($model->contextProviders),
                'screenCount' => count($model->screens),
            ];
        }
        return [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'apps' => $apps,
        ];
    }

    /** @param array<string,AppModelDefinition> $allModels */
    private function validateModels(array $allModels, ?AppModelDefinition $candidate, string $source): void
    {
        $objects = [];
        $routes = [];
        $routeIds = [];
        // Registries commit app-model contributions at registration time; remove
        // those entries here so full validation checks base-vs-model and
        // model-vs-model collisions without treating a model as duplicating itself.
        $contributedCapabilityIds = [];
        $contributedAttributeIds = [];
        foreach ($allModels as $model) {
            foreach ($model->capabilities as $capability) {
                $contributedCapabilityIds[$capability->id] = true;
            }
            foreach ($model->attributes as $attribute) {
                $contributedAttributeIds[$attribute->id] = true;
            }
        }
        $capabilities = array_diff_key($this->capabilityRegistry?->definitions() ?? [], $contributedCapabilityIds);
        $capabilityAliases = array_filter(
            $this->capabilityRegistry?->aliases() ?? [],
            static fn (string $target): bool => !isset($contributedCapabilityIds[$target])
        );
        $attributes = array_diff_key($this->attributeRegistry?->definitions() ?? [], $contributedAttributeIds);
        $relations = [];
        $resolvers = [];
        $roleIds = [];
        $rolePacks = [];
        $slots = [];
        $providers = [];
        $screens = [];
        $scopes = array_fill_keys(self::STANDARD_SCOPES, true);
        $standardResolvers = array_fill_keys(self::STANDARD_RESOLVERS, true);

        // First pass: collect all IDs for cross-reference validation (atomic: no state changed yet).
        foreach ($allModels as $model) {
            $where = $model === $candidate ? $source : 'app:' . $model->appId;
            if ($model->schemaVersion !== self::SCHEMA_VERSION) {
                $this->fail($where, 'unsupported AppModel schemaVersion ' . $model->schemaVersion);
            }
            if (trim($model->modelVersion) === '') {
                $this->fail($where, 'modelVersion is required');
            }
            if ($model->objects === [] && $model->routes === []) {
                $this->fail($where, 'model must declare objects or routes');
            }
            foreach ($model->relationResolvers as $rid => $raw) {
                $rid = trim((string) $rid);
                if ($rid === '') {
                    $this->fail($where, 'relation resolver id is empty');
                }
                if (!isset($standardResolvers[$rid]) && !$this->isNamespaced($rid, $model->appId) && preg_match('/^[A-Za-z0-9_.:-]+$/', $rid) !== 1) {
                    $this->fail($where, 'invalid relation resolver id ' . $rid);
                }
                if (isset($resolvers[$rid]) && $resolvers[$rid] !== $model->appId) {
                    $this->fail($where, 'duplicate relation resolver ' . $rid);
                }
                $resolvers[$rid] = $model->appId;
            }
            foreach ($model->objects as $object) {
                if (isset($objects[$object->id])) {
                    $this->fail($where, 'duplicate object id ' . $object->id);
                }
                if (!$this->isNamespaced($object->id, $model->appId)) {
                    $this->fail($where, 'object id ' . $object->id . ' must be namespaced under app:' . $model->appId . ':');
                }
                $objects[$object->id] = $model->appId;
                if (!isset($object->fields['id'])) {
                    $this->fail($where, 'object ' . $object->id . ' must declare an id field');
                }
                foreach ($object->ownershipFields as $field) {
                    if (!isset($object->fields[$field])) {
                        $this->fail($where, 'object ' . $object->id . ' declares undeclared ownership field ' . $field);
                    }
                }
                if ($object->storage !== null && preg_match('/^[a-z0-9][a-z0-9_.-]{0,80}\.json$/', $object->storage) !== 1) {
                    $this->fail($where, 'object ' . $object->id . ' declares invalid storage document ' . $object->storage);
                }
                foreach ($object->fields as $field) {
                    if ($field->source === 'relation' && $field->relation !== null && !isset($model->relations[$field->relation])) {
                        // Relations may be collected below; rechecked after collection.
                    }
                }
                foreach ($object->methods as $method) {
                    $key = $method->httpMethod . ' ' . $method->path;
                    if (isset($routes[$key])) {
                        $this->fail($where, 'duplicate route ' . $key . ' (' . $object->id . '.' . $method->operation . ' and ' . $routes[$key] . ')');
                    }
                    $routes[$key] = $object->id . ':' . $method->operation;
                    $rid = $object->id . ':' . $method->operation;
                    if (isset($routeIds[$rid])) {
                        $this->fail($where, 'duplicate method route id ' . $rid);
                    }
                    $routeIds[$rid] = true;
                }
            }
            foreach ($model->routes as $route) {
                $key = $route->httpMethod . ' ' . $route->path;
                if (isset($routes[$key])) {
                    $this->fail($where, 'duplicate route ' . $key . ' (' . $route->id . ' and ' . $routes[$key] . ')');
                }
                $routes[$key] = $route->id;
                if (isset($routeIds[$route->id])) {
                    $this->fail($where, 'duplicate route id ' . $route->id);
                }
                $routeIds[$route->id] = true;
                if (!$this->isNamespaced($route->id, $model->appId)) {
                    $this->fail($where, 'route id ' . $route->id . ' must be namespaced under app:' . $model->appId . ':');
                }
            }
            foreach ($model->capabilities as $cap) {
                if (isset($capabilities[$cap->id])) {
                    $this->fail($where, 'duplicate capability id ' . $cap->id);
                }
                if (!$this->isNamespaced($cap->id, $model->appId)) {
                    $this->fail($where, 'capability id ' . $cap->id . ' must be namespaced under app:' . $model->appId . ':');
                }
                $capabilities[$cap->id] = $cap;
            }
            foreach ($model->attributes as $attribute) {
                if (isset($attributes[$attribute->id])) {
                    $this->fail($where, 'duplicate attribute id ' . $attribute->id);
                }
                $attributeOk = $model->appId === 'core'
                    ? str_starts_with($attribute->id, 'core.attr.')
                    : $this->isNamespaced($attribute->id, $model->appId);
                if (!$attributeOk) {
                    $this->fail($where, 'attribute id ' . $attribute->id . ' must be namespaced under ' . ($model->appId === 'core' ? 'core.attr.' : 'app:' . $model->appId . ':'));
                }
                $attributes[$attribute->id] = $attribute;
            }
            foreach ($model->relations as $relation) {
                if (isset($relations[$relation->id])) {
                    $this->fail($where, 'duplicate relation id ' . $relation->id);
                }
                $relationOk = $model->appId === 'core'
                    ? str_starts_with($relation->id, 'core.rel.')
                    : $this->isNamespaced($relation->id, $model->appId);
                if (!$relationOk) {
                    $this->fail($where, 'relation id ' . $relation->id . ' must be namespaced under ' . ($model->appId === 'core' ? 'core.rel.' : 'app:' . $model->appId . ':'));
                }
                $relations[$relation->id] = $relation;
                $scopes[$relation->scopeKind] = true;
            }
            foreach ($model->rolePacks as $pack) {
                if (isset($rolePacks[$pack->id])) {
                    $this->fail($where, 'duplicate role pack id ' . $pack->id);
                }
                if (!$this->isNamespaced($pack->id, $model->appId)) {
                    $this->fail($where, 'role pack id ' . $pack->id . ' must be namespaced under app:' . $model->appId . ':');
                }
                if (trim($pack->version) === '') {
                    $this->fail($where, 'role pack ' . $pack->id . ' requires a version');
                }
                $rolePacks[$pack->id] = $pack;
                foreach ($pack->roles as $role) {
                    if (isset($roleIds[$role->id])) {
                        $this->fail($where, 'duplicate role id ' . $role->id);
                    }
                    if (!$this->isNamespaced($role->id, $model->appId)) {
                        $this->fail($where, 'role id ' . $role->id . ' must be namespaced under app:' . $model->appId . ':');
                    }
                    $roleIds[$role->id] = true;
                }
            }
            foreach ($model->roleSlots as $slot) {
                if (isset($slots[$slot->id])) {
                    $this->fail($where, 'duplicate role slot id ' . $slot->id);
                }
                if (!$this->isNamespaced($slot->id, $model->appId)) {
                    $this->fail($where, 'role slot id ' . $slot->id . ' must be namespaced under app:' . $model->appId . ':');
                }
                $slots[$slot->id] = $slot;
            }
            foreach ($model->capabilities as $cap) {
                if ($cap->family !== '' && !isset($this->capabilityRegistry?->families()[$cap->family])) {
                    // App capabilities may use core families only; unknown family is invalid.
                    if ($this->capabilityRegistry !== null) {
                        $this->fail($where, 'capability ' . $cap->id . ' references unknown family ' . $cap->family);
                    }
                }
                foreach ($cap->aliases as $alias) {
                    $alias = trim((string) $alias);
                    if ($alias === '' || $alias === $cap->id || isset($capabilities[$alias]) || isset($capabilityAliases[$alias])) {
                        $this->fail($where, 'capability alias ' . $alias . ' for ' . $cap->id . ' collides with an existing id/alias');
                    }
                    $capabilityAliases[$alias] = $cap->id;
                }
            }
            foreach ($model->capabilities as $cap) {
                foreach ($cap->implies as $implied) {
                    $target = $capabilityAliases[$implied] ?? $implied;
                    if ($target === $cap->id) {
                        $this->fail($where, 'capability ' . $cap->id . ' cannot imply itself');
                    }
                    if (!isset($capabilities[$target])) {
                        $this->fail($where, 'capability ' . $cap->id . ' implies unknown capability ' . $implied);
                    }
                }
                foreach ($cap->attributes as $attributeId) {
                    if (!isset($model->attributes[$attributeId])) {
                        $this->fail($where, 'capability ' . $cap->id . ' references unknown attribute ' . $attributeId);
                    }
                }
                foreach ($cap->relations as $relationId) {
                    if (!isset($model->relations[$relationId])) {
                        $this->fail($where, 'capability ' . $cap->id . ' references unknown relation ' . $relationId);
                    }
                }
            }
            foreach ($model->capabilities as $cap) {
                $this->assertCapabilityAcyclic($cap->id, $capabilities, $capabilityAliases, [], $where);
            }
            foreach ($model->contextProviders as $provider) {
                if (isset($providers[$provider->id])) {
                    $this->fail($where, 'duplicate context provider id ' . $provider->id);
                }
                $providerOk = $model->appId === 'core'
                    ? str_starts_with($provider->id, 'core:context.')
                    : $this->isNamespaced($provider->id, $model->appId);
                if (!$providerOk) {
                    $this->fail($where, 'context provider id ' . $provider->id . ' must be namespaced under ' . ($model->appId === 'core' ? 'core:context.' : 'app:' . $model->appId . ':'));
                }
                $providers[$provider->id] = $provider;
            }
            foreach ($model->screens as $screen) {
                if (isset($screens[$screen->id])) {
                    $this->fail($where, 'duplicate screen id ' . $screen->id);
                }
                if (!$this->isNamespaced($screen->id, $model->appId)) {
                    $this->fail($where, 'screen id ' . $screen->id . ' must be namespaced under app:' . $model->appId . ':');
                }
                $screens[$screen->id] = $screen;
            }
        }

        // Second pass: validate internal references and tree/method/query/condition contracts.
        foreach ($allModels as $model) {
            $where = $model === $candidate ? $source : 'app:' . $model->appId;
            $this->validateObjectTrees($model, $where);
            foreach ($model->objects as $object) {
                foreach ($object->fields as $field) {
                    if ($field->source === 'relation') {
                        if ($field->relation === null || !isset($relations[$field->relation])) {
                            $this->fail($where, 'object ' . $object->id . ' field ' . $field->name . ' references unknown relation ' . (string) $field->relation);
                        }
                    }
                }
                foreach ($object->forms as $kind => $form) {
                    if ($this->forms !== null && !$this->forms->has($form)) {
                        $this->fail($where, 'object ' . $object->id . ' form "' . $form . '" (' . $kind . ') is not registered');
                    }
                }
                foreach ($object->methods as $method) {
                    $this->validateMethod($model, $object, $method, $where, $capabilities, $capabilityAliases, $attributes, $relations, $scopes, $roleIds);
                }
            }
            foreach ($model->attributes as $attribute) {
                if ($attribute->object !== null && !isset($objects[$attribute->object])) {
                    $this->fail($where, 'attribute ' . $attribute->id . ' references unknown object ' . $attribute->object);
                }
                if ($attribute->source === 'relation') {
                    if ($attribute->relation === null || !isset($relations[$attribute->relation])) {
                        $this->fail($where, 'attribute ' . $attribute->id . ' references unknown relation ' . (string) $attribute->relation);
                    }
                }
                if ($attribute->type === 'enum' && $attribute->enum === []) {
                    $this->fail($where, 'enum attribute ' . $attribute->id . ' requires enum values');
                }
            }
            foreach ($model->relations as $relation) {
                foreach (['fromType' => $relation->fromType, 'toType' => $relation->toType] as $end => $type) {
                    if (!in_array($type, self::RELATION_ENDPOINTS, true) && !isset($objects[$type])) {
                        $this->fail($where, 'relation ' . $relation->id . ' ' . $end . ' references unknown object ' . $type);
                    }
                }
                if (!isset($standardResolvers[$relation->resolver]) && !isset($resolvers[$relation->resolver])) {
                    $this->fail($where, 'relation ' . $relation->id . ' references unregistered resolver ' . $relation->resolver);
                }
            }
            foreach ($model->contextProviders as $provider) {
                foreach ($provider->attributes as $attributeId) {
                    if (!isset($attributes[$attributeId])) {
                        $this->fail($where, 'context provider ' . $provider->id . ' references unknown attribute ' . $attributeId);
                    }
                }
                foreach ($provider->relations as $relationId) {
                    if (!isset($relations[$relationId])) {
                        $this->fail($where, 'context provider ' . $provider->id . ' references unknown relation ' . $relationId);
                    }
                }
            }
            foreach ($model->capabilities as $capability) {
                if (($capability->object === null) !== ($capability->operation === null)) {
                    $this->fail($where, 'capability ' . $capability->id . ' must declare both object and operation or neither');
                }
                if ($capability->object !== null && !isset($objects[$capability->object])) {
                    $this->fail($where, 'capability ' . $capability->id . ' references unknown object ' . $capability->object);
                }
                if ($capability->object !== null && $capability->operation !== null) {
                    $obj = $this->findObject($allModels, $capability->object);
                    if ($obj === null || !isset($obj->methods[$capability->operation])) {
                        $this->fail($where, 'capability ' . $capability->id . ' references unknown method ' . $capability->object . '.' . $capability->operation);
                    }
                }
                foreach ($capability->scopeKinds as $scope) {
                    if (!isset($scopes[$scope])) {
                        $this->fail($where, 'capability ' . $capability->id . ' references unknown scope ' . $scope);
                    }
                }
                foreach ($capability->actorKinds as $actorKind) {
                    if (!in_array($actorKind, self::ACTOR_KINDS, true)) {
                        $this->fail($where, 'capability ' . $capability->id . ' references unknown actor kind ' . $actorKind);
                    }
                }
            }
            foreach ($model->rolePacks as $pack) {
                foreach ($pack->roles as $role) {
                    foreach ($role->capabilities as $capabilityId) {
                        if (!isset($capabilities[$capabilityId]) && !isset($capabilityAliases[$capabilityId])) {
                            $this->fail($where, 'role ' . $role->id . ' references unknown capability ' . $capabilityId);
                        }
                    }
                    foreach ($role->allowedScopes as $scope) {
                        if (!isset($scopes[$scope])) {
                            $this->fail($where, 'role ' . $role->id . ' references unknown scope ' . $scope);
                        }
                    }
                    foreach ($role->allowedActorKinds as $actorKind) {
                        if (!in_array($actorKind, self::ACTOR_KINDS, true)) {
                            $this->fail($where, 'role ' . $role->id . ' references unknown actor kind ' . $actorKind);
                        }
                    }
                    foreach ($role->objectHints as $key => $hint) {
                        if (is_string($hint) && str_starts_with($hint, 'app:') && !isset($objects[$hint])) {
                            $this->fail($where, 'role ' . $role->id . ' object hint ' . $key . ' references unknown object ' . $hint);
                        }
                    }
                }
            }
            foreach ($model->roleSlots as $slot) {
                if (!isset($objects[$slot->objectType])) {
                    $this->fail($where, 'role slot ' . $slot->id . ' references unknown object ' . $slot->objectType);
                }
                foreach ($slot->allowedPrincipalKinds as $actorKind) {
                    if (!in_array($actorKind, self::ACTOR_KINDS, true)) {
                        $this->fail($where, 'role slot ' . $slot->id . ' references unknown actor kind ' . $actorKind);
                    }
                }
                foreach ($slot->incompatibleWith as $other) {
                    if (!isset($roleIds[$other]) && !isset($slots[$other])) {
                        $this->fail($where, 'role slot ' . $slot->id . ' incompatibleWith references unknown role/slot ' . $other);
                    }
                }
                foreach ($slot->decisionRights as $capabilityId) {
                    if (!isset($capabilities[$capabilityId]) && !isset($capabilityAliases[$capabilityId])) {
                        $this->fail($where, 'role slot ' . $slot->id . ' decisionRight references unknown capability ' . $capabilityId);
                    }
                }
                foreach ($slot->eligibility as $condition) {
                    $this->validateCondition($condition, $slot->id, $where, $attributes, $relations, 'role slot');
                }
                if ($slot->workspaceScope !== null && preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $slot->workspaceScope) !== 1) {
                    $this->fail($where, 'role slot ' . $slot->id . ' workspaceScope is invalid');
                }
            }
            foreach ($model->screens as $screen) {
                if (!isset($objects[$screen->object])) {
                    $this->fail($where, 'screen ' . $screen->id . ' references unknown object ' . $screen->object);
                }
                if ($screen->form !== null && $this->forms !== null && !$this->forms->has($screen->form)) {
                    $this->fail($where, 'screen ' . $screen->id . ' references unknown form ' . $screen->form);
                }
                if ($screen->template !== null && !$this->templateExists($screen->template)) {
                    $this->fail($where, 'screen ' . $screen->id . ' references unknown template ' . $screen->template);
                }
                $slotIds = [];
                foreach ($screen->slots as $slot) {
                    if (isset($slotIds[$slot->id])) {
                        $this->fail($where, 'screen ' . $screen->id . ' has duplicate slot ' . $slot->id);
                    }
                    $slotIds[$slot->id] = true;
                }
            }
            foreach ($model->routes as $route) {
                if (!in_array($route->classification, RouteDefinition::CLASSIFICATIONS, true)) {
                    $this->fail($where, 'route ' . $route->id . ' has invalid classification');
                }
            }
        }
    }

    private function validateObjectTrees(AppModelDefinition $model, string $where): void
    {
        foreach ($model->objects as $object) {
            if ($object->parent !== null) {
                if (!isset($model->objects[$object->parent])) {
                    $this->fail($where, 'object ' . $object->id . ' references missing parent ' . $object->parent);
                }
                if ($object->parent === $object->id) {
                    $this->fail($where, 'object ' . $object->id . ' cannot be its own parent');
                }
                $seen = [$object->id => true];
                $cursor = $object->parent;
                while ($cursor !== null) {
                    if (isset($seen[$cursor])) {
                        $this->fail($where, 'object tree cycle detected at ' . $cursor);
                    }
                    $seen[$cursor] = true;
                    $cursor = $model->objects[$cursor]->parent ?? null;
                }
            }
            foreach ($object->children as $childId) {
                if (!isset($model->objects[$childId])) {
                    $this->fail($where, 'object ' . $object->id . ' references missing child ' . $childId);
                }
                if ($model->objects[$childId]->parent !== $object->id) {
                    $this->fail($where, 'object ' . $object->id . ' child ' . $childId . ' does not declare parent ' . $object->id);
                }
            }
        }
    }

    /**
     * @param array<string,CapabilityDefinition> $capabilities
     * @param array<string,string> $capabilityAliases
     * @param array<string,AttributeDefinition> $attributes
     * @param array<string,RelationDefinition> $relations
     * @param array<string,true> $scopes
     * @param array<string,true> $roleIds
     */
    private function validateMethod(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, string $where, array $capabilities, array $capabilityAliases, array $attributes, array $relations, array $scopes, array $roleIds): void
    {
        $label = $object->id . '.' . $method->operation;
        if (!isset($capabilities[$method->capability]) && !isset($capabilityAliases[$method->capability])) {
            $this->fail($where, 'method ' . $label . ' references unknown capability ' . $method->capability);
        }
        if ($method->scopeKinds === []) {
            $this->fail($where, 'method ' . $label . ' requires at least one scopeKind');
        }
        foreach ($method->scopeKinds as $scope) {
            if (!isset($scopes[$scope])) {
                $this->fail($where, 'method ' . $label . ' references unknown scope ' . $scope);
            }
        }
        foreach ($method->ownershipFields as $field) {
            if (!isset($object->fields[$field]) || !in_array($field, $object->ownershipFields, true)) {
                $this->fail($where, 'method ' . $label . ' references undeclared ownership field ' . $field);
            }
        }
        if ($method->operation === 'list' && $method->query === null) {
            $this->fail($where, 'list method ' . $label . ' requires a query contract');
        }
        if ($method->query !== null) {
            $this->validateQueryContract($object, $method, $where, $relations, $scopes);
        }
        if (isset($method->input['form']) && $method->input['form'] !== null) {
            $form = (string) $method->input['form'];
            if ($form === '' || ($this->forms !== null && !$this->forms->has($form))) {
                $this->fail($where, 'method ' . $label . ' references unknown form ' . $form);
            }
        }
        foreach ($method->input['fields'] ?? [] as $field) {
            if (!is_string($field) || !isset($object->fields[$field])) {
                $this->fail($where, 'method ' . $label . ' input references undeclared field ' . (string) $field);
            }
        }
        foreach (array_merge(is_array($method->output['fields'] ?? null) ? $method->output['fields'] : [], is_array($method->output['redact'] ?? null) ? $method->output['redact'] : []) as $field) {
            if (!is_string($field) || !isset($object->fields[$field])) {
                $this->fail($where, 'method ' . $label . ' output references undeclared field ' . (string) $field);
            }
        }
        foreach ($method->conditions as $condition) {
            $this->validateCondition($condition, $label, $where, $attributes, $relations);
        }
        foreach ($method->obligations as $obligation) {
            foreach ($obligation->fields as $field) {
                if (!isset($object->fields[$field])) {
                    $this->fail($where, 'method ' . $label . ' obligation references undeclared field ' . $field);
                }
            }
            foreach ($obligation->roles as $roleId) {
                if (!isset($roleIds[$roleId])) {
                    $this->fail($where, 'method ' . $label . ' obligation references unknown role ' . $roleId);
                }
            }
            foreach ($obligation->actorKinds as $actorKind) {
                if (!in_array($actorKind, self::ACTOR_KINDS, true)) {
                    $this->fail($where, 'method ' . $label . ' obligation references unknown actor kind ' . $actorKind);
                }
            }
        }
        foreach ($method->dependencies as $dependency) {
            if (!$dependency instanceof DependencyDefinition || trim($dependency->key) === '') {
                $this->fail($where, 'method ' . $label . ' has invalid dependency declaration');
            }
        }
        if ($method->policy !== null) {
            $policyObject = trim((string) ($method->policy['objectType'] ?? ''));
            $policyOperation = trim((string) ($method->policy['operation'] ?? ''));
            if ($policyObject === '' || $policyOperation === '') {
                $this->fail($where, 'method ' . $label . ' policy reference requires objectType and operation');
            }
            if ($this->policies !== null && !$this->policies->hasOperation($policyObject, $policyOperation)) {
                $this->fail($where, 'method ' . $label . ' references unknown policy operation ' . $policyObject . '.' . $policyOperation);
            }
        }
        if ($method->action !== null) {
            $placement = $method->action['placement'] ?? 'detail';
            if (!in_array($placement, MethodDefinition::PLACEMENTS, true)) {
                $this->fail($where, 'method ' . $label . ' has invalid action placement ' . (string) $placement);
            }
        }
    }

    /** @param array<string,RelationDefinition> $relations @param array<string,true> $scopes */
    private function validateQueryContract(ObjectDefinition $object, MethodDefinition $method, string $where, array $relations, array $scopes): void
    {
        $query = $method->query;
        if ($query === null) {
            return;
        }
        $label = $object->id . '.' . $method->operation;
        foreach ($query->filters as $name => $filter) {
            $field = $filter['field'];
            if (!isset($object->fields[$field])) {
                $this->fail($where, 'method ' . $label . ' query filter ' . $name . ' references undeclared field ' . $field);
            }
            if ($filter['operators'] === []) {
                $this->fail($where, 'method ' . $label . ' query filter ' . $name . ' requires operators');
            }
            foreach ($filter['operators'] as $op) {
                if (!in_array($op, self::FILTER_OPERATORS, true)) {
                    $this->fail($where, 'method ' . $label . ' query filter ' . $name . ' uses invalid operator ' . $op);
                }
            }
        }
        foreach (['search' => $query->search, 'sorts' => $query->sorts] as $key => $fields) {
            foreach ($fields as $field) {
                if (!isset($object->fields[$field])) {
                    $this->fail($where, 'method ' . $label . ' query ' . $key . ' references undeclared field ' . $field);
                }
            }
        }
        if ($query->defaultSort !== null && !isset($object->fields[$query->defaultSort])) {
            $this->fail($where, 'method ' . $label . ' query defaultSort references undeclared field ' . $query->defaultSort);
        }
        foreach ($query->expands as $expand) {
            if (!isset($object->fields[$expand]) && !isset($relations[$expand])) {
                $this->fail($where, 'method ' . $label . ' query expand references unknown field/relation ' . $expand);
            }
        }
        foreach ($query->scopeKinds as $scope) {
            if (!isset($scopes[$scope])) {
                $this->fail($where, 'method ' . $label . ' query references unknown scope ' . $scope);
            }
        }
    }

    /** @param array<string,AttributeDefinition> $attributes @param array<string,RelationDefinition> $relations */
    private function validateCondition(PolicyCondition $condition, string $label, string $where, array $attributes, array $relations, string $kind = 'method'): void
    {
        if (in_array($condition->type, ['all', 'any', 'not'], true)) {
            if ($condition->conditions === []) {
                $this->fail($where, $kind . ' ' . $label . ' condition group ' . $condition->type . ' is empty');
            }
            if ($condition->type === 'not' && count($condition->conditions) !== 1) {
                $this->fail($where, $kind . ' ' . $label . ' not condition requires exactly one child');
            }
            foreach ($condition->conditions as $child) {
                $this->validateCondition($child, $label, $where, $attributes, $relations, $kind);
            }
            return;
        }
        if ($condition->type === 'attribute') {
            if ($condition->attribute === null || !isset($attributes[$condition->attribute])) {
                $this->fail($where, $kind . ' ' . $label . ' condition references unknown attribute ' . (string) $condition->attribute);
            }
            if ($condition->operator === null || !in_array($condition->operator, self::CONDITION_OPERATORS, true)) {
                $this->fail($where, $kind . ' ' . $label . ' condition uses invalid operator ' . (string) $condition->operator);
            }
            return;
        }
        if ($condition->relation === null || (!isset($relations[$condition->relation]) && !str_starts_with($condition->relation, 'core.rel.'))) {
            $this->fail($where, $kind . ' ' . $label . ' condition references unknown relation ' . (string) $condition->relation);
        }
        if ($condition->operator === null || !in_array($condition->operator, self::CONDITION_OPERATORS, true)) {
            $this->fail($where, $kind . ' ' . $label . ' condition uses invalid operator ' . (string) $condition->operator);
        }
    }

    /** @param array<string,CapabilityDefinition> $capabilities @param array<string,string> $aliases @param array<string,true> $stack */
    private function assertCapabilityAcyclic(string $id, array $capabilities, array $aliases, array $stack, string $where): void
    {
        if (isset($stack[$id])) {
            $this->fail($where, 'capability implication cycle detected at ' . $id);
        }
        $stack[$id] = true;
        foreach ($capabilities[$id]->implies ?? [] as $implied) {
            $target = $aliases[$implied] ?? $implied;
            if (isset($capabilities[$target])) {
                $this->assertCapabilityAcyclic($target, $capabilities, $aliases, $stack, $where);
            }
        }
    }

    /** @param array<string,AppModelDefinition> $models */
    private function findObject(array $models, string $id): ?ObjectDefinition
    {
        foreach ($models as $model) {
            if (isset($model->objects[$id])) {
                return $model->objects[$id];
            }
        }
        return null;
    }

    private function isNamespaced(string $id, string $appId): bool
    {
        return str_starts_with($id, 'app:' . $appId . ':')
            && preg_match('/^app:[a-z0-9_]+:[A-Za-z0-9_.-]+$/', $id) === 1;
    }

    private function templateExists(string $template): bool
    {
        $template = trim($template);
        if ($template === '') {
            return false;
        }
        if (is_callable($this->templateExists)) {
            return (bool) ($this->templateExists)($template);
        }
        $root = dirname(__DIR__, 2);
        foreach (glob($root . '/public/assets/templates/*.html') ?: [] as $file) {
            $html = (string) file_get_contents($file);
            if (preg_match('/<template\b[^>]*\bid=["\']' . preg_quote($template, '/') . '["\']/', $html) === 1) {
                return true;
            }
        }
        foreach (glob($root . '/public/assets/pages/*.json') ?: [] as $file) {
            if (basename($file, '.json') === $template || 'page:' . basename($file, '.json') === $template) {
                return true;
            }
        }
        return false;
    }

    private function fail(string $where, string $message): never
    {
        throw new RuntimeException(sprintf('AppModel validation failed [%s]: %s', $where, $message));
    }
}
