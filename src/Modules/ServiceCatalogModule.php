<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\ServiceCatalogController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tenant service catalogue items, request forms and eligibility rules. */
final class ServiceCatalogModule implements ModuleInterface, DataAdminContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'service_catalog';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ServiceCatalogController($app->serviceCatalogService, $app->auth);
        $router->get('/api/service-catalog', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/service-catalog', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->delete('/api/service-catalog/{id}', fn (Request $r, array $p) => $controller->deactivate($r, $p));
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'service_catalog',
                'label' => 'Service catalogue',
                'description' => 'Service catalogue offerings, request forms, eligibility, pricing and fulfilment metadata.',
                'group' => 'Tiny Tickets',
                'area' => 'service_catalog',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/service-catalog'],
                    'create' => ['method' => 'POST', 'path' => '/api/service-catalog'],
                    'show' => ['method' => 'GET', 'path' => '/api/service-catalog/{id}'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/service-catalog/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/service-catalog/{id}'],
                ],
                'route' => '/data?tab=catalogue',
                'approval' => true,
                'submitPermissions' => [
                    'core:data.manage',
                    'app:tiny_tickets:data.manage',
                    'app:tiny_tickets:service_catalog.manage',
                    'app:tiny_tickets:service_catalog.manageOwn',
                ],
                'viewPermissions' => [
                    'core:data.manage',
                    'core:data.approve',
                    'app:tiny_tickets:data.manage',
                    'app:tiny_tickets:data.approve',
                    'app:tiny_tickets:service_catalog.manage',
                    'app:tiny_tickets:service_catalog.manageOwn',
                ],
            ]],
        ];
    }
}
