<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Apps\AppProviderOperation;

/** Registry of runtime-provider operation descriptors. */
final class ProviderOperationRegistry
{
    /** @var array<string, array<string, AppProviderOperation>> */
    private array $operations = [];

    /** @param array<int, AppProviderOperation> $operations */
    public function __construct(array $operations = [])
    {
        foreach ($operations as $operation) {
            $this->register($operation);
        }
    }

    public function register(AppProviderOperation $operation): void
    {
        $provider = $operation->provider;
        $name = $operation->name;
        if (isset($this->operations[$provider][$name])) {
            throw new RuntimeException('Duplicate provider operation: ' . $provider . '/' . $name);
        }
        // Validate method/status eagerly so invalid descriptors fail startup.
        $operation->method();
        $operation->isIdempotent();
        $this->operations[$provider][$name] = $operation;
    }

    public function get(string $provider, string $operation): ?AppProviderOperation
    {
        return $this->operations[$provider][$operation] ?? null;
    }

    public function has(string $provider, string $operation): bool
    {
        return isset($this->operations[$provider][$operation]);
    }

    /** @return AppProviderOperation[] */
    public function forProvider(string $provider): array
    {
        return array_values($this->operations[$provider] ?? []);
    }

    /** @return AppProviderOperation[] */
    public function all(): array
    {
        $out = [];
        foreach ($this->operations as $byProvider) {
            foreach ($byProvider as $operation) {
                $out[] = $operation;
            }
        }
        return $out;
    }

    /** @return string[] */
    public function providerIds(): array
    {
        $ids = array_keys($this->operations);
        sort($ids, SORT_STRING);
        return $ids;
    }

    public function allowsActorless(string $provider, string $operation): bool
    {
        $descriptor = $this->get($provider, $operation);
        return $descriptor !== null && $descriptor->actorless;
    }

    public function hasActorlessOperations(string $provider): bool
    {
        foreach ($this->forProvider($provider) as $operation) {
            if ($operation->actorless) {
                return true;
            }
        }
        return false;
    }

    /** True when a request path matches an actorless provider operation path or alias. */
    public function allowsActorlessPath(string $path): bool
    {
        $path = '/' . ltrim(trim($path), '/');
        foreach ($this->all() as $operation) {
            if (!$operation->actorless) {
                continue;
            }
            $candidates = [$operation->defaultPath()];
            foreach ($operation->aliases as $alias) {
                if (is_array($alias) && is_string($alias['path'] ?? null)) {
                    $candidates[] = $alias['path'];
                }
            }
            foreach ($candidates as $candidate) {
                if ($this->pathMatches($candidate, $path)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function pathMatches(string $pattern, string $path): bool
    {
        $pattern = '/' . ltrim($pattern, '/');
        if ($pattern === $path) {
            return true;
        }
        $regex = '#^' . preg_replace('#\\\\\{[^/]+\\\\\}#', '[^/]+', preg_quote($pattern, '#')) . '$#';
        return is_string($regex) && preg_match($regex, $path) === 1;
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return array_map(static fn (AppProviderOperation $operation): array => $operation->metadata(), $this->all());
    }
}
