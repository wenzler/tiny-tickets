<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ControlController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Transformers\TenantTransformer;

/** Explicit platform control-plane routes (separate from tenant app APIs). */
final class ControlModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'control';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ControlController($app->tenantService, $app->tenantStorageService, new TenantTransformer(), $app->auth, $app->tenantBackupService);
        $router->get('/api/control/tenants', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/control/tenants', fn (Request $r, array $p = []) => $controller->create($r));
        $router->patch('/api/control/tenants/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/control/tenants/{id}/delete', fn (Request $r, array $p) => $controller->delete($r, $p));
        $router->post('/api/control/tenants/restore', fn (Request $r, array $p = []) => $controller->restore($r));
        $router->post('/api/control/tenants/{id}/backup', fn (Request $r, array $p) => $controller->backup($r, $p));
        $router->post('/api/tenants/{id}/backup', fn (Request $r, array $p) => $controller->backup($r, $p));
        $router->get('/api/control/tenants/{id}/storage', fn (Request $r, array $p) => $controller->storage($r, $p));
        $router->put('/api/control/tenants/{id}/storage', fn (Request $r, array $p) => $controller->configureStorage($r, $p));
        $router->post('/api/control/tenants/{id}/storage/test', fn (Request $r, array $p) => $controller->testStorage($r, $p));

        // Tenant admin storage setup inside the tenant realm (same service enforces own-tenant + core:admin.storage).
        $router->get('/api/tenants/{id}/storage', fn (Request $r, array $p) => $controller->storage($r, $p));
        $router->put('/api/tenants/{id}/storage', fn (Request $r, array $p) => $controller->configureStorage($r, $p));
        $router->post('/api/tenants/{id}/storage/test', fn (Request $r, array $p) => $controller->testStorage($r, $p));
    }
}
