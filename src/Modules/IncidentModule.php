<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\TicketController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Incident management (tickets, comments and dashboard). */
final class IncidentModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'incidents';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new TicketController($app->ticketService, $app->auth);
        $router->get('/api/tickets', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/tickets', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/tickets/dashboard', fn (Request $r, array $p = []) => $controller->dashboard($r));
        $router->get('/api/tickets/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/tickets/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/tickets/{id}/comments', fn (Request $r, array $p) => $controller->addComment($r, $p));
    }
}
