<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Dto\AuthContextDTO;

/** In-process provider registry used by local app API adapters. */
final class AppProviderRegistry
{
    /** @var array<string, callable(AuthContextDTO,string,array<string,mixed>):array<string,mixed>> */
    private array $providers = [];

    /** @param callable(AuthContextDTO,string,array<string,mixed>):array<string,mixed> $provider */
    public function register(string $appId, callable $provider): void
    {
        $appId = trim($appId);
        if ($appId === '' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $appId) !== 1) {
            throw new RuntimeException('Invalid provider app id.');
        }
        if (isset($this->providers[$appId])) {
            throw new RuntimeException('Duplicate app provider: ' . $appId);
        }
        $this->providers[$appId] = $provider;
    }

    public function has(string $appId): bool
    {
        return isset($this->providers[$appId]);
    }

    /** @return string[] */
    public function providers(): array
    {
        $ids = array_keys($this->providers);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function call(AuthContextDTO $ctx, string $providerApp, string $operation, array $params = []): array
    {
        $provider = $this->providers[$providerApp] ?? null;
        if ($provider === null) {
            throw new RuntimeException('No local provider registered for app: ' . $providerApp);
        }
        $result = $provider($ctx, $operation, $params);
        return is_array($result) ? $result : [];
    }
}
