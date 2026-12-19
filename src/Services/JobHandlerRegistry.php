<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\JobHandlerInterface;

/** Registry of job type handlers available to the CLI worker. */
final class JobHandlerRegistry
{
    /** @var array<string, JobHandlerInterface> */
    private array $handlers = [];

    public function register(JobHandlerInterface $handler): void
    {
        $type = strtolower(trim($handler->type()));
        if ($type === '' || preg_match('/^[a-z0-9][a-z0-9_.:-]{0,99}$/', $type) !== 1) {
            throw new RuntimeException('Job handler type is invalid: ' . $handler->type());
        }
        if (isset($this->handlers[$type])) {
            throw new RuntimeException('Duplicate job handler registered for type: ' . $type);
        }
        $this->handlers[$type] = $handler;
    }

    public function get(string $type): ?JobHandlerInterface
    {
        return $this->handlers[strtolower(trim($type))] ?? null;
    }

    public function has(string $type): bool
    {
        return isset($this->handlers[strtolower(trim($type))]);
    }

    /** @return string[] */
    public function types(): array
    {
        $types = array_keys($this->handlers);
        sort($types);
        return $types;
    }
}
