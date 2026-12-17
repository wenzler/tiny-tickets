<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/**
 * A management sub-system (module) contributes its own API handlers and UI
 * metadata to the shared application through registries instead of editing
 * the composition root for every endpoint.
 *
 * Forms stay in per-type JSON files (config/forms/<name>.json) and ITSM rules
 * in per-domain config fragments (config/itsm/<domain>.json); a module owns
 * its handlers (controller routes) and any derived metadata/option lists.
 */
interface ModuleInterface
{
    public function id(): string;

    /** Register this module's API routes on the shared router. */
    public function registerRoutes(Router $router, App $app): void;

    /**
     * Add module-owned values to the per-user metadata bundle.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array;
}
