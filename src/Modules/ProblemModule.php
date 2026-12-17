<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ProblemController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** ITIL problem management: known errors, workarounds and root causes. */
final class ProblemModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'problems';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ProblemController($app->problemService, $app->auth);
        $router->get('/api/problems', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/problems', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/problems/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/problems/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/problems/{id}/transition', fn (Request $r, array $p) => $controller->transition($r, $p));
    }
}
