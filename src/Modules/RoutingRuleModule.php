<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\RoutingRuleController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Transformers\RoutingRuleTransformer;

/** Tiny Tickets incident-routing rules (owned by the tiny_tickets app). */
final class RoutingRuleModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'routing_rules';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $ruleTransformer = new RoutingRuleTransformer($app->itsm);
        $ruleController = new RoutingRuleController($app->routingRuleService, $app->groupsRepo, $ruleTransformer, $app->auth);
        $router->get('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->index($r));
        $router->post('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->create($r));
        $router->post('/api/routing-rules/test', fn (Request $r, array $p = []) => $ruleController->test($r));
        $router->patch('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->update($r, $p));
        $router->delete('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->delete($r, $p));
    }
}
