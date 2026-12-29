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

    /** @param callable(array<string,mixed>):void|null $sink */
    public function setSink(?callable $sink): void
    {
        if ($sink !== null && !is_callable($sink)) {
            throw new \RuntimeException('Invalidation sink must be callable.');
        }
        $this->sink = $sink;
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
