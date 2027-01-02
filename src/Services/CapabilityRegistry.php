<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\CapabilityDefinition;
use TinyTickets\Support\ItsmConfig;

/**
 * Global capability catalogue for framework capability families and app-owned
 * capabilities declared by AppModels. Supports app capability aliases/composites
 * (implies) but rejects undeclared capabilities, invalid namespace/family refs
 * and implication cycles.
 */
final class CapabilityRegistry
{
    public const SCHEMA = 'tiny-tickets-capability-catalog-v1';
    public const SCHEMA_VERSION = 1;
    public const STANDARD_SCOPES = ['global', 'platform', 'all_tenants', 'tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'drawer', 'queue', 'ci', 'service', 'resource'];
    public const ACTOR_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];

    /** @var array<string,CapabilityDefinition> */
    private array $definitions = [];
    /** @var array<string,array{id:string,label:string,description:string}> */
    private array $families = [];
    /** @var array<string,string> alias => capability id */
    private array $aliases = [];
    /** @var array<string,string> capability id => source */
    private array $sources = [];
    private ?string $snapshotVersionCache = null;

    public function __construct(?ItsmConfig $config = null)
    {
        $data = [];
        if ($config !== null) {
            $data = is_array($config->get('capabilities', [])) ? $config->get('capabilities', []) : [];
        } else {
            $path = dirname(__DIR__, 2) . '/config/itsm/capabilities.json';
            if (is_file($path)) {
                $decoded = json_decode((string) file_get_contents($path), true);
                $data = is_array($decoded['capabilities'] ?? null) ? $decoded['capabilities'] : [];
            }
        }
        foreach (is_array($data['families'] ?? null) ? $data['families'] : [] as $family) {
            if (!is_array($family) || !is_string($family['id'] ?? null) || trim($family['id']) === '') {
                throw new RuntimeException('Core capability family requires an id.');
            }
            $id = trim($family['id']);
            if (isset($this->families[$id])) {
                throw new RuntimeException('Duplicate core capability family: ' . $id);
            }
            $this->families[$id] = [
                'id' => $id,
                'label' => (string) ($family['label'] ?? $id),
                'description' => (string) ($family['description'] ?? ''),
            ];
        }
        foreach (is_array($data['core'] ?? null) ? $data['core'] : [] as $raw) {
            if (!is_array($raw)) {
                throw new RuntimeException('Core capability descriptor must be an object.');
            }
            $capability = CapabilityDefinition::fromArray($raw);
            $this->registerCapability($capability, 'core');
        }
        if ($this->definitions === []) {
            throw new RuntimeException('Capability registry requires core capabilities.');
        }
    }

    public function registerCapability(CapabilityDefinition $capability, string $source = 'descriptor'): void
    {
        $this->validateSingle($capability, $source);
        $this->commitCapability($capability, $source);
    }

    public function validateModelCapabilities(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        $candidateIds = array_fill_keys(array_keys($this->definitions), true);
        foreach ($model->capabilities as $cap) {
            if (isset($candidateIds[$cap->id])) {
                throw new RuntimeException(sprintf('Duplicate capability id "%s" in %s (%s).', $cap->id, $source, $model->appId));
            }
            $candidateIds[$cap->id] = true;
            if (!$this->isNamespacedFor($cap->id, $model->appId)) {
                throw new RuntimeException(sprintf('Capability id "%s" in %s must be namespaced under app:%s:.', $cap->id, $source, $model->appId));
            }
        }
        $scopeKinds = array_fill_keys(self::STANDARD_SCOPES, true);
        foreach ($model->relations as $relation) {
            $scopeKinds[$relation->scopeKind] = true;
        }
        $aliasMap = $this->aliases;
        $ids = array_fill_keys(array_keys($this->definitions), true);
        foreach ($model->capabilities as $cap) {
            $ids[$cap->id] = true;
        }
        foreach ($model->capabilities as $cap) {
            $this->validateFields($cap, $source, $scopeKinds, $model->attributes, $model->relations);
            foreach ($cap->attributes as $attributeId) {
                if (!isset($model->attributes[$attributeId])) {
                    throw new RuntimeException(sprintf('Capability "%s" references unknown attribute "%s" in %s.', $cap->id, $attributeId, $source));
                }
            }
            foreach ($cap->relations as $relationId) {
                if (!isset($model->relations[$relationId])) {
                    throw new RuntimeException(sprintf('Capability "%s" references unknown relation "%s" in %s.', $cap->id, $relationId, $source));
                }
            }
            foreach ($cap->aliases as $alias) {
                if (isset($aliasMap[$alias]) || isset($ids[$alias]) || $alias === $cap->id) {
                    throw new RuntimeException(sprintf('Capability alias "%s" for "%s" collides with an existing capability/alias in %s.', $alias, $cap->id, $source));
                }
                $aliasMap[$alias] = $cap->id;
            }
        }
        foreach ($model->capabilities as $cap) {
            foreach ($cap->implies as $implied) {
                $target = $aliasMap[$implied] ?? $implied;
                if ($target === $cap->id) {
                    throw new RuntimeException(sprintf('Capability "%s" cannot imply itself in %s.', $cap->id, $source));
                }
                if (!isset($ids[$target])) {
                    throw new RuntimeException(sprintf('Capability "%s" implies unknown capability "%s" in %s.', $cap->id, $implied, $source));
                }
            }
        }
        $graph = [];
        foreach ($this->definitions as $id => $def) {
            $graph[$id] = array_map(static fn (string $implied): string => $aliasMap[$implied] ?? $implied, $def->implies);
        }
        foreach ($model->capabilities as $cap) {
            $graph[$cap->id] = array_map(static fn (string $implied): string => $aliasMap[$implied] ?? $implied, $cap->implies);
        }
        foreach ($model->capabilities as $cap) {
            $this->assertNoCycle($cap->id, $graph, [], $source);
        }
    }

