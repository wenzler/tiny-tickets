<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\SupportQueueController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tiny Tickets app-level support queue settings over shared kernel teams. */
final class SupportQueueModule implements ModuleInterface, DataAdminContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'support_queues';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SupportQueueController($app->supportQueueService, $app->auth);
        $router->get('/api/support-queues', fn (Request $r, array $p = []) => $controller->index($r));
        $router->patch('/api/support-queues/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'support_queues',
                'label' => 'Support queues',
                'description' => 'Support queue routing strategy, operators and availability settings.',
                'group' => 'Tiny Tickets',
                'area' => 'support_queues',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/support-queues'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/support-queues/{id}'],
                ],
                'route' => '/data/support-queues',
                'approval' => true,
            ]],
        ];
    }
}
