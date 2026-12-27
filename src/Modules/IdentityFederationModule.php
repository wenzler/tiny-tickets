<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\IdentityFederationController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Trusted OIDC/IdP assertion exchange and provider discovery endpoints. */
final class IdentityFederationModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'identity_federation';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new IdentityFederationController($app->identityFederation, $app->tenantResolver);
        $router->get('/api/auth/identity/providers', fn (Request $r, array $p = []) => $controller->providers($r));
        $router->post('/api/auth/identity/exchange', fn (Request $r, array $p = []) => $controller->exchange($r));
    }
}
