<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\RoutingRuleController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Transformers\RoutingRuleTransformer;

/** Tiny Tickets incident-routing rules (owned by the tiny_tickets app). */
final class RoutingRuleModule implements ModuleInterface, DataAdminContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'routing_rules';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $ruleTransformer = new RoutingRuleTransformer($app->itsm);
        $ruleController = new RoutingRuleController($app->routingRuleService, $app->groupsRepo, $ruleTransformer, $app->auth, $app->authorization);
        $router->get('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->index($r));
        $router->post('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->create($r));
        $router->post('/api/routing-rules/test', fn (Request $r, array $p = []) => $ruleController->test($r));
        $router->patch('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->update($r, $p));
        $router->delete('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->delete($r, $p));
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'routing_rules',
                'label' => 'Routing rules',
                'description' => 'Ordered incident routing conditions, targets and assignment strategies.',
                'group' => 'Tiny Tickets',
                'area' => 'routing_rules',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/routing-rules'],
                    'create' => ['method' => 'POST', 'path' => '/api/routing-rules'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/routing-rules/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/routing-rules/{id}'],
                ],
                'excludePaths' => ['/api/routing-rules/test'],
                'route' => '/data/routing',
                'approval' => true,
            ]],
        ];
    }
}
