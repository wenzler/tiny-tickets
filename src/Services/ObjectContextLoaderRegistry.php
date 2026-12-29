<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Dto\AuthContextDTO;

/** Object loader seam used by the standard object context provider (#137 will bind generic handlers). */
final class ObjectContextLoaderRegistry
{
    /** @var array<string,callable(string,string,AuthContextDTO):?array> */
    private array $loaders = [];

    /** @param callable(string,string,AuthContextDTO):?array $loader */
    public function register(string $objectType, callable $loader): void
    {
        $objectType = trim($objectType);
        if ($objectType === '' || isset($this->loaders[$objectType])) {
            throw new RuntimeException('Invalid or duplicate object context loader: ' . $objectType);
        }
        $this->loaders[$objectType] = $loader;
    }

    public function has(string $objectType): bool
    {
        return isset($this->loaders[trim($objectType)]);
    }

    /** @return array<string,mixed>|null */
    public function load(string $tenantId, string $objectType, string $objectId, AuthContextDTO $ctx): ?array
    {
        $loader = $this->loaders[trim($objectType)] ?? null;
        if ($loader === null) {
            return null;
        }
        $object = $loader($tenantId, $objectId, $ctx);
        return is_array($object) ? $object : null;
    }
}
