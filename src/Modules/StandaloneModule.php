<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\StandaloneController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Standalone/remote app deployment contract and sessionless OIDC/token flow. */
final class StandaloneModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'standalone';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new StandaloneController($app->standaloneDeployments, $app->standaloneAuth, $app->tenantResolver);
        $router->get('/api/standalone/apps/{appId}/bootstrap', fn (Request $r, array $p = []) => $controller->bootstrap($r, $p));
        $router->get('/api/standalone/apps/{appId}/health', fn (Request $r, array $p = []) => $controller->health($r, $p));
        $router->get('/api/auth/standalone/start', fn (Request $r, array $p = []) => $controller->authStart($r));
        $router->post('/api/auth/standalone/token', fn (Request $r, array $p = []) => $controller->authToken($r));
        $router->post('/api/auth/standalone/refresh', fn (Request $r, array $p = []) => $controller->authRefresh($r));
        $router->post('/api/auth/standalone/revoke', fn (Request $r, array $p = []) => $controller->authRevoke($r));
    }
}
