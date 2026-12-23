<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\KnowledgeController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Knowledge management / KCS articles and review lifecycle. */
final class KnowledgeModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'knowledge';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new KnowledgeController($app->knowledgeService, $app->auth);
        $router->get('/api/knowledge', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/knowledge', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/knowledge/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/knowledge/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/knowledge/{id}/action', fn (Request $r, array $p) => $controller->action($r, $p));
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\KnowledgePolicies::knowledgePolicy();
    }
}
