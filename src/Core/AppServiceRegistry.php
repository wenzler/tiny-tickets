<?php

declare(strict_types=1);

namespace TinyTickets\Core;

use RuntimeException;

/**
 * Core service registry used by app runtime providers and kernel composition.
 *
 * Services may be registered as eager values or lazy factories with explicit
 * dependencies. Resolution detects missing dependencies and cycles before
 * constructing services, so provider order is no longer an implicit contract.
 */
final class AppServiceRegistry
{
    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, callable(self): mixed> */
    private array $factories = [];

    /** @var array<string, string[]> */
    private array $dependencies = [];

    /** @var array<string, bool> */
    private array $resolving = [];

    public function register(string $id, mixed $value, array $dependencies = []): void
    {
        $id = $this->assertId($id);
        $this->instances[$id] = $value;
        $this->dependencies[$id] = array_values(array_map('strval', $dependencies));
    }

    public function factory(string $id, callable $factory, array $dependencies = []): void
    {
        $id = $this->assertId($id);
        if (isset($this->instances[$id])) {
            throw new RuntimeException('App service is already registered: ' . $id);
        }
        $this->factories[$id] = $factory;
        $this->dependencies[$id] = array_values(array_map('strval', $dependencies));
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->factories[$id]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        if (!isset($this->factories[$id])) {
            throw new RuntimeException('Unknown app service: ' . $id);
        }
        if (isset($this->resolving[$id])) {
            $chain = array_keys($this->resolving);
            $chain[] = $id;
            throw new RuntimeException('Circular app service dependency: ' . implode(' -> ', $chain));
        }
        $this->resolving[$id] = true;
        try {
            foreach ($this->dependencies[$id] ?? [] as $dependency) {
                if (!$this->has($dependency)) {
                    throw new RuntimeException('Missing app service dependency: ' . $id . ' requires ' . $dependency);
                }
                $this->get($dependency);
            }
            $value = ($this->factories[$id])($this);
            $this->instances[$id] = $value;
            unset($this->factories[$id]);
            return $value;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    /** @return string[] */
    public function ids(): array
    {
        $ids = array_unique(array_merge(array_keys($this->instances), array_keys($this->factories)));
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @return string[] */
    public function dependenciesOf(string $id): array
    {
        return $this->dependencies[$id] ?? [];
    }

    /**
     * Validate dependency declarations, missing services and cycles.
     *
     * @return string[] dependency-respecting order
     */
    public function validate(): array
    {
        $visiting = [];
        $visited = [];
        $order = [];
        $visit = function (string $id, array $chain = []) use (&$visit, &$visiting, &$visited, &$order): void {
            if (isset($visited[$id])) {
                return;
            }
            if (isset($visiting[$id])) {
                $chain[] = $id;
                throw new RuntimeException('Circular app service dependency: ' . implode(' -> ', $chain));
            }
            if (!$this->has($id)) {
                throw new RuntimeException('Unknown app service: ' . $id);
            }
            $visiting[$id] = true;
            foreach ($this->dependencies[$id] ?? [] as $dependency) {
                if (!$this->has($dependency)) {
                    throw new RuntimeException('Missing app service dependency: ' . $id . ' requires ' . $dependency);
                }
                $visit($dependency, array_merge($chain, [$id]));
            }
            unset($visiting[$id]);
            $visited[$id] = true;
            $order[] = $id;
        };
        foreach ($this->ids() as $id) {
            $visit($id);
        }
        return $order;
    }

    /** Resolve lazy factories in dependency order. */
    public function resolveAll(): void
    {
        foreach ($this->validate() as $id) {
            if (!array_key_exists($id, $this->instances)) {
                $this->get($id);
            }
        }
    }

    private function assertId(string $id): string
    {
        $id = trim($id);
        if ($id === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $id) !== 1) {
            throw new RuntimeException('Invalid app service identifier: ' . $id);
        }
        return $id;
    }
}
