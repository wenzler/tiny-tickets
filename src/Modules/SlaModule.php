<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ReportingController;
use TinyTickets\Controllers\ServiceProfileController;
use TinyTickets\Controllers\SlaLevelController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Service level management matrix and service-owner reporting. */
final class SlaModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'slm';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $levels = new SlaLevelController($app->slaLevelService, $app->auth);
        $reports = new ReportingController($app->reportingService, $app->auth);
        $profiles = new ServiceProfileController($app->serviceProfileService, $app->auth);
        $router->get('/api/sla-levels', fn (Request $r, array $p = []) => $levels->index($r));
        $router->patch('/api/sla-levels/{id}', fn (Request $r, array $p) => $levels->update($r, $p));
        $router->get('/api/reports/service-owner', fn (Request $r, array $p = []) => $reports->serviceOwner($r));
        $router->get('/api/reports/definitions', fn (Request $r, array $p = []) => $reports->definitions($r));
        $router->get('/api/reports/kpis', fn (Request $r, array $p = []) => $reports->kpis($r));
        $router->get('/api/reports/kpis/export', fn (Request $r, array $p = []) => $reports->export($r));
        $router->get('/api/services', fn (Request $r, array $p = []) => $profiles->index($r));
        $router->get('/api/services/{id}/profile', fn (Request $r, array $p) => $profiles->show($r, $p));
        $router->get('/api/operations/dashboard', fn (Request $r, array $p = []) => $profiles->operations($r));
    }
}
