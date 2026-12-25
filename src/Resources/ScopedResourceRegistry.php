<?php

declare(strict_types=1);

namespace TinyTickets\Resources;

use RuntimeException;

/** Registry of declarative scoped resource definitions. */
final class ScopedResourceRegistry
{
    /** @var array<string, ScopedResourceDefinition> */
    private array $resources = [];

    /** @param ScopedResourceDefinition[] $resources */
    public function __construct(array $resources = [])
    {
        foreach ($resources as $resource) {
            $this->register($resource);
        }
    }

    public function register(ScopedResourceDefinition $resource): void
    {
        if (isset($this->resources[$resource->id])) {
            throw new RuntimeException('Duplicate scoped resource definition: ' . $resource->id);
        }
        $this->resources[$resource->id] = $resource;
    }

    public function get(string $id): ?ScopedResourceDefinition
    {
        return $this->resources[$id] ?? null;
    }

    public function require(string $id): ScopedResourceDefinition
    {
        $resource = $this->get($id);
        if ($resource === null) {
            throw new RuntimeException('Unknown scoped resource: ' . $id);
        }
        return $resource;
    }

    /** @return array<string, ScopedResourceDefinition> */
    public function all(): array
    {
        return $this->resources;
    }

    /** @return string[] */
    public function ids(): array
    {
        $ids = array_keys($this->resources);
        sort($ids, SORT_STRING);
        return $ids;
    }
}
