<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Model\RelationDefinition;

/**
 * Bounded relationship projection with request-local forward/reverse caching,
 * materialized reverse indexes and tenant/relation epoch invalidation signals.
 * Relationship definitions stay on AppModel relation descriptors; resolvers
 * read canonical records and may not widen traversal depth beyond maxDepth 10.
 */
final class RelationResolverService
{
    public const MAX_DEPTH = 10;
    public const MAX_RESULTS = 10000;

    /** @var array<string,array{epoch:int,cache:array<string,string[]>,forwardIndex:array<string,array<string,string[]>>,reverseIndex:array<string,array<string,string[]>>}> */
    private array $tenantState = [];
    /** @var callable(array<string,mixed>):void|null */
    private $invalidationSink = null;
    /** @var array<int,callable(array<string,mixed>):void> */
    private array $invalidationListeners = [];

    public function __construct(private readonly RelationResolverRegistry $resolvers)
    {
    }

    public function registry(): RelationResolverRegistry
    {
        return $this->resolvers;
    }

    /** @param callable(array<string,mixed>):void|null $sink */
    public function setInvalidationSink(?callable $sink): void
    {
        if ($sink !== null && !is_callable($sink)) {
            throw new RuntimeException('Relation invalidation sink must be callable.');
        }
        $this->invalidationSink = $sink;
    }

    /** @param callable(array<string,mixed>):void $listener */
    public function addInvalidationListener(callable $listener): void
    {
        $this->invalidationListeners[] = $listener;
    }

    public function epoch(string $tenantId): int
    {
        return (int) ($this->tenantState[$tenantId]['epoch'] ?? 0);
    }

