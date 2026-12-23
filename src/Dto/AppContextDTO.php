<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Resolved app runtime context inside one tenant (storage namespace, contract, grants). */
final class AppContextDTO
{
    /**
     * @param array<string, mixed> $storage
     * @param array<string, mixed> $frontend
     * @param array<string, mixed> $api
     * @param string[] $provides
     * @param string[] $requires
     * @param array<int, array<string, mixed>> $events
     * @param array<string, string[]> $grants provider app => granted scopes
     */
    public function __construct(
        public string $tenantId,
        public string $appId,
        public string $namespace,
        public bool $enabled,
        public array $storage,
        public string $blobDirectory,
        public array $frontend,
        public array $api,
        public array $provides,
        public array $requires,
        public array $events,
        public array $grants,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tenantId' => $this->tenantId,
            'appId' => $this->appId,
            'namespace' => $this->namespace,
            'enabled' => $this->enabled,
            'storage' => $this->storage,
            'blobDirectory' => $this->blobDirectory,
            'frontend' => $this->frontend,
            'api' => $this->api,
            'provides' => array_values($this->provides),
            'requires' => array_values($this->requires),
            'events' => $this->events,
            'grants' => $this->grants,
        ];
    }
}
