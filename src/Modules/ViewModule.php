<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\ViewController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Saved cross-entity views / search profiles. */
final class ViewModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'views';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ViewController($app->viewService, $app->auth);
        $router->get('/api/views', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/views', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/views/{id}/results', fn (Request $r, array $p) => $controller->results($r, $p));
        $router->post('/api/views/{id}/default', fn (Request $r, array $p) => $controller->setDefault($r, $p));
        $router->get('/api/views/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/views/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->delete('/api/views/{id}', fn (Request $r, array $p) => $controller->delete($r, $p));
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\ViewPolicies::viewPolicy();
    }
}
