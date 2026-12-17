<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ChangeController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Change management, approvals and the nearby-change calendar feed. */
final class ChangeModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'changes';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ChangeController($app->changeService, $app->auth);
        $router->get('/api/changes', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/changes', fn (Request $r, array $p = []) => $controller->create($r));
        // Keep the literal calendar route ahead of the {id} wildcard.
        $router->get('/api/changes/calendar', fn (Request $r, array $p = []) => $controller->calendar($r));
        $router->get('/api/changes/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/changes/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/changes/{id}/submit', fn (Request $r, array $p) => $controller->submit($r, $p));
        $router->post('/api/changes/{id}/approve', fn (Request $r, array $p) => $controller->approve($r, $p));
        $router->post('/api/changes/{id}/reject', fn (Request $r, array $p) => $controller->reject($r, $p));
        $router->post('/api/changes/{id}/start', fn (Request $r, array $p) => $controller->start($r, $p));
        $router->post('/api/changes/{id}/complete', fn (Request $r, array $p) => $controller->complete($r, $p));
        $router->post('/api/changes/{id}/cancel', fn (Request $r, array $p) => $controller->cancel($r, $p));
    }
}
