<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Schema-versioned declarative application model contributed by an app runtime provider. */
final class AppModelDefinition
{
    /** @param array<string,ObjectDefinition> $objects @param array<string,RouteDefinition> $routes @param array<string,CapabilityDefinition> $capabilities @param array<string,RolePackDefinition> $rolePacks @param array<string,RoleSlotDefinition> $roleSlots @param array<string,ContextProviderDefinition> $contextProviders @param array<string,AttributeDefinition> $attributes @param array<string,RelationDefinition> $relations @param array<string,mixed> $relationResolvers @param array<string,ScreenDefinition> $screens @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $appId,
        public readonly int $schemaVersion = 1,
        public readonly string $modelVersion = '1',
        public readonly array $objects = [],
        public readonly array $routes = [],
        public readonly array $capabilities = [],
        public readonly array $rolePacks = [],
        public readonly array $roleSlots = [],
        public readonly array $contextProviders = [],
        public readonly array $attributes = [],
        public readonly array $relations = [],
        public readonly array $relationResolvers = [],
        public readonly array $screens = [],
        public readonly array $metadata = [],
    ) {
        if (trim($appId) === '' || preg_match('/^[a-z0-9_]+$/', $appId) !== 1) {
            throw new InvalidArgumentException('Invalid AppModel appId: ' . $appId);
        }
        if (trim($modelVersion) === '') {
            throw new InvalidArgumentException('AppModel ' . $appId . ' requires a modelVersion.');
        }
        if ($objects === [] && $routes === []) {
            throw new InvalidArgumentException('AppModel ' . $appId . ' must declare objects or routes.');
        }
    }

    public static function fromArray(array $data, ?string $defaultAppId = null): self
    {
        $appId = trim((string) ($data['appId'] ?? $defaultAppId ?? ''));
        $asMap = static function (mixed $raw, string $keyName = 'id'): array {
            $out = [];
            if (!is_array($raw)) {
                return $out;
            }
            foreach ($raw as $key => $value) {
                if (is_array($value) && !isset($value[$keyName]) && is_string($key)) {
                    $value[$keyName] = $key;
                }
                if (is_array($value) && isset($value[$keyName]) && is_string($value[$keyName])) {
                    $id = trim($value[$keyName]);
                    if (isset($out[$id])) {
                        throw new InvalidArgumentException('Duplicate AppModel descriptor id: ' . $id);
                    }
                    $out[$id] = $value;
                } elseif (is_string($key)) {
                    $id = trim($key);
                    if (isset($out[$id])) {
                        throw new InvalidArgumentException('Duplicate AppModel descriptor id: ' . $id);
                    }
                    $out[$id] = $value;
                }
            }
            return $out;
        };
        $objects = [];
        foreach ($asMap($data['objects'] ?? []) as $id => $raw) {
            if ($raw instanceof ObjectDefinition) {
                $objects[$raw->id] = $raw;
            } else {
                $raw = is_array($raw) ? $raw : [];
                $raw['id'] ??= $id;
                $object = ObjectDefinition::fromArray($raw);
                $objects[$object->id] = $object;
            }
        }
        $routes = [];
        foreach ($asMap($data['routes'] ?? []) as $id => $raw) {
            if ($raw instanceof RouteDefinition) {
                $routes[$raw->id] = $raw;
            } else {
                $raw = is_array($raw) ? $raw : [];
                $raw['id'] ??= $id;
                $route = RouteDefinition::fromArray($raw);
                $routes[$route->id] = $route;
            }
        }
        $capabilities = [];
        foreach (is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [] as $key => $raw) {
            if ($raw instanceof CapabilityDefinition) {
                if (isset($capabilities[$raw->id])) {
                    throw new InvalidArgumentException('Duplicate AppModel capability id: ' . $raw->id);
                }
                $capabilities[$raw->id] = $raw;
            } elseif (is_string($raw)) {
                if (isset($capabilities[$raw])) {
                    throw new InvalidArgumentException('Duplicate AppModel capability id: ' . $raw);
                }
                $capabilities[$raw] = CapabilityDefinition::fromArray(['id' => $raw, 'label' => $raw]);
            } elseif (is_array($raw)) {
                $id = trim((string) ($raw['id'] ?? (is_string($key) ? $key : '')));
                if ($id === '') {
                    continue;
                }
                if (isset($capabilities[$id])) {
                    throw new InvalidArgumentException('Duplicate AppModel capability id: ' . $id);
                }
                $raw['id'] = $id;
                $cap = CapabilityDefinition::fromArray($raw);
                $capabilities[$cap->id] = $cap;
            }
        }
        $rolePacks = [];
        foreach ($asMap($data['rolePacks'] ?? []) as $id => $raw) {
            if ($raw instanceof RolePackDefinition) {
                $rolePacks[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                $raw['id'] ??= $id;
                $pack = RolePackDefinition::fromArray($raw);
                $rolePacks[$pack->id] = $pack;
            }
        }
        $roleSlots = [];
        $rawRoleSlots = is_array($data['roleSlots'] ?? null) ? $data['roleSlots'] : [];
        foreach ($rawRoleSlots as $key => $raw) {
            if ($raw instanceof RoleSlotDefinition) {
                if (isset($roleSlots[$raw->id])) {
                    throw new InvalidArgumentException('Duplicate AppModel role slot id: ' . $raw->id);
                }
                $roleSlots[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                if (!isset($raw['id']) && !isset($raw['slotId']) && is_string($key)) {
                    $raw['id'] = $key;
                }
                $slot = RoleSlotDefinition::fromArray($raw);
                if (isset($roleSlots[$slot->id])) {
                    throw new InvalidArgumentException('Duplicate AppModel role slot id: ' . $slot->id);
                }
                $roleSlots[$slot->id] = $slot;
            }
        }
        $contextProviders = [];
        foreach ($asMap($data['contextProviders'] ?? []) as $id => $raw) {
            if ($raw instanceof ContextProviderDefinition) {
                $contextProviders[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                $raw['id'] ??= $id;
                $provider = ContextProviderDefinition::fromArray($raw);
                $contextProviders[$provider->id] = $provider;
            }
        }
        $attributes = [];
        foreach ($asMap($data['attributes'] ?? []) as $id => $raw) {
            if ($raw instanceof AttributeDefinition) {
                $attributes[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                $raw['id'] ??= $id;
                $attribute = AttributeDefinition::fromArray($raw);
                $attributes[$attribute->id] = $attribute;
            }
        }
        $relations = [];
        foreach ($asMap($data['relations'] ?? []) as $id => $raw) {
            if ($raw instanceof RelationDefinition) {
                $relations[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                $raw['id'] ??= $id;
                $relation = RelationDefinition::fromArray($raw);
                $relations[$relation->id] = $relation;
            }
        }
        $relationResolvers = [];
        foreach (is_array($data['relationResolvers'] ?? null) ? $data['relationResolvers'] : [] as $key => $raw) {
            if (is_string($raw)) {
                $relationResolvers[$raw] = ['id' => $raw];
            } elseif (is_array($raw)) {
                $rid = trim((string) ($raw['id'] ?? (is_string($key) ? $key : '')));
                if ($rid !== '') {
                    $relationResolvers[$rid] = $raw + ['id' => $rid];
                }
            }
        }
        $screens = [];
        foreach ($asMap($data['screens'] ?? []) as $id => $raw) {
            if ($raw instanceof ScreenDefinition) {
                $screens[$raw->id] = $raw;
            } elseif (is_array($raw)) {
                $raw['id'] ??= $id;
                $screen = ScreenDefinition::fromArray($raw);
                $screens[$screen->id] = $screen;
            }
        }
        return new self(
            appId: $appId,
            schemaVersion: (int) ($data['schemaVersion'] ?? 1),
            modelVersion: (string) ($data['modelVersion'] ?? $data['version'] ?? '1'),
            objects: $objects,
            routes: $routes,
            capabilities: $capabilities,
            rolePacks: $rolePacks,
            roleSlots: $roleSlots,
            contextProviders: $contextProviders,
            attributes: $attributes,
            relations: $relations,
            relationResolvers: $relationResolvers,
            screens: $screens,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<int,array<string,mixed>> all method + explicitly classified routes */
    public function routeDescriptors(): array
    {
        $out = [];
        foreach ($this->objects as $object) {
            foreach ($object->methods as $method) {
                $out[] = [
                    'id' => $object->id . ':' . $method->operation,
                    'httpMethod' => $method->httpMethod,
                    'path' => $method->path,
                    'classification' => 'method',
                    'object' => $object->id,
                    'operation' => $method->operation,
                    'handler' => $method->handler,
                ];
            }
        }
        foreach ($this->routes as $route) {
            $out[] = [
                'id' => $route->id,
                'httpMethod' => $route->httpMethod,
                'path' => $route->path,
                'classification' => $route->classification,
                'handler' => $route->handler,
            ];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'appId' => $this->appId,
            'schemaVersion' => $this->schemaVersion,
            'modelVersion' => $this->modelVersion,
            'objects' => array_map(static fn (ObjectDefinition $o): array => $o->toArray(), array_values($this->objects)),
            'routes' => array_map(static fn (RouteDefinition $r): array => $r->toArray(), array_values($this->routes)),
            'capabilities' => array_map(static fn (CapabilityDefinition $c): array => $c->toArray(), array_values($this->capabilities)),
            'rolePacks' => array_map(static fn (RolePackDefinition $p): array => $p->toArray(), array_values($this->rolePacks)),
            'roleSlots' => array_map(static fn (RoleSlotDefinition $s): array => $s->toArray(), array_values($this->roleSlots)),
            'contextProviders' => array_map(static fn (ContextProviderDefinition $p): array => $p->toArray(), array_values($this->contextProviders)),
            'attributes' => array_map(static fn (AttributeDefinition $a): array => $a->toArray(), array_values($this->attributes)),
            'relations' => array_map(static fn (RelationDefinition $r): array => $r->toArray(), array_values($this->relations)),
            'relationResolvers' => array_values($this->relationResolvers),
            'screens' => array_map(static fn (ScreenDefinition $s): array => $s->toArray(), array_values($this->screens)),
            'metadata' => $this->metadata,
        ];
    }
}
