<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use RuntimeException;
use TinyTickets\App;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Shared module registry used by the backend composition root. Modules plug
 * into the same router and metadata pipeline; order is deterministic and
 * duplicate module IDs are rejected.
 */
final class ModuleRegistry
{
    /** @var array<string, ModuleInterface> */
    private array $modules = [];

    public function register(ModuleInterface $module): void
    {
        $id = $module->id();
        if (isset($this->modules[$id])) {
            throw new RuntimeException('Module already registered: ' . $id);
        }
        $this->modules[$id] = $module;
    }

    /** @return string[] */
    public function ids(): array
    {
        return array_keys($this->modules);
    }

    /** @return ModuleInterface[] */
    public function all(): array
    {
        return array_values($this->modules);
    }

    public function get(string $id): ?ModuleInterface
    {
        return $this->modules[$id] ?? null;
    }

    /** @return array<string, \TinyTickets\Contracts\AppModuleInterface> appId => module contract */
    public function appModules(): array
    {
        $out = [];
        foreach ($this->modules as $module) {
            if ($module instanceof \TinyTickets\Contracts\AppModuleInterface) {
                $out[$module->appId()] ??= $module;
            }
        }
        return $out;
    }

    public function registerRoutes(Router $router, App $app): void
    {
        foreach ($this->modules as $module) {
            $module->registerRoutes($router, $app);
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        foreach ($this->modules as $module) {
            $appId = $app->pluginCatalog->appForModule($module->id());
            if ($appId !== null && !$app->workspacePlugins->isEnabled($ctx->tenant->id, $appId)) {
                continue;
            }
            $meta = $module->contributeMeta($ctx, $meta, $app);
        }
        return $meta;
    }
}