    public function registerModelCapabilities(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        $this->validateModelCapabilities($model, $source);
        foreach ($model->capabilities as $cap) {
            // Validation above covers namespace/duplicates/aliases/implies/refs.
            $this->commitCapability($cap, $source);
        }
    }

    /** @return array<string,CapabilityDefinition> */
    public function definitions(): array
    {
        return $this->definitions;
    }

    /** @return array<string,array{id:string,label:string,description:string}> */
    public function families(): array
    {
        return $this->families;
    }

    /** @return array<string,string> */
    public function aliases(): array
    {
        return $this->aliases;
    }

    public function has(string $capabilityId): bool
    {
        $resolved = $this->resolveAlias($capabilityId);
        return isset($this->definitions[$resolved]);
    }

    public function get(string $capabilityId): ?CapabilityDefinition
    {
        return $this->definitions[$this->resolveAlias($capabilityId)] ?? null;
    }

    public function resolveAlias(string $capabilityId): string
    {
        return $this->aliases[$capabilityId] ?? $capabilityId;
    }

    /**
     * Resolve aliases and expand composite (implies) capabilities deterministically.
     *
     * @param string[] $capabilityIds
     * @return string[]
     */
    public function effectiveCapabilities(array $capabilityIds): array
    {
        $out = [];
        $visit = function (string $id) use (&$visit, &$out): void {
            $canonical = $this->resolveAlias($id);
            if (isset($out[$canonical]) || !isset($this->definitions[$canonical])) {
                return;
            }
            $out[$canonical] = true;
            foreach ($this->definitions[$canonical]->implies as $implied) {
                $visit($implied);
            }
        };
        foreach ($capabilityIds as $id) {
            if (is_string($id) && trim($id) !== '') {
                $visit(trim($id));
            }
        }
        $result = array_keys($out);
        sort($result, SORT_STRING);
        return $result;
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
        return [
            'schema' => self::SCHEMA,
            'schemaVersion' => self::SCHEMA_VERSION,
            'families' => array_values($this->families),
            'capabilities' => array_map(
                static fn (CapabilityDefinition $c, string $id): array => $c->toArray() + ['source' => $c->source],
                array_values($this->definitions),
                array_keys($this->definitions)
            ),
            'aliases' => $this->aliases,
        ];
    }

    private function validateSingle(CapabilityDefinition $capability, string $source): void
    {
        if (isset($this->definitions[$capability->id]) || isset($this->aliases[$capability->id])) {
            throw new RuntimeException(sprintf('Duplicate capability id "%s" in %s.', $capability->id, $source));
        }
        if ($capability->family !== '' && !isset($this->families[$capability->family])) {
            throw new RuntimeException(sprintf('Capability "%s" references unknown family "%s" in %s.', $capability->id, $capability->family, $source));
        }
        $scopeKinds = array_fill_keys(self::STANDARD_SCOPES, true);
        $this->validateFields($capability, $source, $scopeKinds, [], []);
        foreach ($capability->aliases as $alias) {
            if ($alias === $capability->id || isset($this->aliases[$alias]) || isset($this->definitions[$alias])) {
                throw new RuntimeException(sprintf('Capability alias "%s" for "%s" collides with an existing capability/alias in %s.', $alias, $capability->id, $source));
            }
        }
        foreach ($capability->implies as $implied) {
            if ($implied === $capability->id) {
                throw new RuntimeException(sprintf('Capability "%s" cannot imply itself in %s.', $capability->id, $source));
            }
            if (!isset($this->definitions[$implied]) && !isset($this->aliases[$implied])) {
                throw new RuntimeException(sprintf('Capability "%s" implies unknown capability "%s" in %s.', $capability->id, $implied, $source));
            }
        }
        foreach ($capability->attributes as $attributeId) {
            if (!is_string($attributeId) || trim($attributeId) === '') {
                throw new RuntimeException(sprintf('Capability "%s" has an empty attribute reference in %s.', $capability->id, $source));
            }
        }
        foreach ($capability->relations as $relationId) {
            if (!is_string($relationId) || trim($relationId) === '') {
                throw new RuntimeException(sprintf('Capability "%s" has an empty relation reference in %s.', $capability->id, $source));
            }
        }
    }

