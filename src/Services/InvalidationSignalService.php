<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;

/**
 * Versioned invalidation signals for effective-access/method/query caches
 * (#152). Mutations bump affected dependency keys (principal/team/ownership/
 * object/workflow/relation/context) without global flush and notify an optional
 * sink (shared cache invalidation can subscribe later).
 */
final class InvalidationSignalService
{
    /** @var array<string,array<string,int>> tenantId => key => version */
    private array $versions = [];
    /** @var array<string,int> */
    private array $tenantEpochs = [];
    /** @var callable(array<string,mixed>):void|null */
    private $sink = null;
    /** @var array<int, callable(array<string,mixed>):void> */
    private array $listeners = [];

    /** @param callable(array<string,mixed>):void|null $sink */
    public function setSink(?callable $sink): void
    {
        if ($sink !== null && !is_callable($sink)) {
            throw new \RuntimeException('Invalidation sink must be callable.');
        }
        $this->sink = $sink;
    }

    /** @param callable(array<string,mixed>):void $listener */
    public function addListener(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Apply an invalidation signal received from a shared/HA event channel.
     * Versions advance monotonically without re-emitting through the sink, so
     * nodes converge on the same dependency versions and cache invalidation.
     *
     * @param array<string,mixed> $signal
     */
    public function receive(array $signal): void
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
        $providedVersions = is_array($signal['versions'] ?? null) ? $signal['versions'] : [];
        $this->tenantEpochs[$tenantId] = max(($this->tenantEpochs[$tenantId] ?? 0) + 1, (int) ($signal['epoch'] ?? 0));
        $versions = [];
        foreach ($keys as $key) {
            $next = max(($this->versions[$tenantId][$key] ?? 0) + 1, (int) ($providedVersions[$key] ?? 0));
            $this->versions[$tenantId][$key] = $next;
            $versions[$key] = $next;
        }
        $local = [
            'event' => (string) ($signal['event'] ?? 'access.invalidated'),
            'tenantId' => $tenantId,
            'epoch' => $this->tenantEpochs[$tenantId],
            'reason' => (string) ($signal['reason'] ?? 'remote_invalidation'),
            'keys' => $keys,
            'versions' => $versions,
            'metadata' => is_array($signal['metadata'] ?? null) ? $signal['metadata'] + ['remote' => true] : ['remote' => true],
        ];
        foreach ($this->listeners as $listener) {
            try {
                $listener($local);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Invalidation listener failed: ' . $e->getMessage());
            }
        }
    }

    public function version(string $tenantId, string $key): int
    {
        return (int) ($this->versions[$tenantId][$key] ?? 0);
    }

    public function epoch(string $tenantId): int
    {
        return (int) ($this->tenantEpochs[$tenantId] ?? 0);
    }

    /** @return array<string,int> */
    public function versions(string $tenantId): array
    {
        return $this->versions[$tenantId] ?? [];
    }

    /**
     * @param string|string[] $keys affected dependency keys, e.g. object:<type>:<id>,
     *   principal:<id>, team:<id>, workflow:<id>, relation:<id>, context:<fingerprint>
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public function bump(string $tenantId, string|array $keys, string $reason = 'change', array $metadata = []): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            return ['event' => 'access.invalidated', 'tenantId' => '', 'epoch' => 0, 'keys' => [], 'versions' => [], 'reason' => $reason, 'metadata' => []];
        }
        $list = [];
        foreach (is_array($keys) ? $keys : [$keys] as $key) {
            if (is_string($key) && trim($key) !== '') {
                $list[] = trim($key);
            }
        }
        $list = array_values(array_unique($list));
        $this->tenantEpochs[$tenantId] = ($this->tenantEpochs[$tenantId] ?? 0) + 1;
        $epoch = $this->tenantEpochs[$tenantId];
        $versions = [];
        foreach ($list as $key) {
            $this->versions[$tenantId][$key] = ($this->versions[$tenantId][$key] ?? 0) + 1;
            $versions[$key] = $this->versions[$tenantId][$key];
        }
        $signal = [
            'event' => 'access.invalidated',
            'tenantId' => $tenantId,
            'epoch' => $epoch,
            'reason' => $reason,
            'keys' => $list,
            'versions' => $versions,
            'metadata' => $metadata,
        ];
        foreach ($this->listeners as $listener) {
            try {
                $listener($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Invalidation listener failed: ' . $e->getMessage());
            }
        }
        if ($this->sink !== null) {
            try {
                ($this->sink)($signal);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Invalidation signal sink failed: ' . $e->getMessage());
            }
        }
        return $signal;
    }
}
