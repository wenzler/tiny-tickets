<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\VulnerabilityController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** NIST NVD vulnerability imports, CI matching and findings API. */
final class SecurityModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'security';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new VulnerabilityController($app->vulnerabilityService, $app->auth);
        $router->get('/api/vulnerabilities', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/vulnerabilities/import', fn (Request $r, array $p = []) => $controller->import($r));
    }
}
