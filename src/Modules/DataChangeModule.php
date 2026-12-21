<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\DataChangeController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tiny Tickets data-management maker-checker approval workflow. */
final class DataChangeModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'data_changes';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new DataChangeController($app->dataChangeService, $app->auth, $app);
        $router->get('/api/data-changes', fn (Request $r, array $p = []) => $controller->index($r));
        $router->get('/api/data-management-log', fn (Request $r, array $p = []) => $controller->log($r));
        $router->post('/api/data-changes/{id}/approve', fn (Request $r, array $p) => $controller->approve($r, $p));
        $router->post('/api/data-changes/{id}/reject', fn (Request $r, array $p) => $controller->reject($r, $p));
    }
}