    /** @param array<string,true> $scopeKinds @param array<string,mixed> $modelAttributes @param array<string,mixed> $modelRelations */
    private function validateFields(CapabilityDefinition $capability, string $source, array $scopeKinds, array $modelAttributes, array $modelRelations): void
    {
        if (trim($capability->id) === '') {
            throw new RuntimeException('Capability id is required in ' . $source);
        }
        if ($capability->source !== 'declared' && $capability->source !== 'generated') {
            throw new RuntimeException(sprintf('Capability "%s" has invalid source "%s" in %s.', $capability->id, $capability->source, $source));
        }
        if ($capability->family !== '' && !isset($this->families[$capability->family])) {
            throw new RuntimeException(sprintf('Capability "%s" references unknown family "%s" in %s.', $capability->id, $capability->family, $source));
        }
        if ($capability->scopeKinds !== []) {
            foreach ($capability->scopeKinds as $scope) {
                if (!isset($scopeKinds[$scope])) {
                    throw new RuntimeException(sprintf('Capability "%s" references unknown scope "%s" in %s.', $capability->id, $scope, $source));
                }
            }
        }
        foreach ($capability->actorKinds as $actorKind) {
            if (!in_array($actorKind, self::ACTOR_KINDS, true)) {
                throw new RuntimeException(sprintf('Capability "%s" references unknown actor kind "%s" in %s.', $capability->id, $actorKind, $source));
            }
        }
        foreach ($capability->aliases as $alias) {
            if (preg_match('/^[A-Za-z0-9_.:-]+$/', $alias) !== 1) {
                throw new RuntimeException(sprintf('Capability "%s" has invalid alias "%s" in %s.', $capability->id, $alias, $source));
            }
        }
        foreach ($capability->attributes as $attributeId) {
            if (!is_string($attributeId) || trim($attributeId) === '') {
                throw new RuntimeException(sprintf('Capability "%s" has empty attribute reference in %s.', $capability->id, $source));
            }
            if ($modelAttributes !== [] || $modelRelations !== []) {
                if (!isset($modelAttributes[$attributeId])) {
                    throw new RuntimeException(sprintf('Capability "%s" references unknown attribute "%s" in %s.', $capability->id, $attributeId, $source));
                }
            } elseif (!str_starts_with($attributeId, 'app:') && !str_starts_with($attributeId, 'core.')) {
                throw new RuntimeException(sprintf('Capability "%s" references unknown attribute "%s" in %s.', $capability->id, $attributeId, $source));
            }
        }
        foreach ($capability->relations as $relationId) {
            if (!is_string($relationId) || trim($relationId) === '') {
                throw new RuntimeException(sprintf('Capability "%s" has empty relation reference in %s.', $capability->id, $source));
            }
            if ($modelAttributes !== [] || $modelRelations !== []) {
                if (!isset($modelRelations[$relationId])) {
                    throw new RuntimeException(sprintf('Capability "%s" references unknown relation "%s" in %s.', $capability->id, $relationId, $source));
                }
            } elseif (!str_starts_with($relationId, 'app:') && !str_starts_with($relationId, 'core.')) {
                throw new RuntimeException(sprintf('Capability "%s" references unknown relation "%s" in %s.', $capability->id, $relationId, $source));
            }
        }
    }

    private function commitCapability(CapabilityDefinition $capability, string $source): void
    {
        $this->snapshotVersionCache = null;
        $this->definitions[$capability->id] = $capability;
        $this->sources[$capability->id] = $source;
        foreach ($capability->aliases as $alias) {
            $this->aliases[$alias] = $capability->id;
        }
    }

    /** @param array<string,string[]> $graph @param array<string,true> $stack */
    private function assertNoCycle(string $id, array $graph, array $stack, string $source): void
    {
        if (isset($stack[$id])) {
            throw new RuntimeException(sprintf('Capability implication cycle detected at "%s" in %s.', $id, $source));
        }
        $stack[$id] = true;
        foreach ($graph[$id] ?? [] as $target) {
            $this->assertNoCycle($target, $graph, $stack, $source);
        }
        unset($stack[$id]);
    }

    private function isNamespacedFor(string $id, string $appId): bool
    {
        return $appId !== '' && str_starts_with($id, 'app:' . $appId . ':');
    }
}
