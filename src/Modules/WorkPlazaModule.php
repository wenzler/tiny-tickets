<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\WorkPlazaController;
use TinyTickets\Services\WorkPlazaPolicies;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Work Plaza self-service portal and manager-approval plugin app API. */
final class WorkPlazaModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'work_plaza';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new WorkPlazaController($app->workPlazaService, $app->auth);
        $router->get('/api/plaza/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/plaza/categories', fn (Request $r, array $p = []) => $controller->categories($r));
        $router->get('/api/plaza/cis', fn (Request $r, array $p = []) => $controller->ciReferences($r));
        $router->get('/api/plaza/catalogue', fn (Request $r, array $p = []) => $controller->catalogue($r));
        $router->get('/api/plaza/catalogue/{id}', fn (Request $r, array $p) => $controller->catalogueShow($r, $p));
        $router->get('/api/plaza/requests', fn (Request $r, array $p = []) => $controller->requests($r));
        $router->post('/api/plaza/requests', fn (Request $r, array $p = []) => $controller->createRequest($r));
        $router->get('/api/plaza/requests/{id}', fn (Request $r, array $p) => $controller->showRequest($r, $p));
        $router->post('/api/plaza/requests/{id}/action', fn (Request $r, array $p) => $controller->actionRequest($r, $p));
        $router->post('/api/plaza/requests/{id}/messages', fn (Request $r, array $p) => $controller->messageRequest($r, $p));
        $router->get('/api/plaza/incidents', fn (Request $r, array $p = []) => $controller->incidents($r));
        $router->get('/api/plaza/incidents/{id}', fn (Request $r, array $p) => $controller->showIncident($r, $p));
        $router->post('/api/plaza/incidents/{id}/replies', fn (Request $r, array $p) => $controller->replyIncident($r, $p));
        $router->get('/api/plaza/approvals', fn (Request $r, array $p = []) => $controller->approvals($r));
        $router->post('/api/plaza/approvals/{id}/decision', fn (Request $r, array $p) => $controller->decideApproval($r, $p));
        $router->get('/api/plaza/products', fn (Request $r, array $p = []) => $controller->products($r));
        $router->post('/api/plaza/products/{id}/removal', fn (Request $r, array $p) => $controller->removeProduct($r, $p));
        $router->patch('/api/plaza/products/{id}', fn (Request $r, array $p) => $controller->updateProduct($r, $p));
        $router->get('/api/plaza/feedback', fn (Request $r, array $p = []) => $controller->feedback($r));
        $router->get('/api/plaza/help', fn (Request $r, array $p = []) => $controller->help($r));
        $router->get('/api/plaza/help/{id}', fn (Request $r, array $p) => $controller->helpShow($r, $p));
    }

    public function authorizationPolicy(): array
    {
        return WorkPlazaPolicies::policy();
    }
}
