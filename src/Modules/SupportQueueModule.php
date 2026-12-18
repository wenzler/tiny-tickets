<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\SupportQueueController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tiny Tickets app-level support queue settings over shared kernel teams. */
final class SupportQueueModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'support_queues';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SupportQueueController($app->supportQueueService, $app->auth);
        $router->get('/api/support-queues', fn (Request $r, array $p = []) => $controller->index($r));
        $router->patch('/api/support-queues/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
    }
}
