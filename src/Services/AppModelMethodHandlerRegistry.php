<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/** Named custom AppModel method handler bindings reusable across surfaces. */
final class AppModelMethodHandlerRegistry
{
    /** @var array<string,callable> */
    private array $handlers = [];

    public function register(string $binding, callable $handler): void
    {
        $binding = trim($binding);
        if ($binding === '' || isset($this->handlers[$binding])) {
            throw new \RuntimeException('Invalid or duplicate AppModel method handler binding: ' . $binding);
        }
        $this->handlers[$binding] = $handler;
    }

    public function has(string $binding): bool
    {
        return isset($this->handlers[trim($binding)]);
    }

    public function get(string $binding): ?callable
    {
        return $this->handlers[trim($binding)] ?? null;
    }
}
