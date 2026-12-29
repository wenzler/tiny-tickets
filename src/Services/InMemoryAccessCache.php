<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AccessCacheInterface;

/**
 * Dependency-free tenant-partitioned in-process cache with a reverse dependency
 * index, bounded entries and optional clock for validity/TTL checks. Suitable
 * as the default backend; a shared HA backend can implement
 * AccessCacheInterface and receive InvalidationSignalService signals.
 */
final class InMemoryAccessCache implements AccessCacheInterface
{
    public const DEFAULT_MAX_ENTRIES = 1024;

    /** @var array<string, array{tenantId:string,key:string,value:mixed,dependencies:string[],layer:string,expiresAt:?int,createdAt:int,sequence:int}> */
    private array $entries = [];
    /** @var array<string, array<string, array<string, true>>> tenantId => dependency key => raw cache key => true */
    private array $reverse = [];
    /** @var callable():int|null */
    private $clock = null;
    private int $sequence = 0;
    /** @var array<string,int> */
    private array $counters = [
        'hits' => 0,
        'misses' => 0,
        'puts' => 0,
        'evictions' => 0,
        'invalidations' => 0,
        'invalidationCalls' => 0,
        'expired' => 0,
    ];

    public function __construct(private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES)
    {
        if ($maxEntries < 1) {
            throw new \InvalidArgumentException('InMemoryAccessCache maxEntries must be at least 1.');
        }
    }

    public function setClock(?callable $clock): void
    {
        $this->clock = $clock;
    }

    public function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    public function get(string $tenantId, string $key): mixed
    {
        $rawKey = $this->rawKey($tenantId, $key);
        $entry = $this->entries[$rawKey] ?? null;
        if ($entry === null) {
            $this->counters['misses']++;
            return null;
        }
        if ($entry['expiresAt'] !== null && $this->now() >= $entry['expiresAt']) {
            $this->removeRawKey($tenantId, $rawKey);
            $this->counters['expired']++;
            $this->counters['misses']++;
            return null;
        }
        $this->counters['hits']++;
        return $entry['value'];
    }

    public function put(string $tenantId, string $key, mixed $value, array $dependencies = [], ?int $expiresAt = null, string $layer = 'general'): void
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '' || trim($key) === '') {
            return;
        }
        if ($this->now() >= ($expiresAt ?? PHP_INT_MAX)) {
            return;
        }
        $dependencies = $this->normalizeDependencies($dependencies);
        if ($dependencies !== []) {
            sort($dependencies, SORT_STRING);
        }
        $rawKey = $this->rawKey($tenantId, $key);
        if (isset($this->entries[$rawKey])) {
            $this->removeRawKey($tenantId, $rawKey);
        }
        if (count($this->entries) >= $this->maxEntries) {
            $oldestRaw = array_key_first($this->entries);
            if (is_string($oldestRaw)) {
                $oldEntry = $this->entries[$oldestRaw];
                $this->removeRawKey($oldEntry['tenantId'], $oldestRaw);
                $this->counters['evictions']++;
            }
        }
        $this->entries[$rawKey] = [
            'tenantId' => $tenantId,
            'key' => $key,
            'value' => $value,
            'dependencies' => $dependencies,
            'layer' => $layer,
            'expiresAt' => $expiresAt,
            'createdAt' => $this->now(),
            'sequence' => ++$this->sequence,
        ];
        foreach ($dependencies as $dependency) {
            $this->reverse[$tenantId][$dependency][$rawKey] = true;
        }
        $this->counters['puts']++;
    }

    public function forget(string $tenantId, string $key): void
    {
        $this->removeRawKey($tenantId, $this->rawKey($tenantId, $key));
    }

    public function invalidate(string $tenantId, array $dependencyKeys): int
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '' || !isset($this->reverse[$tenantId])) {
            return 0;
        }
        $this->counters['invalidationCalls']++;
        $remove = [];
        foreach ($dependencyKeys as $dependency) {
            if (!is_string($dependency) || trim($dependency) === '') {
                continue;
            }
            foreach ($this->reverse[$tenantId][trim($dependency)] ?? [] as $rawKey => $unused) {
                $remove[$rawKey] = true;
            }
        }
        $removed = 0;
        foreach (array_keys($remove) as $rawKey) {
            if (isset($this->entries[$rawKey])) {
                $this->removeRawKey($tenantId, (string) $rawKey);
                $removed++;
            }
        }
        $this->counters['invalidations'] += $removed;
        return $removed;
    }

    public function clear(?string $tenantId = null): void
    {
        if ($tenantId === null) {
            $this->entries = [];
            $this->reverse = [];
            return;
        }
        $tenantId = trim($tenantId);
        foreach ($this->entries as $rawKey => $entry) {
            if ($entry['tenantId'] === $tenantId) {
                $this->removeRawKey($tenantId, (string) $rawKey);
            }
        }
        unset($this->reverse[$tenantId]);
    }

    /** @return array<string,mixed>|null */
    public function entry(string $tenantId, string $key): ?array
    {
        $entry = $this->entries[$this->rawKey($tenantId, $key)] ?? null;
        if ($entry === null) {
            return null;
        }
        return [
            'tenantId' => $entry['tenantId'],
            'key' => $entry['key'],
            'layer' => $entry['layer'],
            'dependencies' => $entry['dependencies'],
            'expiresAt' => $entry['expiresAt'],
            'createdAt' => $entry['createdAt'],
        ];
    }

    /** @return array<string,mixed> */
    public function stats(): array
    {
        $layers = [];
        $tenants = [];
        foreach ($this->entries as $entry) {
            $layers[$entry['layer']] = ($layers[$entry['layer']] ?? 0) + 1;
            $tenants[$entry['tenantId']] = true;
        }
        $reverseKeys = 0;
        foreach ($this->reverse as $dependencies) {
            $reverseKeys += count($dependencies);
        }
        return [
            'backend' => 'in-memory',
            'entries' => count($this->entries),
            'maxEntries' => $this->maxEntries,
            'tenants' => count($tenants),
            'layers' => $layers,
            'reverseIndexKeys' => $reverseKeys,
            'now' => $this->now(),
        ] + $this->counters;
    }

    private function rawKey(string $tenantId, string $key): string
    {
        return $tenantId . '|' . $key;
    }

    private function removeRawKey(string $tenantId, string $rawKey): void
    {
        $entry = $this->entries[$rawKey] ?? null;
        if ($entry === null) {
            return;
        }
        unset($this->entries[$rawKey]);
        foreach ($entry['dependencies'] as $dependency) {
            unset($this->reverse[$tenantId][$dependency][$rawKey]);
            if (($this->reverse[$tenantId][$dependency] ?? []) === []) {
                unset($this->reverse[$tenantId][$dependency]);
            }
        }
        if (($this->reverse[$tenantId] ?? []) === []) {
            unset($this->reverse[$tenantId]);
        }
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
        return array_keys($out);
    }
}
