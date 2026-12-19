<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ServiceCatalogController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tenant service catalogue items, request forms and eligibility rules. */
final class ServiceCatalogModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'service_catalog';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ServiceCatalogController($app->serviceCatalogService, $app->auth);
        $router->get('/api/service-catalog', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/service-catalog', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->delete('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->deactivate($r, $p));
    }
}
