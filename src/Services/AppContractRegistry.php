<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;

/**
 * Registry of explicit cross-app provider contracts.
 *
 * Owning app providers register narrow read/validation contracts here during
 * bootstrap; consumer apps resolve them by contract name instead of reaching
 * into another app's repositories or domain services directly.
 */
final class AppContractRegistry
{
    /** @var array<string, object> */
    private array $contracts = [];

    public function register(string $name, object $contract): void
    {
        $name = trim($name);
        if ($name === '' || preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)?$/', $name) !== 1) {
            throw new RuntimeException('Invalid app contract name: ' . $name);
        }
        if (isset($this->contracts[$name])) {
            throw new RuntimeException('Duplicate app contract: ' . $name);
        }
        $this->contracts[$name] = $contract;
    }

    public function has(string $name): bool
    {
        return isset($this->contracts[$name]);
    }

    public function get(string $name): object
    {
        $contract = $this->contracts[$name] ?? null;
        if ($contract === null) {
            throw new RuntimeException('Missing app provider contract: ' . $name);
        }
        return $contract;
    }

    /** @template T of object @param class-string<T> $interface @return T */
    public function require(string $name, string $interface): object
    {
        $contract = $this->get($name);
        if (!$contract instanceof $interface) {
            throw new RuntimeException('App contract ' . $name . ' must implement ' . $interface);
        }
        return $contract;
    }

    public function optional(string $name): ?object
    {
        return $this->contracts[$name] ?? null;
    }

    /** @return string[] */
    public function names(): array
    {
        $names = array_keys($this->contracts);
        sort($names, SORT_STRING);
        return $names;
    }
}
