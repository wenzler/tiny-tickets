<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\ContextProviderInterface;

/** Registry and registration validator for standard and app context providers. */
final class ContextProviderRegistry
{
    /** @var array<string,ContextProviderInterface> */
    private array $providers = [];

    public function __construct(
        private readonly AttributeRegistry $attributes,
        private readonly ?AppModelRegistry $models = null,
    ) {
    }

    public function register(ContextProviderInterface $provider): void
    {
        $id = trim($provider->id());
        if ($id === '') {
            throw new RuntimeException('Context provider id is required.');
        }
        $appId = strtolower(trim($provider->appId()));
        if ($appId === '') {
            throw new RuntimeException('Context provider appId is required: ' . $id);
        }
        if ($appId === 'core') {
            if (!str_starts_with($id, 'core:context.')) {
                throw new RuntimeException('Core context provider id must use core:context. namespace: ' . $id);
            }
        } else {
            if (preg_match('/^app:' . preg_quote($appId, '/') . ':.+$/', $id) !== 1) {
                throw new RuntimeException('App context provider id must be namespaced under app:' . $appId . ': ' . $id);
            }
        }
        if (isset($this->providers[$id])) {
            throw new RuntimeException('Duplicate context provider id: ' . $id);
        }
        $declaredAttributes = $this->uniqueList($provider->attributes());
        $declaredRelations = $this->uniqueList($provider->relations());
        foreach ($declaredAttributes as $attributeId) {
            if (!$this->attributes->has($attributeId)) {
                throw new RuntimeException('Context provider ' . $id . ' declares unknown attribute ' . $attributeId);
            }
            if ($appId !== 'core' && !str_starts_with($attributeId, 'app:' . $appId . ':')) {
                throw new RuntimeException('App context provider ' . $id . ' may only supply app:' . $appId . ': attributes.');
            }
            if ($appId === 'core' && str_starts_with($attributeId, 'app:')) {
                throw new RuntimeException('Core context provider ' . $id . ' cannot supply app attributes.');
            }
        }
        foreach ($declaredRelations as $relationId) {
            if ($appId !== 'core' && !str_starts_with($relationId, 'app:' . $appId . ':')) {
                throw new RuntimeException('App context provider ' . $id . ' may only supply app:' . $appId . ': relations.');
            }
            if ($appId === 'core' && !str_starts_with($relationId, 'core.rel.')) {
                throw new RuntimeException('Core context provider ' . $id . ' relations must use core.rel. namespace.');
            }
        }
        $definition = $this->models?->contextProviderDefinition($id);
        if ($definition !== null) {
            $expectedAttributes = $this->uniqueList($definition->attributes);
            $expectedRelations = $this->uniqueList($definition->relations);
            sort($expectedAttributes, SORT_STRING);
            sort($expectedRelations, SORT_STRING);
            $actualAttributes = $declaredAttributes;
            $actualRelations = $declaredRelations;
            sort($actualAttributes, SORT_STRING);
            sort($actualRelations, SORT_STRING);
            if ($actualAttributes !== $expectedAttributes || $actualRelations !== $expectedRelations) {
                throw new RuntimeException('Context provider ' . $id . ' declarations do not match its AppModel ContextProviderDefinition.');
            }
        }
        $this->providers[$id] = $provider;
    }

    public function has(string $id): bool
    {
        return isset($this->providers[trim($id)]);
    }

    public function get(string $id): ?ContextProviderInterface
    {
        return $this->providers[trim($id)] ?? null;
    }

    /** @return array<string,ContextProviderInterface> */
    public function all(): array
    {
        return $this->providers;
    }

    /** @return string[] */
    public function ids(): array
    {
        $ids = array_keys($this->providers);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @return string[] */
    private function uniqueList(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                $out[] = trim($value);
            }
        }
        return array_values(array_unique($out));
    }
}
