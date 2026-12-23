<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use RuntimeException;
use TinyTickets\Services\PluginCatalog;

/**
 * Implements AppModuleInterface from the shared manifest catalogue. The
 * manifest remains the single deployment contract; module classes expose it
 * through the app-module contract without duplicating metadata.
 */
trait AppModuleContractTrait
{
    /** @return array<string, mixed> */
    private function appModuleContract(): array
    {
        static $catalog = null;
        if ($catalog === null) {
            $catalog = new PluginCatalog(dirname(__DIR__, 2) . '/config/plugins.json');
        }
        $appId = $catalog->appForModule($this->id());
        if ($appId === null) {
            throw new RuntimeException('Module is not declared in the app manifest: ' . $this->id());
        }
        return $catalog->contract($appId);
    }

    public function appId(): string
    {
        return (string) $this->appModuleContract()['id'];
    }

    public function storageNamespace(): string
    {
        return (string) $this->appModuleContract()['storage']['namespace'];
    }

    /** @return array<int, array<string, mixed>> */
    public function migrations(): array
    {
        $migrations = $this->appModuleContract()['storage']['migrations'];
        return is_array($migrations) ? array_values($migrations) : [];
    }

    /** @return string[] */
    public function provides(): array
    {
        return array_values(array_map('strval', $this->appModuleContract()['provides'] ?? []));
    }

    /** @return string[] */
    public function requires(): array
    {
        return array_values(array_map('strval', $this->appModuleContract()['requires'] ?? []));
    }

    /** @return array<int, array<string, mixed>> */
    public function events(): array
    {
        $events = $this->appModuleContract()['events'] ?? [];
        return is_array($events) ? array_values($events) : [];
    }

    /** @return array{mode:string,mount:string,url?:string} */
    public function frontend(): array
    {
        $frontend = $this->appModuleContract()['frontend'] ?? [];
        return is_array($frontend) ? $frontend : ['mode' => 'bundled', 'mount' => '/apps/' . $this->id()];
    }

    /** @return array{base:string,canonical?:string} */
    public function api(): array
    {
        $api = $this->appModuleContract()['api'] ?? [];
        return is_array($api) ? $api : ['base' => '/api'];
    }
}