    /**
     * Resolve forward relation targets with bounded depth and deterministic caching.
     *
     * @param array<string,mixed> $source
     * @return string[]
     */
    public function resolve(string $tenantId, RelationDefinition $relation, array $source, ?int $maxDepth = null): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            return [];
        }
        $resolver = $this->resolvers->require($relation->resolver);
        $depth = $this->boundedDepth($relation, $maxDepth);
        if ($depth < 1) {
            return [];
        }
        $state = &$this->state($tenantId);
        $cacheKey = $this->cacheKey($relation, $source, $depth);
        if (isset($state['cache'][$cacheKey])) {
            return $state['cache'][$cacheKey];
        }
        if ($relation->traversal === 'inherited') {
            $ids = $this->resolveInherited($tenantId, $resolver, $relation, $source, $depth);
        } else {
            $ids = $this->normalizeIds($resolver->resolve($tenantId, $relation, $source, $depth));
        }
        $state['cache'][$cacheKey] = $ids;
        $sourceId = $this->sourceId($source);
        if ($sourceId !== null) {
            foreach ($ids as $targetId) {
                $state['forwardIndex'][$relation->id][$sourceId][] = $targetId;
                $state['reverseIndex'][$relation->id][$targetId][] = $sourceId;
            }
            foreach (['forwardIndex', 'reverseIndex'] as $indexName) {
                foreach ($state[$indexName][$relation->id] ?? [] as $key => $values) {
                    $state[$indexName][$relation->id][$key] = $this->normalizeIds($values);
                }
            }
        }
        return $ids;
    }

    /**
     * Reverse lookup over the materialized index or resolver reverse projection.
     *
     * @param array<string,mixed> $target
     * @return string[] source ids
     */
    public function reverse(string $tenantId, RelationDefinition $relation, array $target, ?int $maxDepth = null): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            return [];
        }
        $resolver = $this->resolvers->require($relation->resolver);
        $depth = $this->boundedDepth($relation, $maxDepth);
        if ($depth < 1) {
            return [];
        }
        $state = &$this->state($tenantId);
        $targetId = $this->targetId($target);
        $cacheKey = 'rev|' . $this->cacheKey($relation, $target, $depth);
        if (isset($state['cache'][$cacheKey])) {
            return $state['cache'][$cacheKey];
        }
        $indexed = $targetId !== null ? ($state['reverseIndex'][$relation->id][$targetId] ?? []) : [];
        $resolved = $this->normalizeIds($resolver->reverse($tenantId, $relation, $target, $depth));
        $ids = $this->normalizeIds(array_merge($indexed, $resolved));
        $state['cache'][$cacheKey] = $ids;
        return $ids;
    }

    /**
     * Materialize forward/reverse indexes for a source set (query scope projection).
     *
     * @param iterable<array<string,mixed>> $sources
     * @return array{forward:array<string,string[]>,reverse:array<string,string[]>}
     */
    public function buildIndex(string $tenantId, RelationDefinition $relation, iterable $sources, ?int $maxDepth = null): array
    {
        $state = &$this->state($tenantId);
        unset($state['forwardIndex'][$relation->id], $state['reverseIndex'][$relation->id]);
        foreach (array_keys($state['cache']) as $key) {
            if (str_contains($key, '|' . $relation->id . '|')) {
                unset($state['cache'][$key]);
            }
        }
        foreach ($sources as $source) {
            if (is_array($source)) {
                $this->resolve($tenantId, $relation, $source, $maxDepth);
            }
        }
        return [
            'forward' => $state['forwardIndex'][$relation->id] ?? [],
            'reverse' => $state['reverseIndex'][$relation->id] ?? [],
        ];
    }

    /** @return array{forward:array<string,string[]>,reverse:array<string,string[]>} */
    public function index(string $tenantId, string $relationId): array
    {
        $state = $this->tenantState[$tenantId] ?? ['forwardIndex' => [], 'reverseIndex' => []];
        return [
            'forward' => $state['forwardIndex'][$relationId] ?? [],
            'reverse' => $state['reverseIndex'][$relationId] ?? [],
        ];
    }

    /**
     * Invalidate cached projections and emit a versioned epoch signal for
     * affected relations (used on canonical team/membership/ACL/ownership writes).
     *
     * @param string|string[] $dependencies
     * @param string|string[] $relations
     * @return array<string,mixed>
     */
    public function invalidate(string $tenantId, string|array $dependencies = [], string|array $relations = ['*'], string $reason = 'canonical_write'): array
    {
        $tenantId = trim($tenantId);
        $dependencyList = is_array($dependencies) ? array_values(array_map('strval', $dependencies)) : [$dependencies];
        $relationList = is_array($relations) ? array_values(array_map('strval', $relations)) : [$relations];
        $relationList = array_values(array_filter(array_unique($relationList), static fn (string $r): bool => $r !== ''));
        if ($relationList === []) {
            $relationList = ['*'];
        }
        $state = &$this->state($tenantId);
        $state['epoch']++;
        $all = in_array('*', $relationList, true);
        if ($all) {
            $state['cache'] = [];
            $state['forwardIndex'] = [];
            $state['reverseIndex'] = [];
        } else {
            foreach (array_keys($state['cache']) as $key) {
                foreach ($relationList as $relationId) {
                    if (str_contains($key, '|' . $relationId . '|')) {
                        unset($state['cache'][$key]);
                        break;
                    }
                }
            }
            foreach ($relationList as $relationId) {
                unset($state['forwardIndex'][$relationId], $state['reverseIndex'][$relationId]);
            }
        }
        $signal = [
            'event' => 'relation.invalidated',
            'tenantId' => $tenantId,
            'epoch' => $state['epoch'],
            'reason' => $reason,
            'relations' => $relationList,
            'dependencies' => $dependencyList,
        ];
        foreach ($this->invalidationListeners as $listener) {
            try {
                $listener($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Relation invalidation listener failed: ' . $e->getMessage());
            }
        }
        if ($this->invalidationSink !== null) {
            try {
                ($this->invalidationSink)($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Relation invalidation sink failed: ' . $e->getMessage());
            }
        }
        return $signal;
    }

    public function validateModels(AppModelRegistry $models): void
    {
        foreach ($models->apps() as $model) {
            foreach ($model->relations as $relation) {
                if (!$this->resolvers->has($relation->resolver)) {
                    throw new RuntimeException(sprintf(
                        'AppModel %s relation "%s" references unregistered relation resolver "%s".',
                        $model->appId,
                        $relation->id,
                        $relation->resolver
                    ));
                }
            }
        }
    }

    /** @param array<string,mixed> $source @return string[] */
    private function resolveInherited(string $tenantId, \TinyTickets\Contracts\RelationResolverInterface $resolver, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        $all = [];
        $frontier = [$source];
        $seenSources = [];
        for ($depth = 1; $depth <= $maxDepth && $frontier !== []; $depth++) {
            $next = [];
            foreach ($frontier as $node) {
                $nodeKey = hash('sha256', (string) json_encode($node, JSON_PARTIAL_OUTPUT_ON_ERROR));
                if (isset($seenSources[$nodeKey])) {
                    continue;
                }
                $seenSources[$nodeKey] = true;
                foreach ($this->normalizeIds($resolver->resolve($tenantId, $relation, $node, 1)) as $targetId) {
                    if (!in_array($targetId, $all, true)) {
                        $all[] = $targetId;
                    }
                    $next[] = ['id' => $targetId, 'type' => $relation->toType, 'tenantId' => $tenantId];
                }
            }
            $frontier = $next;
        }
        sort($all, SORT_STRING);
        return array_values(array_unique($all));
    }

    /** @return array{epoch:int,cache:array<string,string[]>,forwardIndex:array<string,array<string,string[]>>,reverseIndex:array<string,array<string,string[]>>} */
    private function &state(string $tenantId): array
    {
        if (!isset($this->tenantState[$tenantId])) {
            $this->tenantState[$tenantId] = [
                'epoch' => 0,
                'cache' => [],
                'forwardIndex' => [],
                'reverseIndex' => [],
            ];
        }
        return $this->tenantState[$tenantId];
    }

    private function boundedDepth(RelationDefinition $relation, ?int $maxDepth): int
    {
        $depth = $maxDepth ?? $relation->maxDepth;
        $limit = max(1, min(self::MAX_DEPTH, $relation->maxDepth));
        return max(1, min($depth, $limit));
    }

    /** @param array<string,mixed> $value */
    private function cacheKey(RelationDefinition $relation, array $value, int $depth): string
    {
        return 'fwd|' . $relation->id . '|' . $depth . '|' . hash('sha256', (string) json_encode(['relation' => $relation->toArray(), 'value' => $value], JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @param array<string,mixed> $source */
    private function sourceId(array $source): ?string
    {
        foreach (['id', 'sourceId', 'objectId', 'teamId', 'userId'] as $key) {
            if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                return trim((string) $source[$key]);
            }
        }
        return null;
    }

    /** @param array<string,mixed> $target */
    private function targetId(array $target): ?string
    {
        foreach (['id', 'targetId', 'teamId', 'userId', 'objectId'] as $key) {
            if (isset($target[$key]) && is_scalar($target[$key]) && trim((string) $target[$key]) !== '') {
                return trim((string) $target[$key]);
            }
        }
        return null;
    }

    /** @param mixed $ids @return string[] */
    private function normalizeIds(mixed $ids): array
    {
        $out = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_scalar($id) && trim((string) $id) !== '') {
                $id = trim((string) $id);
                if (!in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
            if (count($out) >= self::MAX_RESULTS) {
                break;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }
}
