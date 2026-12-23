<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\ServiceRequestController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Service catalogue requests, approvals and fulfilment. */
final class ServiceRequestModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'service_requests';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ServiceRequestController($app->serviceRequestService, $app->auth);
        $router->get('/api/service-requests', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/service-requests', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/service-requests/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->post('/api/service-requests/{id}/action', fn (Request $r, array $p) => $controller->action($r, $p));
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\IncidentPolicies::serviceRequestPolicy();
    }

}
