<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Contracts\AccessCacheInterface;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyCondition;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;

/**
 * Layered resolved-access/query cache coordinator (#152). Adds tenant-scoped
 * versioned keys, request-local memoization, snapshot versions, single-flight
 * miss coalescing, TTL/validity expiry, reverse-index invalidation listeners
 * and optional cache bypass over an AccessCacheInterface backend.
 */
final class AccessCacheService
{
    public const DEFAULT_TTL_SECONDS = 60;

    /** @var callable():int|null */
    private $clock = null;
    private bool $enabled = true;
    private bool $requestActive = false;
    /** @var array<string, array<string, array{value:mixed,dependencies:string[],expiresAt:?int,layer:string}>> tenantId => requestKey => entry */
    private array $requestMemo = [];
    /** @var array<string, array{owner:mixed,waiters:array<int,\Fiber>}> */
    private array $inFlight = [];
    /** @var array<string,int> */
    private array $stats = [
        'computes' => 0,
        'cacheHits' => 0,
        'requestHits' => 0,
        'coalesced' => 0,
        'singleFlightWaits' => 0,
        'singleFlightReentrant' => 0,
        'invalidationSignals' => 0,
        'invalidatedEntries' => 0,
    ];

    public function __construct(
        private readonly AccessCacheInterface $cache,
        private readonly InvalidationSignalService $invalidations,
        private readonly ?CapabilityRegistry $capabilities = null,
        private readonly ?RolePackRegistry $rolePacks = null,
        private readonly ?AttributeRegistry $attributes = null,
        private readonly ?AppModelRegistry $models = null,
        private readonly ?AuthorizationPolicyRegistry $policies = null,
        private readonly int $defaultTtlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {
        if ($defaultTtlSeconds < 0) {
            throw new \InvalidArgumentException('Access cache TTL cannot be negative.');
        }
        $this->invalidations->addListener(function (array $signal): void {
            $this->applyInvalidationSignal($signal);
        });
    }

    public function backend(): AccessCacheInterface
    {
        return $this->cache;
    }

    public function defaultTtlSeconds(): int
    {
        return $this->defaultTtlSeconds;
    }

    public function setClock(?callable $clock): void
    {
        $this->clock = $clock;
        if ($this->cache instanceof InMemoryAccessCache) {
            $this->cache->setClock($clock);
        }
    }

    public function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
        if (!$enabled) {
            $this->requestMemo = [];
        }
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function beginRequest(): void
    {
        $this->requestMemo = [];
        $this->requestActive = true;
    }

    public function endRequest(): void
    {
        $this->requestActive = false;
        $this->requestMemo = [];
    }

    public function clear(?string $tenantId = null): void
    {
        $this->cache->clear($tenantId);
        if ($tenantId === null) {
            $this->requestMemo = [];
        } else {
            unset($this->requestMemo[$tenantId]);
        }
    }

    /** @return array<string,string> */
    public function snapshotVersions(): array
    {
        $versions = [];
        if ($this->capabilities !== null) {
            $versions['capabilities'] = $this->capabilities->snapshotVersion();
        }
        if ($this->rolePacks !== null) {
            $versions['role_packs'] = $this->rolePacks->snapshotVersion();
        }
        if ($this->attributes !== null) {
            $versions['attributes'] = $this->attributes->snapshotVersion();
        }
        if ($this->models !== null) {
            $versions['app_models'] = $this->models->snapshotVersion();
        }
        if ($this->policies !== null) {
            $versions['policies'] = $this->policies->snapshotVersion();
        }
        return $versions;
    }

    public function snapshotVersion(): string
    {
        return hash('sha256', (string) json_encode($this->snapshotVersions(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function composeKey(string $layer, string $key): string
    {
        return trim($layer) . ':' . $this->snapshotVersion() . ':' . trim($key);
    }

    /**
     * Single-flight get-or-compute across cache layers.
     *
     * @param string[] $dependencies
     * @return array{value:mixed,hit:bool,coalesced:bool,source:string,layer:string,key:string,dependencies:string[],expiresAt:?int}
     */
    public function remember(
        string $tenantId,
        string $layer,
        string $key,
        array $dependencies,
        callable $resolver,
        ?int $expiresAt = null,
        ?int $ttlSeconds = null,
    ): array {
        $tenantId = trim($tenantId);
        $layer = trim($layer) !== '' ? trim($layer) : 'general';
        $fullKey = $this->composeKey($layer, $key);
        $dependencies = $this->normalizeDependencies($dependencies);
        $now = $this->now();
        $expiresAt ??= $now + max(0, $ttlSeconds ?? $this->defaultTtlSeconds);
        if (!$this->enabled) {
            $value = $resolver();
            $this->stats['computes']++;
            return [
                'value' => $value,
                'hit' => false,
                'coalesced' => false,
                'source' => 'bypass',
                'layer' => $layer,
                'key' => $fullKey,
                'dependencies' => $dependencies,
                'expiresAt' => $expiresAt,
            ];
        }
        if ($this->requestActive) {
            $memo = $this->requestMemo[$tenantId][$fullKey] ?? null;
            if ($memo !== null && ($memo['expiresAt'] === null || $memo['expiresAt'] > $now)) {
                $this->stats['requestHits']++;
                return [
                    'value' => $memo['value'],
                    'hit' => true,
                    'coalesced' => false,
                    'source' => 'request',
                    'layer' => $layer,
                    'key' => $fullKey,
                    'dependencies' => $memo['dependencies'],
                    'expiresAt' => $memo['expiresAt'],
                ];
            }
            unset($this->requestMemo[$tenantId][$fullKey]);
        }
        $cached = $this->cache->get($tenantId, $fullKey);
        if ($cached !== null) {
            $this->stats['cacheHits']++;
            if ($this->requestActive) {
                $this->storeRequestMemo($tenantId, $fullKey, $cached, $dependencies, $expiresAt, $layer);
            }
            return [
                'value' => $cached,
                'hit' => true,
                'coalesced' => false,
                'source' => 'cache',
                'layer' => $layer,
                'key' => $fullKey,
                'dependencies' => $dependencies,
                'expiresAt' => $expiresAt,
            ];
        }
        $flightKey = $tenantId . '|' . $fullKey;
        $currentFiber = $this->currentFiber();
        if (isset($this->inFlight[$flightKey])) {
            if ($currentFiber !== null && $this->inFlight[$flightKey]['owner'] !== $currentFiber) {
                $this->inFlight[$flightKey]['waiters'][] = $currentFiber;
                $this->stats['singleFlightWaits']++;
                $shared = \Fiber::suspend();
                if (is_array($shared)) {
                    $this->stats['coalesced']++;
                    $shared['coalesced'] = true;
                    return $shared;
                }
                return $this->remember($tenantId, $layer, $key, $dependencies, $resolver, $expiresAt, $ttlSeconds);
            }
            $this->stats['singleFlightReentrant']++;
            $value = $resolver();
            $this->stats['computes']++;
            return [
                'value' => $value,
                'hit' => false,
                'coalesced' => false,
                'source' => 'computed',
                'layer' => $layer,
                'key' => $fullKey,
                'dependencies' => $dependencies,
                'expiresAt' => $expiresAt,
            ];
        }
        $this->inFlight[$flightKey] = ['owner' => $currentFiber, 'waiters' => []];
        try {
            $value = $resolver();
        } catch (Throwable $e) {
            $waiters = $this->inFlight[$flightKey]['waiters'] ?? [];
            unset($this->inFlight[$flightKey]);
            foreach ($waiters as $waiter) {
                if ($waiter->isSuspended()) {
                    $waiter->resume(null);
                }
            }
            throw $e;
        }
        $this->stats['computes']++;
        $result = [
            'value' => $value,
            'hit' => false,
            'coalesced' => false,
            'source' => 'computed',
            'layer' => $layer,
            'key' => $fullKey,
            'dependencies' => $dependencies,
            'expiresAt' => $expiresAt,
        ];
        if ($expiresAt > $now) {
            $this->cache->put($tenantId, $fullKey, $value, $dependencies, $expiresAt, $layer);
            if ($this->requestActive) {
                $this->storeRequestMemo($tenantId, $fullKey, $value, $dependencies, $expiresAt, $layer);
            }
        }
        $waiters = $this->inFlight[$flightKey]['waiters'] ?? [];
        unset($this->inFlight[$flightKey]);
        $shared = $result;
        $shared['coalesced'] = true;
        foreach ($waiters as $waiter) {
            if ($waiter->isSuspended()) {
                $waiter->resume($shared);
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $signal */
    public function applyInvalidationSignal(array $signal): void
    {
        $tenantId = trim((string) ($signal['tenantId'] ?? ''));
        if ($tenantId === '') {
            return;
        }
        $keys = [];
        foreach (['keys', 'dependencies'] as $field) {
            foreach (is_array($signal[$field] ?? null) ? $signal[$field] : [] as $key) {
                if (is_string($key) && trim($key) !== '') {
                    $keys[] = trim($key);
                }
            }
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return;
        }
        $this->stats['invalidationSignals']++;
        $removed = $this->cache->invalidate($tenantId, $keys);
        $this->stats['invalidatedEntries'] += $removed;
        foreach ($this->requestMemo[$tenantId] ?? [] as $memoKey => $entry) {
            if (array_intersect($entry['dependencies'], $keys) !== []) {
                unset($this->requestMemo[$tenantId][$memoKey]);
            }
        }
    }

    /** @return array<string,mixed> */
    public function stats(): array
    {
        return [
            'enabled' => $this->enabled,
            'requestActive' => $this->requestActive,
            'snapshotVersion' => $this->snapshotVersion(),
            'snapshotVersions' => $this->snapshotVersions(),
            'inFlight' => count($this->inFlight),
            'requestMemoEntries' => array_sum(array_map('count', $this->requestMemo)),
            'backend' => $this->cache->stats(),
        ] + $this->stats;
    }

    /** @param string[] $dependencies */
    private function storeRequestMemo(string $tenantId, string $fullKey, mixed $value, array $dependencies, ?int $expiresAt, string $layer): void
    {
        $this->requestMemo[$tenantId][$fullKey] = [
            'value' => $value,
            'dependencies' => $dependencies,
            'expiresAt' => $expiresAt,
            'layer' => $layer,
        ];
    }

    /** @return \Fiber|null */
    private function currentFiber(): ?\Fiber
    {
        if (!class_exists(\Fiber::class)) {
            return null;
        }
        $fiber = \Fiber::getCurrent();
        return $fiber instanceof \Fiber ? $fiber : null;
    }

    /** @param array<int|string,mixed> $dependencies @return string[] */
    private function normalizeDependencies(array $dependencies): array
    {
        $out = [];
        foreach ($dependencies as $dependency) {
            if (is_string($dependency) && trim($dependency) !== '') {
                $out[trim($dependency)] = true;
            }
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Build dependency keys for a method decision from its context, method
     * contract and assignments. Used by shared endpoint/projection caching.
     *
     * @param array<int, mixed> $assignments
     * @return string[]
     */
    public function decisionDependencies(
        AppModelDefinition $model,
        ObjectDefinition $object,
        MethodDefinition $method,
        EvaluationContext $context,
        array $assignments,
    ): array {
        $keys = $this->contextDependencyKeys($context);
        $keys[] = 'policy:' . $method->capability;
        $keys[] = 'app:' . $model->appId;
        $keys[] = 'method:' . $object->id . ':' . $method->operation;
        $keys[] = 'query:' . $object->id;
        if ($context->objectId() !== null) {
            $keys[] = 'object:' . $object->id . ':' . (string) $context->objectId();
            $keys[] = 'acl:' . $object->id . ':' . (string) $context->objectId();
        } else {
            $keys[] = 'acl:' . $object->id . ':*';
        }
        foreach ($assignments as $assignment) {
            $roleId = is_object($assignment) && isset($assignment->roleId) ? (string) $assignment->roleId : (is_array($assignment) ? (string) ($assignment['roleId'] ?? '') : '');
            if ($roleId !== '') {
                $keys[] = 'role:' . $roleId;
                $keys[] = 'role_pack:' . $roleId;
            }
        }
        foreach ($method->dependencies as $dependency) {
            if ($dependency instanceof DependencyDefinition) {
                $keys[] = $dependency->type . ':' . $dependency->key;
            }
        }
        foreach ($method->conditions as $condition) {
            if ($condition instanceof PolicyCondition) {
                $this->collectConditionDependencies($condition, $keys);
            }
        }
        $slotId = $method->metadata['slot_id'] ?? $method->metadata['decision_right'] ?? $method->metadata['decisionRight'] ?? null;
        if (is_string($slotId) && trim($slotId) !== '') {
            $keys[] = 'role_slot:' . trim($slotId);
        }
        foreach (array_keys($context->relations) as $relationId) {
            $keys[] = 'relation:' . $relationId;
        }
        if (isset($context->workflow['approval_id']) && is_string($context->workflow['approval_id']) && $context->workflow['approval_id'] !== '') {
            $keys[] = 'workflow:' . $context->workflow['approval_id'];
        }
        return $this->normalizeDependencies($keys);
    }

    /** @return string[] */
    public function contextDependencyKeys(EvaluationContext $context): array
    {
        $keys = ['principal:' . $context->actorId()];
        foreach (['team_ids', 'member_team_ids', 'manager_team_ids', 'managed_team_ids', 'team_subtree_ids'] as $field) {
            foreach (is_array($context->teams[$field] ?? null) ? $context->teams[$field] : [] as $teamId) {
                if (is_scalar($teamId) && trim((string) $teamId) !== '') {
                    $keys[] = 'team:' . trim((string) $teamId);
                }
            }
        }
        foreach (array_keys($context->attributes) as $attributeId) {
            if (str_starts_with((string) $attributeId, 'core.attr.environment.now')) {
                continue;
            }
            $keys[] = 'attribute:' . $attributeId;
        }
        foreach (array_keys($context->relations) as $relationId) {
            $keys[] = 'relation:' . $relationId;
        }
        if ($context->app['app_id'] ?? null) {
            $keys[] = 'app:' . (string) $context->app['app_id'];
        }
        if ($context->objectType() !== null && $context->objectId() !== null) {
            $keys[] = 'object:' . $context->objectType() . ':' . $context->objectId();
        }
        if ($context->isReadOnly()) {
            $keys[] = 'environment:read_only';
        }
        return $this->normalizeDependencies($keys);
    }

    /** @param string[] $keys */
    private function collectConditionDependencies(PolicyCondition $condition, array &$keys): void
    {
        if (in_array($condition->type, ['all', 'any', 'not'], true)) {
            foreach ($condition->conditions as $child) {
                $this->collectConditionDependencies($child, $keys);
            }
            return;
        }
        if ($condition->type === 'attribute' && $condition->attribute !== null) {
            $keys[] = 'attribute:' . $condition->attribute;
        }
        if ($condition->type === 'relation' && $condition->relation !== null) {
            $keys[] = 'relation:' . $condition->relation;
        }
    }
}
