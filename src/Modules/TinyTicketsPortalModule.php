<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\TinyTicketsPortalController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/**
 * Tiny Tickets portal provider HTTP API consumed by granted apps (Work Plaza)
 * using short-lived delegated app tokens. Owned by the Tiny Tickets manifest.
 */
final class TinyTicketsPortalModule implements ModuleInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'tiny_tickets_portal';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new TinyTicketsPortalController($app->tinyTicketsPortalApi, $app->auth, $app->workspacePlugins);
        $base = '/api/tiny-tickets/v1/portal';

        $router->get($base . '/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get($base . '/categories', fn (Request $r, array $p = []) => $controller->categories($r));
        $router->get($base . '/cis', fn (Request $r, array $p = []) => $controller->ciReferences($r));
        $router->get($base . '/catalogue', fn (Request $r, array $p = []) => $controller->catalogue($r));
        $router->get($base . '/catalogue/{id}', fn (Request $r, array $p) => $controller->catalogueShow($r, $p));
        $router->get($base . '/requests', fn (Request $r, array $p = []) => $controller->requests($r));
        $router->post($base . '/requests', fn (Request $r, array $p = []) => $controller->createRequest($r));
        $router->get($base . '/requests/{id}', fn (Request $r, array $p) => $controller->showRequest($r, $p));
        $router->post($base . '/requests/{id}/action', fn (Request $r, array $p) => $controller->actionRequest($r, $p));
        $router->post($base . '/requests/{id}/messages', fn (Request $r, array $p) => $controller->messageRequest($r, $p));
        $router->get($base . '/incidents', fn (Request $r, array $p = []) => $controller->incidents($r));
        $router->get($base . '/incidents/{id}', fn (Request $r, array $p) => $controller->showIncident($r, $p));
        $router->post($base . '/incidents/{id}/replies', fn (Request $r, array $p) => $controller->replyIncident($r, $p));
        $router->get($base . '/feedback', fn (Request $r, array $p = []) => $controller->feedback($r));
        $router->get($base . '/approvals', fn (Request $r, array $p = []) => $controller->approvals($r));
        $router->post($base . '/approvals/{id}/decision', fn (Request $r, array $p) => $controller->decideApproval($r, $p));
        $router->get($base . '/help', fn (Request $r, array $p = []) => $controller->help($r));
        $router->get($base . '/help/{id}', fn (Request $r, array $p) => $controller->helpShow($r, $p));
    }
}
